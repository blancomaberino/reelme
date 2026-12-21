<?php

use App\Enums\MediaKind;
use App\Enums\ShareStatus;
use App\Jobs\PrepareMedia;
use App\Models\MediaAsset;
use App\Models\Share;
use App\Services\Media\FfmpegRunner;
use App\Services\Media\Images\PostImageIngestor;
use App\Services\Media\MediaProcessingException;
use App\Services\Media\MediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// Every test here executes the real ffmpeg/ffprobe binaries.
pest()->group('ffmpeg');

const ORIGINALS = 'local_media_originals';
const DERIVED = 'local_media';

beforeEach(function () {
    Storage::fake(ORIGINALS);
    Storage::fake(DERIVED);
});

function mediaFixture(string $file): string
{
    return base_path("tests/Fixtures/media/{$file}");
}

/** Seed a fetching share whose source_post has an original video on the disk. */
function shareWithOriginal(string $fixture = 'sample.mp4'): Share
{
    $share = Share::factory()->create(['status' => ShareStatus::Fetching]);
    $bytes = (string) file_get_contents(mediaFixture($fixture));
    $path = "media/{$share->id}/original/orig.mp4";
    Storage::disk(ORIGINALS)->put($path, $bytes);

    MediaAsset::create([
        'source_post_id' => $share->sourcePost->id,
        'kind' => MediaKind::Video,
        'storage_path' => $path,
        'disk' => ORIGINALS,
        'mime' => 'video/mp4',
        'bytes' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'duration_ms' => 5000,
        'width' => 320,
        'height' => 240,
    ]);

    return $share;
}

function runPrepare(int $shareId): void
{
    (new PrepareMedia($shareId))->handle(
        app(MediaProcessor::class),
        app(FfmpegRunner::class),
        app(PostImageIngestor::class),
    );
}

/** ffprobe a stored derivative (sample_rate + channels). */
function probeStored(string $disk, string $path): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'probe_').'.bin';
    file_put_contents($tmp, Storage::disk($disk)->get($path));
    $result = Process::run(['ffprobe', '-v', 'quiet', '-print_format', 'json', '-show_streams', $tmp]);
    @unlink($tmp);
    $json = json_decode($result->output(), true) ?: [];

    return $json['streams'][0] ?? [];
}

it('extracts a 16 kHz mono WAV, keyframes, and a thumbnail as media_assets', function () {
    $share = shareWithOriginal('sample.mp4');

    runPrepare($share->id);

    $assets = $share->sourcePost->mediaAssets()->get()->groupBy(fn ($a) => $a->kind->value);

    // Audio: exactly one WAV, 16 kHz mono.
    expect($assets['audio'])->toHaveCount(1);
    $audio = $assets['audio']->first();
    $stream = probeStored($audio->disk, $audio->storage_path);
    expect($stream['sample_rate'] ?? null)->toBe('16000')
        ->and($stream['channels'] ?? null)->toBe(1);

    // Keyframes: 1..12, chronological with strictly increasing frame_at_ms.
    $frames = $assets['keyframe']->sortBy('id')->values();
    expect($frames->count())->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(12);
    $times = $frames->pluck('frame_at_ms')->all();
    expect($times)->toBe(array_values(array_unique($times)))       // no dupes
        ->and($times)->toBe(collect($times)->sort()->values()->all()); // ascending
    $frames->each(fn ($f) => expect($f->width)->toBeGreaterThan(0)->and($f->height)->toBeGreaterThan(0));

    // Thumbnail: exactly one.
    expect($assets['thumbnail'])->toHaveCount(1);
});

it('samples the clip from its opening frame to its closing seconds', function () {
    // sample.mp4 is 5 s with no scene cuts → the uniform path. The opening
    // (title card) and closing (address / end card) frames must both be in it.
    $share = shareWithOriginal('sample.mp4');

    runPrepare($share->id);

    $times = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)
        ->orderBy('frame_at_ms')->pluck('frame_at_ms')->all();

    expect($times[0])->toBeLessThanOrEqual(500)
        ->and(end($times))->toBeGreaterThanOrEqual(4_500);
});

