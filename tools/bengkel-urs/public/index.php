<?php

declare(strict_types=1);

// Front controller for `php -S 127.0.0.1:8090 -t public public/index.php`.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (PHP_SAPI === 'cli-server' && in_array($path, ['/app.css', '/app.js'], true)) {
    return false; // let the built-in server send static files
}

require __DIR__.'/../lib/store.php';
require __DIR__.'/../lib/views.php';
require __DIR__.'/../lib/staff.php';
require __DIR__.'/../lib/directory.php';

ini_set('session.gc_maxlifetime', (string) (14 * 86400)); // long idle discussions must not expire the form
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$dataDir = dirname(__DIR__).DIRECTORY_SEPARATOR.'data';
$store = Store::open($dataDir);
$pendingDir = $dataDir.DIRECTORY_SEPARATOR.'pending';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function dept_param(): string
{
    $d = (string) ($_REQUEST['jabatan'] ?? $_POST['department'] ?? '');

    return isset(DEPARTMENTS[$d]) ? $d : default_department(date('Y-m-d'));
}

function redirect(string $to): never
{
    header('Location: '.$to, true, 303);
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = [$type, $msg];
}

/** @return list<array{data:string,mime:string}> */
function posted_images(): array
{
    $out = [];
    foreach ((array) ($_POST['images'] ?? []) as $url) {
        if (! preg_match('#^data:(image/(?:png|jpeg));base64,(.+)$#s', (string) $url, $m)) {
            throw new InvalidArgumentException('Hanya gambar PNG atau JPEG diterima.');
        }
        $out[] = ['mime' => $m[1], 'data' => (string) base64_decode($m[2], true)];
    }

    return $out;
}

/**
 * Uploaded documents are moved into data/pending first, so a failed save can re-show them
 * without asking the presenter to pick the files again. Returns list of [path, name, token].
 */
function stash_documents(string $pendingDir): array
{
    if (! is_dir($pendingDir)) {
        mkdir($pendingDir, 0777, true);
    }
    foreach (glob($pendingDir.DIRECTORY_SEPARATOR.'*') ?: [] as $old) {
        if (filemtime($old) < time() - 86400) {
            @unlink($old); // abandoned uploads from forms that were never saved
        }
    }
    $out = [];
    $errors = [];
    $f = $_FILES['documents'] ?? null;
    foreach ((array) ($f['name'] ?? []) as $k => $name) {
        $err = $f['error'][$k];
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $errors[] = "Muat naik gagal: $name".(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? ' (melebihi had saiz)' : '');
            continue;
        }
        $token = bin2hex(random_bytes(16));
        if (move_uploaded_file($f['tmp_name'][$k], $pendingDir.DIRECTORY_SEPARATOR.$token)) {
            $out[] = ['path' => $pendingDir.DIRECTORY_SEPARATOR.$token, 'name' => (string) $name, 'token' => $token];
        }
    }
    foreach ((array) ($_POST['pending_docs'] ?? []) as $entry) {
        [$token, $name] = array_pad(explode('|', (string) $entry, 2), 2, '');
        $path = $pendingDir.DIRECTORY_SEPARATOR.$token;
        if (preg_match('/^[a-f0-9]{32}$/', $token) && is_file($path)) {
            $out[] = ['path' => $path, 'name' => $name, 'token' => $token];
        }
    }
    $GLOBALS['stashed_documents'] = $out;
    if ($errors) {
        throw new InvalidArgumentException(implode(' ', $errors));
    }

    return array_map(fn ($d) => ['path' => $d['path'], 'name' => $d['name']], $out);
}

function clear_stash(): void
{
    foreach ($GLOBALS['stashed_documents'] ?? [] as $d) {
        @unlink($d['path']);
    }
}

function pending_images(): array
{
    return array_values(array_filter((array) ($_POST['images'] ?? []),
        fn ($u) => is_string($u) && preg_match('#^data:image/(?:png|jpeg);base64,#', $u) && strlen($u) < MAX_IMAGE_BYTES * 1.4));
}

