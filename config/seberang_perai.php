<?php

/*
 * KEJ-001: MBSP's jurisdiction. District names match core.lots.district; mukim labels follow the GIS
 * boundary labels (Gis\BoundaryController::mukimLabel: daerah 01 SPT, 02 SPU, 03 SPS).
 */
$mukims = array_map(fn (int $n): string => 'Mukim '.$n, range(1, 21));

return [
    'mukims' => [
        'Seberang Perai Tengah' => [...$mukims, 'Bandar Bukit Mertajam', 'Bandar Perai'],
        'Seberang Perai Utara' => [...$mukims, 'Bandar Butterworth', 'Bandar Kepala Batas'],
        'Seberang Perai Selatan' => [...$mukims, 'Bandar Nibong Tebal', 'Bandar Sungai Bakap'],
    ],
];