/** A clip of solid-colour shots, `$shotSeconds` each — every change is a scene cut. */
function cutClip(int $shots, float $shotSeconds, array $colors = ['0x000000', '0xffffff', '0x101010', '0xf0f0f0', '0x202020', '0xe0e0e0', '0x303030', '0xd0d0d0', '0x404040', '0xc0c0c0'], string $size = '320x240'): string
{
    $args = ['ffmpeg', '-y', '-v', 'error'];
    for ($i = 0; $i < $shots; $i++) {
        $args = [...$args, '-f', 'lavfi', '-i', 'color=c='.$colors[$i % count($colors)].":s={$size}:d={$shotSeconds}:r=10"];
    }
    $out = tempnam(sys_get_temp_dir(), 'cuts_').'.mp4';
    $args = [...$args, '-filter_complex', 'concat=n='.$shots.':v=1:a=0', '-pix_fmt', 'yuv420p', $out];
    Process::run($args)->throw();

    return $out;
}

it('adds the opening frame scene detection skips, ahead of the scene cuts', function () {
    $clip = cutClip(5, 1.5); // cuts at 1.5 s, 3 s, 4.5 s, 6 s — none at the start
    $share = shareWithOriginal();
    Storage::disk(ORIGINALS)->put("media/{$share->id}/original/orig.mp4", (string) file_get_contents($clip));
    @unlink($clip);

    runPrepare($share->id);

    $times = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)
        ->orderBy('frame_at_ms')->pluck('frame_at_ms')->all();

    expect($times[0])->toBeLessThanOrEqual(500)             // the opening frame
        ->and(array_slice($times, 1))->toBe([1_500, 3_000, 4_500, 6_000]); // + the 4 scene cuts
});

it('adds no extra opening frame when the first scene cut is already at the start (excluded case)', function () {
    // white/black alternation: every change scores as a cut (5 cuts, from 0.9 s)
    $clip = cutClip(6, 0.9, ['white', 'black']); // first cut at 0.9 s — inside the opening gap
    $share = shareWithOriginal();
    Storage::disk(ORIGINALS)->put("media/{$share->id}/original/orig.mp4", (string) file_get_contents($clip));
    @unlink($clip);

    runPrepare($share->id);

    $times = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)
        ->orderBy('frame_at_ms')->pluck('frame_at_ms')->all();

    expect($times)->not->toBeEmpty()
        ->and($times[0])->toBeGreaterThanOrEqual(850); // the first cut leads; no grabbed opening frame
});

it('spreads the frame cap over the whole clip instead of keeping only its start', function () {
    config()->set('media.max_keyframes', 4);
    $clip = cutClip(10, 1.2); // an opening frame + 9 cuts over 12 s
    $share = shareWithOriginal();
    Storage::disk(ORIGINALS)->put("media/{$share->id}/original/orig.mp4", (string) file_get_contents($clip));
    @unlink($clip);

    runPrepare($share->id);

    $times = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)
        ->orderBy('frame_at_ms')->pluck('frame_at_ms')->all();

    expect($times)->toHaveCount(4)
        ->and($times[0])->toBeLessThanOrEqual(500)       // opening kept
        ->and(end($times))->toBe(10_800); // the last cut kept
});

it('produces no audio asset for a silent video and does not fail', function () {
    $share = shareWithOriginal('sample_noaudio.mp4');

    runPrepare($share->id);

    expect($share->sourcePost->mediaAssets()->where('kind', MediaKind::Audio->value)->count())->toBe(0)
        ->and($share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)->count())->toBeGreaterThan(0)
        ->and($share->fresh()->status)->toBe(ShareStatus::Fetching); // no failure
});

it('is idempotent — a re-run adds no duplicate rows', function () {
    $share = shareWithOriginal('sample.mp4');

    runPrepare($share->id);
    $before = $share->sourcePost->mediaAssets()->count();
    runPrepare($share->id);

    expect($share->sourcePost->mediaAssets()->count())->toBe($before);
});

it('ingests a photo post with no video as keyframes from the oembed thumbnail', function () {
    // A 1x1 PNG so getimagesize() validates the download as a real image.
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
    Http::fake([
        'https://cdn.example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
    ]);

    $share = Share::factory()->create(['status' => ShareStatus::Fetching]);
    $share->sourcePost->update(['oembed_json' => ['thumbnail_url' => 'https://cdn.example.com/hero.jpg']]);

    // No original video asset — the photo-post branch runs the resolver chain.
    runPrepare($share->id);

    $frames = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)->get();
    expect($frames)->toHaveCount(1);
    expect($frames->first()->mime)->toBe('image/png')
        ->and($frames->first()->width)->toBe(1)
        ->and($frames->first()->height)->toBe(1)
        ->and(Storage::disk(DERIVED)->exists($frames->first()->storage_path))->toBeTrue();
});