/** Message for a failed save; the form is re-shown with everything the presenter typed and pasted. */
function save_error(Throwable $e): string
{
    if ($e instanceof InvalidArgumentException) {
        return $e->getMessage();
    }
    error_log('[bengkel-urs] '.$e);

    return 'Ralat sistem — ulasan BELUM disimpan. Tekan Simpan sekali lagi. ('.$e->getMessage().')';
}

$csrfOk = $method !== 'POST' || hash_equals($_SESSION['csrf'], (string) ($_POST['_token'] ?? ''));
if (! $csrfOk && ! preg_match('#^/item(/\d+)?$#', $path)) {
    http_response_code(419);
    exit('Sesi tamat. Muat semula halaman.');
}
function summary_date(string $dept, string $raw): string
{
    if ($raw === 'semua' || in_array($raw, DEPARTMENTS[$dept]['dates'], true)) {
        return $raw;
    }
    $today = date('Y-m-d');

    return in_array($today, DEPARTMENTS[$dept]['dates'], true) ? $today : 'semua';
}

function items_csv(array $items): string
{
    $csv = fopen('php://temp', 'w+');
    fwrite($csv, "ï»¿");
    fputcsv($csv, ['Rujukan', 'Jabatan', 'Jenis permohonan', 'Kategori', 'Ulasan', 'Dibangkitkan oleh', 'No. staf', 'Jawatan', 'Unit',
        'Halaman iNDECS', 'Status', 'Penyelesaian', 'Tarikh', 'Gambar', 'Dokumen'], ',', '"', '');
    foreach ($items as $r) {
        fputcsv($csv, [$r['ref'], DEPARTMENTS[$r['department']]['name'], $r['app_type'], KINDS[$r['kind']], $r['comment'], $r['attendee_name'] ?? '',
            $r['staff_no'] ?? '', $r['post'] ?? '', $r['unit'] ?? '', $r['page_url'], STATUSES[$r['status']], $r['settlement'],
            $r['created_at'], implode('; ', $r['images']), implode('; ', array_column($r['documents'], 'original_name'))], ',', '"', '');
    }
    rewind($csv);

    return stream_get_contents($csv);
}

function summary_css(): string
{
    return file_get_contents(dirname(__DIR__, 3).'/public/css/tokens.css')."
".file_get_contents(__DIR__.'/app.css');
}

function workshop_parts(Store $store): array
{
    $parts = [];
    foreach (array_keys(DEPARTMENTS) as $code) {
        $parts[$code] = ['items' => $store->items($code, null, null), 'attendees' => $store->attendees($code)];
    }

    return $parts;
}

function zip_files(ZipArchive $zip, Store $store, string $prefix, array $items): void
{
    foreach ($items as $r) {
        foreach ($r['images'] as $f) {
            if ($p = $store->imagePath($f)) {
                $zip->addFile($p, $prefix.'gambar/'.$f);
            }
        }
        foreach ($r['documents'] as $d) {
            if ($p = $store->documentPath($d['file'])) {
                $zip->addFile($p, $prefix.'dokumen/'.$r['ref'].' - '.$d['original_name']);
            }
        }
    }
}

function embed_image(Store $store): callable
{
    return function (string $f) use ($store): string {
        $p = $store->imagePath($f);

        return $p === null ? '' : 'data:'.(str_ends_with($p, '.png') ? 'image/png' : 'image/jpeg').';base64,'.base64_encode(file_get_contents($p));
    };
}

