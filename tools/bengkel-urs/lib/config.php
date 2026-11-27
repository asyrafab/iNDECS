<?php

declare(strict_types=1);

// Item timestamps use SQLite localtime (this PC's clock); PHP must use the same day boundary.
date_default_timezone_set('Asia/Kuala_Lumpur');

const DEPARTMENTS = [
    'PRC' => ['name' => 'Jabatan Perancang Bandar', 'short' => 'Perancang', 'slug' => 'perancang', 'dates' => ['2026-11-23'],
        'types' => ['Kebenaran Merancang (PKM)', 'Pelan Nama Taman & Jalan']],
    'BGN' => ['name' => 'Jabatan Bangunan', 'short' => 'Bangunan', 'slug' => 'bangunan', 'dates' => ['2026-11-24'],
        'types' => ['Pelan Bangunan (PB)', 'PBK', 'PBS', 'Permit (PMT)', 'Telco (TEL)']],
    'LSK' => ['name' => 'Jabatan Landskap', 'short' => 'Landskap', 'slug' => 'landskap', 'dates' => ['2026-11-25'],
        'types' => ['Pelan Landskap (PL)']],
    'KEJ' => ['name' => 'Jabatan Kejuruteraan', 'short' => 'Kejuruteraan', 'slug' => 'kejuruteraan', 'dates' => ['2026-11-26', '2026-11-27'],
        'types' => ['Pelan Kerja Tanah (PKT)', 'Pelan Jalan & Parit (PKP)']],
    'OSC' => ['name' => 'Unit OSC', 'short' => 'OSC', 'slug' => 'osc', 'dates' => ['2026-11-27'],
        'types' => []],
];

const COMMON_TYPES = ['Umum', 'Lain-lain'];

const KINDS = [
    'sah' => 'Sah',
    'pembetulan' => 'Pembetulan',
    'baharu' => 'Keperluan baharu',
    'soalan' => 'Soalan',
    'rujukan' => 'Dokumen rujukan',
];

const STATUSES = [
    'baharu' => 'Baharu',
    'diterima' => 'Diterima',
    'ditolak' => 'Ditolak',
    'selesai' => 'Selesai',
];

const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

const MAX_DOCUMENT_BYTES = 50 * 1024 * 1024;

const DOCUMENT_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf', 'odt', 'ods',
    'png', 'jpg', 'jpeg', 'dwg', 'dxf', 'zip', 'msg', 'eml'];

function default_department(string $date): string
{
    $selected = 'PRC';
    foreach (DEPARTMENTS as $code => $dept) {
        if (in_array($date, $dept['dates'], true)) {
            $selected = $code; // The additional session takes priority on a shared date.
        }
    }

    return $selected;
}

function department_types(string $code): array
{
    return array_merge(DEPARTMENTS[$code]['types'] ?? [], COMMON_TYPES);
}
