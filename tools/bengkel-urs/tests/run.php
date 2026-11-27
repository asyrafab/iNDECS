<?php

declare(strict_types=1);

require __DIR__.'/../lib/store.php';
require __DIR__.'/../lib/staff.php';
require __DIR__.'/../lib/directory.php';
require __DIR__.'/../lib/views.php';

$failures = 0;
function check(bool $cond, string $label): void
{
    global $failures;
    echo ($cond ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    if (! $cond) {
        $failures++;
    }
}

function fresh(): Store
{
    $dir = sys_get_temp_dir().'/bengkel-test-'.bin2hex(random_bytes(4));

    return Store::open($dir);
}

function png(): array
{
    // 1x1 transparent PNG
    return ['data' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='), 'mime' => 'image/png'];
}

function base(array $over = []): array
{
    return $over + ['department' => 'PRC', 'app_type' => 'PKM', 'kind' => 'baharu', 'comment' => 'Ulasan', 'attendee_id' => null, 'page_url' => ''];
}

// refs_are_sequential_per_department
$s = fresh();
$a = $s->createItem(base(), [png()]);
$b = $s->createItem(base(), []);
$c = $s->createItem(base(['department' => 'BGN', 'app_type' => 'PB']), []);
check($a['ref'] === 'PRC-001' && $b['ref'] === 'PRC-002' && $c['ref'] === 'BGN-001', 'refs_are_sequential_per_department');
check(count($s->item($a['id'])['images']) === 1, 'item_keeps_image');

// attendee_upsert_same_staff_no
$s = fresh();
$s->addAttendee(['staff_no' => '1234', 'name' => 'Ali', 'post' => 'PP', 'unit' => 'U1', 'department' => 'PRC']);
$id = $s->addAttendee(['staff_no' => '1234', 'name' => 'Ali Bin Abu', 'post' => 'PP', 'unit' => 'U1', 'department' => 'PRC']);
$list = $s->attendees('PRC');
check(count($list) === 1 && $list[0]['name'] === 'Ali Bin Abu' && (int) $list[0]['id'] === $id, 'attendee_upsert_same_staff_no');

// item_text_roundtrip_unicode
$s = fresh();
$text = "<script>\"ü — Jalan Permatang'";
$i = $s->createItem(base(['comment' => $text]), []);
check($s->item($i['id'])['comment'] === $text, 'item_text_roundtrip_unicode');

// rejects_bad_image
$s = fresh();
foreach ([['data' => 'hello', 'mime' => 'text/plain'], ['data' => str_repeat('x', 10 * 1024 * 1024 + 1), 'mime' => 'image/png']] as $bad) {
    $threw = false;
    try {
        $s->createItem(base(), [$bad]);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw && $s->items('PRC', null, null) === [], 'rejects_bad_image');
}

// rejects_bad_kind_and_department
$s = fresh();
foreach ([base(['kind' => 'x']), base(['department' => 'ZZZ'])] as $bad) {
    $threw = false;
    try {
        $s->createItem($bad, []);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'rejects_bad_kind_and_department');
}

// update_status_and_settlement
$s = fresh();
$i = $s->createItem(base(), []);
$s->updateItem($i['id'], ['status' => 'diterima', 'settlement' => 'Fasa 2']);
$got = $s->item($i['id']);
check($got['status'] === 'diterima' && $got['settlement'] === 'Fasa 2', 'update_status_and_settlement');
check($s->items('PRC', null, 'diterima') !== [] && $s->items('PRC', null, 'selesai') === [], 'items_filter_status');

// image_path_blocks_traversal
$s = fresh();
$i = $s->createItem(base(), [png()]);
check($s->imagePath('../bengkel.sqlite') === null, 'image_path_blocks_traversal');
check($s->imagePath($s->item($i['id'])['images'][0]) !== null, 'image_path_allows_shot');

// default_department
check(default_department('2026-11-26') === 'KEJ' && default_department('2026-11-23') === 'PRC'
    && default_department('2026-11-25') === 'LSK' && default_department('2026-11-27') === 'OSC'
    && default_department('2026-12-01') === 'PRC', 'default_department');

// documents_roundtrip_original_name
$s = fresh();
$doc = ['path' => tempnam(sys_get_temp_dir(), 'd'), 'name' => 'Garis Panduan PKM 2025.pdf'];
file_put_contents($doc['path'], "%PDF-1.4\n%test");
$i = $s->createItem(base(['kind' => 'rujukan']), [], [$doc]);
$d = $s->item($i['id'])['documents'];
check(count($d) === 1 && $d[0]['original_name'] === 'Garis Panduan PKM 2025.pdf' && $s->documentPath($d[0]['file']) !== null, 'documents_roundtrip_original_name');

// rejects_bad_document
foreach ([['virus.exe', 'MZ'], ['nota.pdf', '']] as [$name, $body]) {
    $p = tempnam(sys_get_temp_dir(), 'd');
    file_put_contents($p, $body);
    $before = count($s->items('PRC', null, null));
    $threw = false;
    try {
        $s->createItem(base(), [], [['path' => $p, 'name' => $name]]);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    check($threw && count($s->items('PRC', null, null)) === $before, 'rejects_bad_document '.$name);
}

// add_and_remove_document_on_update
$p = tempnam(sys_get_temp_dir(), 'd');
file_put_contents($p, 'a,b');
$s->updateItem($i['id'], [], [], [], [['path' => $p, 'name' => 'Fi.xlsx']]);
$d = $s->item($i['id'])['documents'];
check(count($d) === 2, 'add_document_on_update');
$s->updateItem($i['id'], [], [], [], [], [$d[0]['file']]);
check(count($s->item($i['id'])['documents']) === 1, 'remove_document_on_update');
check($s->documentPath('../bengkel.sqlite') === null, 'document_path_blocks_traversal');

// timezone_is_malaysia (rows use SQLite localtime; PHP dates must agree)
check(date_default_timezone_get() === 'Asia/Kuala_Lumpur', 'timezone_is_malaysia');

// Exact lookup across days/departments, with local preference and no ambiguous guess.
$s = fresh();
$s->addAttendee(['staff_no' => '00123', 'name' => 'Nama Asal', 'department' => 'PRC', 'post' => 'Pegawai', 'unit' => 'Unit A']);
check($s->staffProfile('00123', 'BGN') === ['name' => 'Nama Asal', 'post' => 'Pegawai', 'unit' => 'Unit A'], 'staff_lookup_other_department');
check($s->staffProfile('123', 'BGN') === null && $s->staffProfile('missing', 'BGN') === null, 'staff_lookup_exact_number_only');
check($s->staffProfile("' OR 1=1 --", 'BGN') === null, 'staff_lookup_parameterised');
$s->addAttendee(['staff_no' => '00123', 'name' => 'Nama Berbeza', 'department' => 'BGN']);
check($s->staffProfile('00123', 'LSK') === null, 'staff_lookup_refuses_conflicting_profiles');
check($s->staffProfile('00123', 'PRC')['name'] === 'Nama Asal', 'staff_lookup_prefers_selected_department');
check(count($s->attendees('LSK')) === 0, 'staff_lookup_does_not_register');

$staff = ['staff_number' => '00123', 'name' => 'Nama Kakitangan', 'account_type' => 'staff', 'is_active' => true, 'email' => 'private@example.test', 'password' => 'never-return'];
check(linked_staff_profile('00123', fn () => $staff) === ['name' => 'Nama Kakitangan', 'post' => '', 'unit' => ''], 'linked_staff_returns_only_registration_fields');
foreach ([['account_type' => 'public'], ['is_active' => false], ['staff_number' => '123'], ['name' => '']] as $changes) {
    check(linked_staff_profile('00123', fn () => array_replace($staff, $changes)) === null, 'linked_staff_rejects_ineligible_or_mismatched_record');
}
check(linked_staff_profile('00123', fn () => null) === null, 'linked_staff_missing_is_manual');
check(linked_staff_profile("' OR 1=1 --", fn () => throw new Exception('Must not call')) === null, 'linked_staff_rejects_invalid_number_before_query');
check(linked_staff_profile('00123', fn () => throw new RuntimeException('Unavailable')) === null, 'linked_staff_outage_keeps_workshop_usable');

$directoryConfig = ['url' => 'https://directory.example.test/staff', 'basic_username' => 'test', 'basic_password' => 'test', 'api_key' => 'key', 'api_token' => 'test'];
$directoryRow = ['NOSTAFF' => '00123', 'NAMASTAFF' => 'Nama MBSP', 'JAWATANSTAFF' => 'Pegawai', 'DESCJABATANSTAFF' => 'Jabatan', 'NOIC' => 'private', 'EMEL' => 'private'];
$send = function ($config, $body) use ($directoryRow) {
    check($body === ['key' => 'test', 'nostaff' => '00123'], 'directory_sends_token_and_number_without_employee_password');

    return ['status' => 'success', 'data' => [$directoryRow]];
};
check(mbsp_directory_profile('00123', $directoryConfig, $send) === ['name' => 'Nama MBSP', 'post' => 'Pegawai', 'unit' => 'Jabatan'], 'directory_unwraps_response_and_minimises_personal_data');
check(mbsp_directory_profile('00123', $directoryConfig, fn () => $directoryRow) !== null, 'directory_accepts_documented_flat_response');
foreach ([null, ['status' => 'error', 'data' => [$directoryRow]], ['status' => 'success', 'data' => []], array_replace($directoryRow, ['NOSTAFF' => '123']), array_replace($directoryRow, ['NAMASTAFF' => ''])] as $invalid) {
    check(mbsp_directory_profile('00123', $directoryConfig, fn () => $invalid) === null, 'directory_rejects_missing_error_or_mismatched_profile');
}
check(mbsp_directory_profile('00123', array_replace($directoryConfig, ['url' => 'http://directory.example.test']), fn () => throw new Exception('Must not call')) === null, 'directory_requires_tls');
check(mbsp_directory_profile('00123', $directoryConfig, fn () => throw new RuntimeException('Offline')) === null, 'directory_outage_allows_local_fallback');

// summary_downloads
$s = fresh();
$s->createItem(base(['department' => 'KEJ', 'comment' => 'Ulasan <b>satu</b>']), [png()]);
$rows = $s->items('KEJ', null, null);
$doc = summary_document('KEJ', 'semua', $rows, [], 'body{}', fn ($f) => 'data:image/png;base64,QUJD');
check(str_contains($doc, '<img src="data:image/png;base64,QUJD"') && ! str_contains($doc, '/gambar/'), 'summary_document_embeds_images_without_site_links');
check(str_contains($doc, 'Ulasan &lt;b&gt;satu&lt;/b&gt;') && str_contains($doc, '<style>body{}</style>'), 'summary_document_escapes_comments_and_inlines_css');
check(str_contains($doc, '2026-11-26, 2026-11-27'), 'summary_document_all_dates_label');
$zipDoc = summary_document('KEJ', '2026-11-26', $rows, [], '', fn ($f) => 'gambar/'.rawurlencode($f));
check(str_contains($zipDoc, 'href="gambar/KEJ-001'), 'summary_document_zip_uses_relative_images');
$page = page_downloads([['dept' => 'KEJ', 'date' => '2026-11-26', 'items' => 3, 'attendees' => 2], ['dept' => 'KEJ', 'date' => 'semua', 'items' => 5, 'attendees' => 2]]);
check(str_contains($page, 'Khamis, 26/11/2026') && str_contains($page, 'Semua tarikh'), 'downloads_page_names_each_day');
check(str_contains($page, '/muat-turun/ringkasan.html?jabatan=KEJ&amp;tarikh=2026-11-26') && str_contains($page, '/muat-turun/pakej.zip?jabatan=KEJ&amp;tarikh=semua'), 'downloads_page_links_per_department_day');

// workshop_summary_covers_every_department
$s = fresh();
$s->createItem(base(['department' => 'PRC', 'kind' => 'sah']), [png()]);
$s->createItem(base(['department' => 'KEJ', 'kind' => 'soalan']), []);
$s->createItem(base(['department' => 'KEJ', 'kind' => 'soalan']), []);
$parts = [];
foreach (array_keys(DEPARTMENTS) as $code) {
    $parts[$code] = ['items' => $s->items($code, null, null), 'attendees' => $s->attendees($code)];
}
$w = workshop_document($parts, '', fn ($f) => 'data:image/png;base64,QUJD');
check(substr_count($w, '<div class="dept-part">') === count(DEPARTMENTS), 'workshop_summary_has_a_part_per_department');
check(str_contains($w, '<tfoot><tr><th colspan="2">Jumlah</th><th>1</th><th>0</th><th>0</th><th>2</th><th>0</th><th>3</th>'), 'workshop_summary_totals_by_category');
check(str_contains($w, 'PRC-001') && str_contains($w, 'KEJ-002') && str_contains($w, 'data:image/png;base64,QUJD'), 'workshop_summary_includes_items_and_images');
check(str_contains($w, '23/11/2026 – 27/11/2026'), 'workshop_summary_date_range');

echo $failures === 0 ? "ALL PASS\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
