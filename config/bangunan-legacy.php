<?php

return [
    // Register classification only. No template, fee, approval power or active workflow is granted by import.
    // Full-plan amendments stay PB; only explicit small-permit categories become PBK.
    'categories' => [
        'CADANGAN' => 'PB',
        'SEKIM PERUMAHAN/SEKIM KILANG' => 'PB',
        'CADANGAN RUMAH SESEBUAH 3 UNIT KEBAWAH (TRANFORMASI)' => 'PB',
        'PELAN SETARA RUMAH SESEBUAH' => 'PB',
        'CADANGAN PINDAAN DAN TAMBAHAN' => 'PB',
        'CADANGAN PINDAAN DAN TAMBAHAN (TRANFORMASI)' => 'PB',
        'BINAAN TANPA KEBENARAN CADANGAN' => 'PB',
        'BINAAN TANPA KEBENARAN PINDAAN & TAMBAHAN' => 'PB',
        'BINAAN TAMB/PINDAAN (TK)' => 'PB',
        'BURUNG WALET' => 'PB',
        'BINAAN TANPA KEBENARAN BURUNG WALET' => 'PB',
        'PERMIT KECIL BANGUNAN' => 'PBK',
        'BINAAN TANPA KEBENARAN PELAN PERMIT KECIL BANGUNAN' => 'PBK',
        'PERMIT SEMENTARA' => 'PBS',
        'PERMIT SEMENTARA CUCI KENDERAAN DAN PERNIAGAAN BERSKALA KECIL' => 'PBS',
        'CADANGAN TUKAR GUNA' => 'PMT',
        'TELCO' => 'TEL',
        'BINAAN TANPA KEBENARAN TELCO' => 'TEL',
        // Scrubbed rehearsal fixtures.
        'KILANG SESEBUAH' => 'PB',
        'TAMBAHAN / UBAHSUAI KEDIAMAN' => 'PB',
    ],
];
