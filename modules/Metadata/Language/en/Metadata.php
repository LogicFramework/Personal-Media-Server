<?php

return [
    'cli' => [
        'noToken'       => 'No TMDB token is configured (pms.tmdbToken).',
        'queued'        => 'The metadata lookup is queued.',
        'alreadyQueued' => 'A metadata lookup is already queued or running.',
        'retried'       => 'Titles put back in line: {0, number, integer}',
        'waiting'       => 'Titles waiting for a decision: {0, number, integer}',
    ],
    'reasons' => [
        'none'           => 'nothing found',
        'title_mismatch' => 'the name differs',
        'year_mismatch'  => 'the year differs',
        'low_score'      => 'not certain enough',
        'ambiguous'      => 'several fit',
        'duplicate'      => 'another title already is this one',
    ],
];
