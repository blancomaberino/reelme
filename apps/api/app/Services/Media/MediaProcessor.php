<?php

namespace App\Services\Media;

use App\Services\Media\Data\ExtractedFrame;
use App\Services\Media\Data\MediaProbe;
use App\Services\Media\Data\ProcessedMedia;

/**
 * Derives the AI-analysis inputs from an original clip (04 §1 PrepareMedia):
 * 16 kHz mono WAV, scene-detected keyframes (uniform-sampling fallback, hard cap
 * 12), and a poster thumbnail. Operates entirely on local temp paths — the job
 * owns download/upload.
 *
 * The keyframes are what the model reads the venue from, so the sample always
 * covers the clip's two ends: the opening frame (a reel's title card or
 * storefront shot, which scene detection never selects — frame 0 has no scene
 * change before it) and, when there are more scene changes than slots, frames
 * spread across the whole clip instead of only its first seconds (the closing
 * frames often carry the address or an end card).
 */
class MediaProcessor
{
    /** A scene frame later than this leaves the opening uncovered. */
    private const OPENING_GAP_MS = 1000;

    /** How far in (at most) the opening / closing frames are taken. */
    private const EDGE_OFFSET_MS = 500;

    /**
     * JPEG encoder options for every still we write. The explicit full-range
     * pixel format is required by newer FFmpeg (7.1 and 8.0 fail without it, 6.1
     * does not): the mjpeg encoder refuses limited-range YUV, and when scene
     * detection selects no frames it opens the encoder with the source's limited
     * range and fails instead of writing nothing (which is what lets the
     * uniform-sampling fallback run).
     */
    private const JPEG_OUT = ['-pix_fmt', 'yuvj420p', '-q:v', '3'];

    public function __construct(private readonly FfmpegRunner $ffmpeg) {}

    public function process(string $inPath, string $outDir, MediaProbe $probe): ProcessedMedia
    {
        $audio = $probe->hasAudio ? $this->extractAudio($inPath, "{$outDir}/audio.wav") : null;
        $frames = $this->extractKeyframes($inPath, $outDir, $probe->videoDurationMs ?? $probe->durationMs);
        $thumbnail = $this->makeThumbnail($frames, "{$outDir}/thumb.jpg");

        return new ProcessedMedia($audio, $frames, $thumbnail);
    }

    /** 16 kHz mono PCM WAV for transcription (04 §1). */
    private function extractAudio(string $inPath, string $outPath): string
    {
        $this->ffmpeg->run([
            '-i', $inPath, '-vn', '-ac', '1',
            '-ar', (string) config('media.audio_sample_rate', 16000),
            '-c:a', 'pcm_s16le', $outPath,
        ]);

        return $outPath;
    }

    /**
     * Scene-detected keyframes, falling back to uniform sampling when the shot is
     * too static to yield enough scene changes. Result is chronological with a
     * stable 0-based index (the frame_refs contract).
     *
     * @return list<ExtractedFrame>
     */
    private function extractKeyframes(string $inPath, string $outDir, int $durationMs): array
    {
        $edge = (int) config('media.keyframe_longest_edge', 1024);
        $threshold = (float) config('media.scene_threshold', 0.3);
        $max = (int) config('media.max_keyframes', 12);
        $min = (int) config('media.min_scene_frames', 4);

        $sceneDir = "{$outDir}/scene";
        @mkdir($sceneDir, 0755, true);

        $stderr = $this->ffmpeg->run([
            '-i', $inPath,
            '-vf', "select='gt(scene,{$threshold})',showinfo,".self::fitWithin($edge),
            '-fps_mode', 'vfr', ...self::JPEG_OUT, "{$sceneDir}/frame_%03d.jpg",
        ]);

        $files = glob("{$sceneDir}/frame_*.jpg") ?: [];
        sort($files); // chronological — ffmpeg numbers in selection order

        if (count($files) < $min) {
            $this->cleanDir($sceneDir);

            return $this->uniformSample($inPath, $outDir, $durationMs, $edge);
        }

        $ptsTimes = $this->parseShowinfoPts($stderr);

        /** @var list<array{0: string, 1: int}> $candidates [path, ms] */
        $candidates = [];
        foreach ($files as $i => $file) {
            $ms = isset($ptsTimes[$i])
                ? (int) round($ptsTimes[$i] * 1000)
                : (int) round($durationMs * ($i + 1) / (count($files) + 1));
            $candidates[] = [$file, $ms];
        }

        // Only on a real timestamp: a synthesised one (showinfo missing) says
        // nothing about where the first cut is.
        if ($candidates !== [] && isset($ptsTimes[0]) && $candidates[0][1] > self::OPENING_GAP_MS) {
            $openingMs = self::openingMs($durationMs);
            $openingPath = "{$sceneDir}/opening.jpg";
            if ($this->grabFrame($inPath, $openingMs, $edge, $openingPath)) {
                array_unshift($candidates, [$openingPath, $openingMs]);
            }
        }

        // Enforce the cap in PHP, spread over the whole clip (first + last kept).
        $frames = [];
        foreach (self::spreadIndices(count($candidates), $max) as $i => $pick) {
            [$file, $ms] = $candidates[$pick];
            $frames[] = $this->placeFrame($file, $outDir, $i, $ms);
        }

        $this->cleanDir($sceneDir);

        return $frames;
    }

