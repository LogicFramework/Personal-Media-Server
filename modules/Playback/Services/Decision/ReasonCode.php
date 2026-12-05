<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/**
 * Stable, translatable codes listed in docs/API.md (PLY-04).
 *
 * The first group explains why a mode other than Direct Play is needed. The
 * second group is only used as the error of an unplayable decision;
 * ImageSubtitleUnsupported and HdrUnsupported serve as both.
 */
enum ReasonCode: string
{
    case ContainerUnsupported     = 'container_unsupported';
    case AudioTrackNotDefault     = 'audio_track_not_default';
    case VideoCodecUnsupported    = 'video_codec_unsupported';
    case VideoProfileUnsupported  = 'video_profile_unsupported';
    case VideoLevelUnsupported    = 'video_level_unsupported';
    case VideoResolutionTooHigh   = 'video_resolution_unsupported';
    case HdrUnsupported           = 'hdr_unsupported';
    case VideoCodecNotStreamable  = 'video_codec_not_streamable';
    case AudioCodecUnsupported    = 'audio_codec_unsupported';
    case AudioCodecNotStreamable  = 'audio_codec_not_streamable';
    case ImageSubtitleUnsupported = 'image_subtitle_unsupported';

    case VideoTranscodeDisabled     = 'video_transcode_disabled';
    case AudioTranscodeDisabled     = 'audio_transcode_disabled';
    case HdrTranscodeUnsupported    = 'hdr_transcode_unsupported';
    case Video4kTranscodeRefused    = 'video_transcode_4k_unsupported';
    case TranscodeTargetUnsupported = 'transcode_target_unsupported';
    case VideoStreamMissing         = 'video_stream_missing';
}