it('stores nothing when a no-video post has no resolvable image', function () {
    $share = Share::factory()->create(['status' => ShareStatus::Fetching]);
    $share->sourcePost->update(['oembed_json' => ['author_name' => 'someone']]); // no thumbnail_url

    runPrepare($share->id);

    expect($share->sourcePost->mediaAssets()->count())->toBe(0);
});

it('throws MediaProcessingException on corrupt input (mapped to ffmpeg_error)', function () {
    $share = Share::factory()->create(['status' => ShareStatus::Fetching]);
    $path = "media/{$share->id}/original/orig.mp4";
    Storage::disk(ORIGINALS)->put($path, 'this is not a video');
    MediaAsset::create([
        'source_post_id' => $share->sourcePost->id,
        'kind' => MediaKind::Video,
        'storage_path' => $path,
        'disk' => ORIGINALS,
        'mime' => 'video/mp4',
        'bytes' => 19,
        'sha256' => hash('sha256', 'this is not a video'),
    ]);

    expect(fn () => runPrepare($share->id))->toThrow(MediaProcessingException::class);

    // The failed() hook maps the exhausted job to the ffmpeg_error taxonomy code.
    (new PrepareMedia($share->id))->failed(new MediaProcessingException('boom'));
    expect($share->fresh()->status)->toBe(ShareStatus::Failed)
        ->and($share->fresh()->failure_reason)->toBe('ffmpeg_error');
});

/** Runs ffmpeg to build a clip, stores it as a share's original, prepares it; returns the frame assets. */
function framesOfClip(array $ffmpegArgs): Collection
{
    $clip = tempnam(sys_get_temp_dir(), 'clip_').'.mp4';
    Process::run(['ffmpeg', '-y', '-v', 'error', ...$ffmpegArgs, '-pix_fmt', 'yuv420p', $clip])->throw();
    $share = shareWithOriginal();
    Storage::disk(ORIGINALS)->put("media/{$share->id}/original/orig.mp4", (string) file_get_contents($clip));
    @unlink($clip);

    runPrepare($share->id);

    return $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)->orderBy('frame_at_ms')->get();
}

it('samples to the end of the picture when the audio outlasts it', function () {
    $times = framesOfClip(['-f', 'lavfi', '-i', 'testsrc2=s=320x240:d=5:r=10', '-f', 'lavfi', '-i', 'sine=d=8'])
        ->pluck('frame_at_ms')->all();

    expect($times)->toHaveCount(8)
        ->and(end($times))->toBe(4_500);
});

it('skips a sample the clip has no frame for instead of failing the share', function () {
    // 1 fps: the last frame starts at 9 s, so the closing sample (9.5 s) has none.
    $times = framesOfClip(['-f', 'lavfi', '-i', 'testsrc2=s=320x240:d=10:r=1'])->pluck('frame_at_ms')->all();

    expect($times)->toHaveCount(7)
        ->and(end($times))->toBeLessThanOrEqual(9_000);
});

it('caps the longest edge of a vertical reel, which is its height', function () {
    config()->set('media.keyframe_longest_edge', 640);

    $frame = framesOfClip(['-f', 'lavfi', '-i', 'color=c=red:s=720x1280:d=2:r=10'])->first();

    expect([$frame->width, $frame->height])->toBe([360, 640]);
});

it('caps the longest edge of every scene-cut frame of a vertical reel too', function () {
    config()->set('media.keyframe_longest_edge', 640);
    $clip = cutClip(5, 1.5, size: '720x1280');
    $share = shareWithOriginal();
    Storage::disk(ORIGINALS)->put("media/{$share->id}/original/orig.mp4", (string) file_get_contents($clip));
    @unlink($clip);

    runPrepare($share->id);

    $sizes = $share->sourcePost->mediaAssets()->where('kind', MediaKind::Keyframe->value)->get()
        ->map(fn ($f) => [$f->width, $f->height])->all();
    expect($sizes)->toBe(array_fill(0, 5, [360, 640])); // the opening frame + the 4 cuts
});

it('takes the only frame of a clip that holds one still', function () {
    $times = framesOfClip(['-f', 'lavfi', '-i', 'color=c=red:s=320x240:r=1/10:d=10'])->pluck('frame_at_ms')->all();

    expect($times)->toBe([0]);
});
