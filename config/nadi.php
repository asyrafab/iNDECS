<?php

return [
    'front_video' => env('NADI_FRONT_VIDEO', 'media/nadi/front-page.mp4'),
    'front_poster' => env('NADI_FRONT_POSTER', 'media/nadi/front-page.webp'),
    'decision_rehearsal' => env('NADI_DECISION_REHEARSAL_ENABLED', in_array(env('APP_ENV'), ['local', 'testing'], true)),
    'pdfinfo' => env('NADI_PDFINFO_BINARY', 'pdfinfo'),
    'pdftoppm' => env('NADI_PDFTOPPM_BINARY', 'pdftoppm'),
];