function send_zip(string $zipPath, string $name): never
{
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    header('Content-Length: '.filesize($zipPath));
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

function require_csrf(bool $ok): void
{
    if (! $ok) {
        throw new InvalidArgumentException('Sesi tamat atau gambar terlalu besar — semak dan tekan Simpan sekali lagi.');
    }
}

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$blankItem = ['app_type' => '', 'kind' => '', 'comment' => '', 'attendee_id' => null, 'page_url' => '', 'images' => []];

try {
    switch (true) {
        case $path === '/kakitangan' && $method === 'POST':
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            $number = trim(is_string($_POST['staff_no'] ?? null) ? $_POST['staff_no'] : '');
            $department = is_string($_POST['department'] ?? null) ? $_POST['department'] : '';
            if (! preg_match('/^[0-9]{1,30}$/D', $number) || ! isset(DEPARTMENTS[$department])) {
                http_response_code(422);
                exit(json_encode(['error' => 'Masukkan no. staf dan jabatan yang sah.']));
            }
            $attempts = array_values(array_filter($_SESSION['staff_lookup_times'] ?? [], fn ($time) => $time > time() - 60));
            if (count($attempts) >= 60) {
                http_response_code(429);
                header('Retry-After: 60');
                exit(json_encode(['error' => 'Terlalu banyak carian. Cuba semula sebentar lagi.']));
            }
            $attempts[] = time();
            $_SESSION['staff_lookup_times'] = $attempts;
            $profile = mbsp_directory_profile($number);
            $source = 'mbsp';
            if ($profile === null) {
                $profile = linked_staff_profile($number);
                $source = $profile !== null ? 'indecs' : 'bengkel';
            }
            $saved = $store->staffProfile($number, $department);
            if ($profile === null) {
                $profile = $saved;
            } elseif ($source !== 'mbsp' && $saved !== null && mb_strtolower($saved['name']) === mb_strtolower($profile['name'])) {
                $profile['post'] = $saved['post'];
                $profile['unit'] = $saved['unit'];
            }
            exit(json_encode(['profile' => $profile, 'source' => $source], JSON_UNESCAPED_UNICODE));

        case $path === '/tokens.css':
            header('Content-Type: text/css; charset=utf-8');
            readfile(dirname(__DIR__, 3).'/public/css/tokens.css');
            exit;

        case preg_match('#^/gambar/([^/]+)$#', $path, $m) === 1:
            $file = $store->imagePath(rawurldecode($m[1]));
            if ($file === null) {
                http_response_code(404);
                exit('Tiada');
            }
            header('Content-Type: '.(str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg'));
            header('Cache-Control: private, max-age=86400');
            readfile($file);
            exit;

        case preg_match('#^/dokumen/([^/]+)$#', $path, $m) === 1:
            $file = rawurldecode($m[1]);
            $doc = $store->documentPath($file);
            if ($doc === null) {
                http_response_code(404);
                exit('Tiada');
            }
            $name = $store->documentName($file) ?? $file;
            header('Content-Type: application/octet-stream');
            header('Content-Length: '.filesize($doc));
            header("Content-Disposition: attachment; filename=\"".str_replace('"', '', $file)."\"; filename*=UTF-8''".rawurlencode($name));
            readfile($doc);
            exit;

        case $path === '/' && $method === 'GET':
            $dept = dept_param();
            $item = $blankItem + [];
            $item['app_type'] = $_SESSION['last_type'][$dept] ?? department_types($dept)[0];
            $recent = array_slice(array_reverse($store->items($dept, null, null)), 0, 8);
            echo layout('Rekod ulasan', $dept, 'entry', page_entry($dept, $store->attendees($dept), $item, [], $recent));
            exit;

        case $path === '/item' && $method === 'POST':
            $dept = dept_param();
            try {
                $docs = stash_documents($pendingDir);
                require_csrf($csrfOk);
                $created = $store->createItem($_POST, posted_images(), $docs);
                clear_stash();
            } catch (Throwable $e) {
                $_SESSION['flash'] = ['error', save_error($e)];
                $item = array_merge($blankItem, array_intersect_key($_POST, array_flip(['app_type', 'kind', 'comment', 'attendee_id', 'page_url'])));
                $recent = array_slice(array_reverse($store->items($dept, null, null)), 0, 8);
                http_response_code(422);
                echo layout('Rekod ulasan', $dept, 'entry', page_entry($dept, $store->attendees($dept), $item, pending_images(), $recent, $GLOBALS['stashed_documents'] ?? []));
                exit;
            }
            $_SESSION['last_type'][$dept] = $created['app_type'];
            flash('ok', $created['ref'].' disimpan.');
            redirect(url('/', ['jabatan' => $dept]));

        case preg_match('#^/item/(\d+)$#', $path, $m) === 1:
            $item = $store->item((int) $m[1]);
            if ($item === null) {
                http_response_code(404);
                exit('Item tidak dijumpai.');
            }
            $dept = $item['department'];
            if ($method === 'POST') {
                $fields = array_intersect_key($_POST, array_flip(['app_type', 'kind', 'comment', 'attendee_id', 'page_url', 'status', 'settlement']));
                try {
                    $docs = stash_documents($pendingDir);
                    require_csrf($csrfOk);
                    $store->updateItem($item['id'], $fields, posted_images(), (array) ($_POST['remove_images'] ?? []),
                        $docs, (array) ($_POST['remove_documents'] ?? []));
                    clear_stash();
                    flash('ok', $item['ref'].' dikemas kini.');
                    redirect(url('/senarai', ['jabatan' => $dept]));
                } catch (Throwable $e) {
                    $_SESSION['flash'] = ['error', save_error($e)];
                    $item = array_merge($item, $fields);
                    http_response_code(422);
                }
            }
            echo layout($item['ref'], $dept, 'senarai', page_edit($item, $store->attendees($dept), $method === 'POST' ? pending_images() : [], $GLOBALS['stashed_documents'] ?? []));
            exit;

        case $path === '/senarai':
            $dept = dept_param();
            $kind = isset(KINDS[$_GET['jenis'] ?? '']) ? $_GET['jenis'] : null;
            $status = isset(STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : null;
            echo layout('Senarai', $dept, 'senarai', page_list($dept, $store->items($dept, $kind, $status), $kind, $status));
            exit;

        case $path === '/kehadiran' && $method === 'POST':
            $dept = dept_param();
            try {
                $id = $store->addAttendee($_POST + ['department' => $dept]);
            } catch (InvalidArgumentException $e) {
                if ($wantsJson) {
                    header('Content-Type: application/json');
                    http_response_code(422);
                    exit(json_encode(['error' => $e->getMessage()]));
                }
                flash('error', $e->getMessage());
                redirect(url('/kehadiran', ['jabatan' => $dept]));
            }
            if ($wantsJson) {
                header('Content-Type: application/json');
                $a = $store->attendee($id);
                exit(json_encode(['id' => $id, 'label' => attendee_label($a)]));
            }
            flash('ok', 'Peserta didaftarkan.');
            redirect(url('/kehadiran', ['jabatan' => $dept]));

        case $path === '/kehadiran':
            $dept = dept_param();
            echo layout('Kehadiran', $dept, 'kehadiran', page_attendees($dept, $store->attendees($dept)));
            exit;

        case $path === '/ringkasan':
            $dept = dept_param();
            $date = summary_date($dept, (string) ($_GET['tarikh'] ?? ''));
            $items = $store->items($dept, null, null, $date === 'semua' ? null : $date);
            echo layout('Ringkasan', $dept, 'ringkasan', page_summary($dept, $date, $items, $store->attendees($dept)));
            exit;

        case $path === '/eksport.csv' || $path === '/eksport.zip':
            $dept = dept_param();
            $items = $store->items($dept, null, null);
            $content = items_csv($items);
            $name = 'bengkel-urs-'.DEPARTMENTS[$dept]['slug'].'-'.date('Ymd-His');
            if ($path === '/eksport.csv') {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="'.$name.'.csv"');
                exit($content);
            }
            $zipPath = tempnam(sys_get_temp_dir(), 'bkl');
            $zip = new ZipArchive();
            $zip->open($zipPath, ZipArchive::OVERWRITE);
            $zip->addFromString($name.'.csv', $content);
            zip_files($zip, $store, '', $items);
            $zip->close();
            send_zip($zipPath, $name.'.zip');

        case $path === '/muat-turun':
            $rows = [];
            foreach (DEPARTMENTS as $code => $d) {
                $people = count($store->attendees($code));
                foreach (count($d['dates']) > 1 ? [...$d['dates'], 'semua'] : $d['dates'] as $date) {
                    $n = count($store->items($code, null, null, $date === 'semua' ? null : $date));
                    $rows[] = ['dept' => $code, 'date' => $date, 'items' => $n, 'attendees' => $people];
                }
            }
            echo layout('Muat turun', dept_param(), 'muat-turun', page_downloads($rows));
            exit;

        case $path === '/muat-turun/ringkasan.html' || $path === '/muat-turun/pakej.zip':
            $dept = dept_param();
            $date = summary_date($dept, (string) ($_GET['tarikh'] ?? ''));
            $items = $store->items($dept, null, null, $date === 'semua' ? null : $date);
            $attendees = $store->attendees($dept);
            $name = 'ringkasan-bengkel-urs-'.DEPARTMENTS[$dept]['slug'].'-'.($date === 'semua' ? 'semua-tarikh' : $date);
            if ($path === '/muat-turun/ringkasan.html') {
                header('Content-Type: text/html; charset=utf-8');
                header('Content-Disposition: attachment; filename="'.$name.'.html"');
                exit(summary_document($dept, $date, $items, $attendees, summary_css(), embed_image($store)));
            }
            $zipPath = tempnam(sys_get_temp_dir(), 'bkl');
            $zip = new ZipArchive();
            $zip->open($zipPath, ZipArchive::OVERWRITE);
            $zip->addFromString($name.'/ringkasan.html', summary_document($dept, $date, $items, $attendees, summary_css(), fn (string $f): string => 'gambar/'.rawurlencode($f)));
            $zip->addFromString($name.'/ulasan.csv', items_csv($items));
            zip_files($zip, $store, $name.'/', $items);
            $zip->close();
            send_zip($zipPath, $name.'.zip');

        case $path === '/ringkasan/bengkel':
            echo layout('Ringkasan keseluruhan', dept_param(), 'muat-turun', page_workshop(workshop_parts($store)));
            exit;

        case $path === '/muat-turun/bengkel.html' || $path === '/muat-turun/bengkel.zip':
            $parts = workshop_parts($store);
            $name = 'ringkasan-bengkel-urs-keseluruhan-'.date('Ymd');
            if ($path === '/muat-turun/bengkel.html') {
                header('Content-Type: text/html; charset=utf-8');
                header('Content-Disposition: attachment; filename="'.$name.'.html"');
                exit(workshop_document($parts, summary_css(), embed_image($store)));
            }
            $all = array_merge(...array_column(array_values($parts), 'items'));
            $zipPath = tempnam(sys_get_temp_dir(), 'bkl');
            $zip = new ZipArchive();
            $zip->open($zipPath, ZipArchive::OVERWRITE);
            $zip->addFromString($name.'/ringkasan.html', workshop_document($parts, summary_css(), fn (string $f): string => 'gambar/'.rawurlencode($f)));
            $zip->addFromString($name.'/ulasan.csv', items_csv($all));
            zip_files($zip, $store, $name.'/', $all);
            $zip->close();
            send_zip($zipPath, $name.'.zip');

        default:
            http_response_code(404);
            echo 'Halaman tidak dijumpai.';
    }
} catch (InvalidArgumentException $e) {
    flash('error', $e->getMessage());
    redirect(url('/', ['jabatan' => dept_param()]));
}
