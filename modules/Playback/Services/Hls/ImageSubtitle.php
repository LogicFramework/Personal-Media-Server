<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/** A picture subtitle (PGS, VobSub, DVB) to draw into the converted video. */
final readonly class ImageSubtitle
{
    /**
     * @param string|null $path        the subtitle file, or null for a track inside the video
     * @param int         $streamIndex the track inside the video; unused for a file
     * @param string|null $demuxer     how FFmpeg reads the file: sup or vobsub
     * @param int         $startMs     where the file's first cue is: FFmpeg counts a file from there
     * @param int         $width       the video's width, which the subtitle's canvas is brought to;
     *                                 0 when unknown, and then it is drawn at its own size
     */
    public function __construct(
        public ?string $path,
        public int $streamIndex = 0,
        public ?string $demuxer = null,
        public int $startMs = 0,
        public int $width = 0,
    ) {
    }

    public function startingAt(int $startMs): self
    {
        return new self($this->path, $this->streamIndex, $this->demuxer, $startMs, $this->width);
    }
}
