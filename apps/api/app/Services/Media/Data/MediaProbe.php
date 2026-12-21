<?php

namespace App\Services\Media\Data;

/**
 * ffprobe metadata for a media file: duration, video dimensions, and whether an
 * audio stream is present (so PrepareMedia can skip audio extraction on silent
 * clips and DownloadMedia can enforce the duration cap). `durationMs` is the
 * container's; `videoDurationMs` is the video stream's own, which can be shorter
 * (an audio tail) and is null when the container doesn't record it.
 */
final readonly class MediaProbe
{
    public function __construct(
        public int $durationMs,
        public ?int $width,
        public ?int $height,
        public bool $hasAudio,
        public ?int $videoDurationMs = null,
    ) {}
}
