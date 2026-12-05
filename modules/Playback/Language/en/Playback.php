<?php

return [
    'error' => [
        'not_found'            => 'There is nothing here that you can play.',
        'validation_failed'    => 'The request is not valid.',
        'field'                => 'This value is not valid.',
        'file_missing'         => 'The file is not available at the moment.',
        'file_not_ready'       => 'The file has not been read successfully yet.',
        'stream_limit_reached' => 'Too many streams are running. Stop one and try again.',
        'subtitle_unavailable' => 'This subtitle cannot be shown.',
        'not_streaming'        => 'The player can seek in this file by itself.',

        'video_transcode_disabled'       => 'The video would have to be converted, which is not enabled.',
        'image_subtitle_unsupported'     => 'This subtitle is an image and cannot be shown. Choose another one.',
        'audio_transcode_disabled'       => 'The audio would have to be converted, which is not enabled.',
        'hdr_unsupported'                => 'This device cannot show HDR video.',
        'hdr_transcode_unsupported'      => 'HDR video cannot be converted.',
        'video_transcode_4k_unsupported' => 'This server cannot convert 4K video.',
        'transcode_target_unsupported'   => 'This device cannot play the converted format.',
        'video_stream_missing'           => 'The file has no video.',
    ],
];
