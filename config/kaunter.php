<?php

/*
 * Kaunter Maya checklist rule inputs (ADR-362).
 * These option lists are an initial proposal (implementer's call) and must be
 * confirmed by Jabatan Bangunan. Keys are stored in published rules; change
 * labels freely, but do not rename or remove a key that published rules use.
 */
return [
    'work_types' => [
        'baharu' => 'Bangunan baharu',
        'tambahan' => 'Tambahan / pembesaran',
        'ubahsuai' => 'Ubah suai',
        'roboh' => 'Perobohan',
        'pagar' => 'Pagar / tembok',
    ],
    'building_categories' => [
        'teres' => 'Kediaman teres',
        'berkembar' => 'Kediaman berkembar',
        'sesebuah' => 'Kediaman sesebuah',
        'komersial' => 'Komersial',
        'industri' => 'Perindustrian',
        'institusi' => 'Institusi',
        'lain' => 'Lain-lain',
    ],
    'site_conditions' => [
        'lereng_bukit' => 'Lereng bukit',
        'rizab_sungai' => 'Berhampiran rizab sungai',
        'warisan' => 'Zon warisan',
        'strata' => 'Hakmilik strata',
    ],
    // Free pre-check budgets and local tools (ADR-363). No AI, no network.
    'precheck' => [
        'ocr_max_pages' => (int) env('KAUNTER_PRECHECK_OCR_MAX_PAGES', 10),
        'process_timeout' => (int) env('KAUNTER_PRECHECK_PROCESS_TIMEOUT', 60),
        // All tool runs for one file share this budget; it must stay below the job timeout (300 s).
        'total_budget' => (int) env('KAUNTER_PRECHECK_TOTAL_BUDGET', 240),
        'min_text_chars' => (int) env('KAUNTER_PRECHECK_MIN_TEXT_CHARS', 30),
        'max_documents_per_draft' => (int) env('KAUNTER_PRECHECK_MAX_DOCUMENTS', 60),
        // Upload-first drafts: the first N dropped files of a draft are read in full; later ones are sorted by file name only.
        'read_files_per_draft' => (int) env('KAUNTER_PRECHECK_READ_FILES_PER_DRAFT', 20),
        // Auto-sorting: a file is placed only when its best item scores at least the threshold and beats the runner-up by the margin.
        'sort_threshold' => (int) env('KAUNTER_PRECHECK_SORT_THRESHOLD', 3),
        'sort_margin' => (int) env('KAUNTER_PRECHECK_SORT_MARGIN', 2),
        // A dropped ZIP must stay under PHP post_max_size (128M).
        'max_zip_kb' => (int) env('KAUNTER_PRECHECK_MAX_ZIP_KB', 122880),
        'pdftotext' => env('KAUNTER_PDFTOTEXT_BINARY', 'pdftotext'),
        'ghostscript' => env('KAUNTER_GHOSTSCRIPT_BINARY', PHP_OS_FAMILY === 'Windows' ? 'gswin64c' : 'gs'),
        'tesseract' => env('KAUNTER_TESSERACT_BINARY', 'tesseract'),
        'tesseract_langs' => env('KAUNTER_TESSERACT_LANGS', 'msa+eng'),
    ],
    // Guided start (ADR-414): AMIRA's scripted questions. Data, not code: change wording or order here.
    // Answer sources: 'branches', a config list ('kaunter.*', 'airs.lighting_types'), 'storeys', 'number' or 'application_types'.
    'intake' => [
        // Type suggestion from an untyped draft's files: the leader needs this total and this lead over the next type.
        'suggest_min' => 3,
        'suggest_margin' => 2,
        'branches' => [
            'building' => 'Kerja bangunan (baharu, tambahan, ubah suai…)',
            'lighting' => 'Lampu jalan (LJUP)',
            'other' => 'Lain-lain permohonan',
        ],
        'steps' => [
            ['key' => 'branch', 'question' => 'Apa yang anda rancang?', 'source' => 'branches'],
            ['key' => 'work_type', 'question' => 'Apakah jenis kerja yang dicadangkan?', 'source' => 'kaunter.work_types', 'when' => 'building'],
            ['key' => 'building_category', 'question' => 'Apakah kategori bangunan?', 'source' => 'kaunter.building_categories', 'when' => 'building'],
            ['key' => 'storeys', 'question' => 'Berapa tingkat bangunan selepas kerja siap?', 'source' => 'storeys', 'when' => 'building'],
            ['key' => 'floor_area', 'question' => 'Berapa keluasan lantai (m²)? Langkau jika belum pasti.', 'source' => 'number', 'when' => 'building'],
            ['key' => 'site_conditions', 'question' => 'Adakah tapak anda dalam mana-mana keadaan ini?', 'source' => 'kaunter.site_conditions', 'multiple' => true, 'none' => 'Tiada', 'when' => 'building'],
            ['key' => 'lighting_types', 'question' => 'Jenis lampu jalan yang dicadangkan?', 'source' => 'airs.lighting_types', 'multiple' => true, 'when' => 'lighting'],
            ['key' => 'application_type', 'question' => 'Jenis permohonan yang sesuai untuk projek anda?', 'source' => 'application_types'],
        ],
    ],
];