    /**
     * Indexes of `$max` items spread evenly over `$count` (first and last always
     * included), or all of them when they fit. Chronological in, chronological
     * out — the order is the frame_refs contract.
     *
     * @return list<int>
     */
    public static function spreadIndices(int $count, int $max): array
    {
        if ($count <= 0 || $max <= 0) {
            return [];
        }

        if ($count <= $max) {
            return range(0, $count - 1);
        }

        if ($max === 1) {
            return [0];
        }

        $picks = [];
        for ($i = 0; $i < $max; $i++) {
            $picks[] = (int) round($i * ($count - 1) / ($max - 1));
        }

        return $picks;
    }

    /**
     * Timestamps (ms) of `$n` frames sampled evenly from just after the start
     * to just before the end of the clip — both ends included, since a reel's
     * opening and closing frames are where a venue name or address is shown.
     *
     * @return list<int>
     */
    public static function uniformTimes(int $durationMs, int $n): array
    {
        if ($n <= 0) {
            return [];
        }

        $start = self::openingMs($durationMs);
        $end = max($start, $durationMs - $start);

        if ($n === 1) {
            return [$start];
        }

        $times = [];
        for ($i = 0; $i < $n; $i++) {
            $times[] = (int) round($start + ($end - $start) * $i / ($n - 1));
        }

        return array_values(array_unique($times));
    }

    /** The opening frame's timestamp: just past any fade-in, inside short clips. */
    private static function openingMs(int $durationMs): int
    {
        return min(self::EDGE_OFFSET_MS, intdiv(max(0, $durationMs), 10));
    }

    /**
     * Grab one frame, or report false when the clip has none there: a stream can
     * end before its container says (audio tail, low frame rate), and one missing
     * sample must not fail the share. No frame at all still fails, in makeThumbnail.
     */
    private function grabFrame(string $inPath, int $ms, int $edge, string $outPath): bool
    {
        try {
            $this->ffmpeg->run([
                '-ss', sprintf('%.3f', $ms / 1000), '-i', $inPath,
                '-frames:v', '1', '-vf', self::fitWithin($edge), ...self::JPEG_OUT, $outPath,
            ]);
        } catch (MediaProcessingException) {
            return false;
        }

        return is_file($outPath) && filesize($outPath) > 0;
    }

    /** Scale filter: longest edge at most `$edge` (reels are vertical), never enlarged. */
    private static function fitWithin(int $edge): string
    {
        return "scale='min({$edge},iw)':'min({$edge},ih)':force_original_aspect_ratio=decrease:force_divisible_by=2";
    }

    /**
     * Even samples across the clip (fallback when scene detection is too sparse).
     *
     * @return list<ExtractedFrame>
     */
    private function uniformSample(string $inPath, string $outDir, int $durationMs, int $edge): array
    {
        $n = min((int) config('media.max_keyframes', 12), 8);
        $n = max(1, $n);

        $frames = [];
        foreach (self::uniformTimes($durationMs, $n) as $ms) {
            $i = count($frames); // stays gapless when a sample is skipped
            $path = "{$outDir}/frame_{$i}_{$ms}.jpg";
            if ($this->grabFrame($inPath, $ms, $edge, $path)) {
                $frames[] = new ExtractedFrame($i, $ms, $path);
            }
        }

        // One still held on screen, or a picture that ends before the first
        // sample: its only frame is the one at 0.
        $path = "{$outDir}/frame_0_0.jpg";
        if ($frames === [] && $this->grabFrame($inPath, 0, $edge, $path)) {
            $frames[] = new ExtractedFrame(0, 0, $path);
        }

        return $frames;
    }

    /**
     * Sharpest of the first 3 frames (JPEG byte size ≈ retained detail), at 640 px.
     *
     * @param  list<ExtractedFrame>  $frames
     */
    private function makeThumbnail(array $frames, string $outPath): string
    {
        if ($frames === []) {
            throw new MediaProcessingException('No keyframes produced; cannot build a thumbnail.');
        }

        $candidates = array_slice($frames, 0, 3);
        usort($candidates, fn (ExtractedFrame $a, ExtractedFrame $b): int => filesize($b->path) <=> filesize($a->path));
        $edge = (int) config('media.thumbnail_edge', 640);

        $this->ffmpeg->run([
            '-i', $candidates[0]->path,
            '-vf', "scale='min({$edge},iw)':-2", ...self::JPEG_OUT, $outPath,
        ]);

        return $outPath;
    }

    private function placeFrame(string $sceneFile, string $outDir, int $index, int $ms): ExtractedFrame
    {
        $dest = "{$outDir}/frame_{$index}_{$ms}.jpg";
        rename($sceneFile, $dest);

        return new ExtractedFrame($index, $ms, $dest);
    }

    /**
     * @return list<float>
     */
    private function parseShowinfoPts(string $stderr): array
    {
        preg_match_all('/pts_time:([0-9.]+)/', $stderr, $matches);

        return array_map('floatval', $matches[1]);
    }

    private function cleanDir(string $dir): void
    {
        foreach (glob("{$dir}/*") ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}
