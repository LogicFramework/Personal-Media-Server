<?php

return [
    'cli' => [
        'noToken'       => 'Nu este configurat niciun token TMDB (pms.tmdbToken).',
        'queued'        => 'Căutarea metadatelor a fost pusă în coadă.',
        'alreadyQueued' => 'O căutare de metadate este deja în coadă sau în curs.',
        'retried'       => 'Titluri repuse în coadă: {0, number, integer}',
        'waiting'       => 'Titluri care așteaptă o decizie: {0, number, integer}',
    ],
    'reasons' => [
        'none'           => 'nimic găsit',
        'title_mismatch' => 'numele diferă',
        'year_mismatch'  => 'anul diferă',
        'low_score'      => 'nu este destul de sigur',
        'ambiguous'      => 'se potrivesc mai multe',
        'duplicate'      => 'alt titlu este deja acesta',
    ],
];
