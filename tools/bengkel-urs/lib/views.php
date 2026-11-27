<?php

declare(strict_types=1);

function e(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path, array $query = []): string
{
    $query = array_filter($query, fn ($v) => $v !== null && $v !== '');

    return $path.($query ? '?'.http_build_query($query) : '');
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="'.e($_SESSION['csrf']).'">';
}

function layout(string $title, string $dept, string $active, string $body): string
{
    $tabs = '';
    foreach (DEPARTMENTS as $code => $d) {
        $on = $code === $dept ? ' aria-current="page"' : '';
        $tabs .= '<a class="dept dept-'.e($d['slug']).'"'.$on.' href="'.e(url($active === 'entry' ? '/' : '/'.$active, ['jabatan' => $code])).'">'.e($d['short']).'</a>';
    }
    $nav = '';
    foreach (['entry' => 'Rekod ulasan', 'senarai' => 'Senarai', 'kehadiran' => 'Kehadiran', 'ringkasan' => 'Ringkasan', 'muat-turun' => 'Muat turun'] as $key => $label) {
        $on = $key === $active ? ' aria-current="page"' : '';
        $nav .= '<a'.$on.' href="'.e(url($key === 'entry' ? '/' : '/'.$key, ['jabatan' => $dept])).'">'.e($label).'</a>';
    }
    $flash = '';
    if (! empty($_SESSION['flash'])) {
        [$type, $msg] = $_SESSION['flash'];
        $flash = '<p class="flash flash-'.e($type).'" role="status">'.e($msg).'</p>';
        unset($_SESSION['flash']);
    }

    return '<!doctype html><html lang="ms"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>'.e($title).' — Bengkel URS iNDECS</title><link rel="stylesheet" href="/tokens.css"><link rel="stylesheet" href="/app.css"></head>'
        .'<body><header class="top"><div class="brand"><strong>Bengkel URS iNDECS</strong><span>'.e(DEPARTMENTS[$dept]['name']).'</span></div>'
        .'<nav class="depts" aria-label="Jabatan">'.$tabs.'</nav><nav class="pages" aria-label="Halaman">'.$nav.'</nav></header>'
        .'<main>'.$flash.$body.'</main><script src="/app.js"></script></body></html>';
}

function human_size(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
}

function attendee_label(array $a): string
{
    return $a['staff_no'].' — '.$a['name'].($a['unit'] !== '' ? ' ('.$a['unit'].')' : '');
}

function item_form(string $dept, array $attendees, array $item, array $pending = [], bool $edit = false, array $pendingDocs = []): string
{
    $types = department_types($dept);
    if ($item['app_type'] !== '' && ! in_array($item['app_type'], $types, true)) {
        $types[] = $item['app_type'];
    }
    $typeOpts = '';
    foreach ($types as $t) {
        $typeOpts .= '<option'.($t === $item['app_type'] ? ' selected' : '').'>'.e($t).'</option>';
    }
    $kinds = '';
    foreach (KINDS as $k => $label) {
        $kinds .= '<label class="kind kind-'.e($k).'"><input type="radio" name="kind" value="'.e($k).'" required'
            .($k === $item['kind'] ? ' checked' : '').'><span>'.e($label).'</span></label>';
    }
    $att = '<option value="">— Tidak dinyatakan —</option>';
    foreach ($attendees as $a) {
        $att .= '<option value="'.(int) $a['id'].'"'.((int) $a['id'] === (int) ($item['attendee_id'] ?? 0) ? ' selected' : '').'>'.e(attendee_label($a)).'</option>';
    }
    $existing = '';
    foreach ($item['images'] ?? [] as $file) {
        $existing .= '<figure class="shot"><img src="/gambar/'.e($file).'" alt="Tangkapan skrin '.e($file).'">'
            .'<label class="remove"><input type="checkbox" name="remove_images[]" value="'.e($file).'"> Buang</label></figure>';
    }
    $pend = '';
    foreach ($pending as $dataUrl) {
        $pend .= '<figure class="shot" data-pending><img src="'.e($dataUrl).'" alt="Tangkapan skrin baharu">'
            .'<input type="hidden" name="images[]" value="'.e($dataUrl).'"><button type="button" class="remove" data-remove>Buang</button></figure>';
    }
    $docs = '';
    foreach ($item['documents'] ?? [] as $d) {
        $docs .= '<li><a href="/dokumen/'.e($d['file']).'">'.e($d['original_name']).'</a> <span class="muted">'.e(human_size((int) $d['size'])).'</span>'
            .' <label class="inline"><input type="checkbox" name="remove_documents[]" value="'.e($d['file']).'"> Buang</label></li>';
    }
    foreach ($pendingDocs as $d) {
        $docs .= '<li data-pending-doc>'.e($d['name']).' <span class="muted">(belum disimpan)</span>'
            .'<input type="hidden" name="pending_docs[]" value="'.e($d['token'].'|'.$d['name']).'"> <button type="button" class="link" data-remove-doc>Buang</button></li>';
    }
    $accept = implode(',', array_map(fn ($x) => '.'.$x, DOCUMENT_EXTENSIONS));
    $docField = '<div class="docs" data-doc-drop><p class="docs-title"><strong>Dokumen (pilihan)</strong> — PDF, Word, Excel, PowerPoint, DWG, ZIP; maksimum 50 MB setiap fail</p>'
        .'<input type="file" id="doc-input" name="documents[]" multiple accept="'.e($accept).'" data-doc-input class="visually-hidden">'
        .'<p class="docs-actions"><label for="doc-input" class="button secondary">+ Tambah dokumen</label>'
        .'<span class="muted">boleh pilih beberapa fail, tambah berulang kali, atau seret fail ke sini</span></p>'
        .'<ul class="doc-list" data-doc-list>'.$docs.'</ul></div>';

    $status = '';
    if ($edit) {
        $opts = '';
        foreach (STATUSES as $k => $label) {
            $opts .= '<option value="'.e($k).'"'.($k === $item['status'] ? ' selected' : '').'>'.e($label).'</option>';
        }
        $status = '<div class="row two"><label>Status<select name="status">'.$opts.'</select></label>'
            .'<label>Catatan penyelesaian<textarea name="settlement" rows="3">'.e($item['settlement']).'</textarea></label></div>';
    }

    return csrf_field().'<input type="hidden" name="department" value="'.e($dept).'">'
        .'<fieldset class="kinds"><legend>Kategori</legend>'.$kinds.'</fieldset>'
        .'<div class="row two"><label>Jenis permohonan<select name="app_type" required>'.$typeOpts.'</select></label>'
        .'<label>Dibangkitkan oleh<span class="with-action"><select name="attendee_id" data-attendees>'.$att.'</select>'
        .'<button type="button" class="secondary" data-open-register>+ Daftar</button></span></label></div>'
        .'<label>Ulasan (dipersetujui bersama)<textarea name="comment" rows="5" required data-autofocus>'.e($item['comment']).'</textarea></label>'
        .'<label>Halaman iNDECS (pilihan)<input name="page_url" value="'.e($item['page_url']).'" placeholder="cth. /perancang/01J…"></label>'
        .'<div class="paste" data-paste tabindex="0"><p><strong>Tampal tangkapan skrin di sini</strong> — Ctrl+V (boleh lebih daripada satu)</p>'
        .'<div class="shots" data-shots>'.$existing.$pend.'</div></div>'
        .$docField.$status;
}

function register_dialog(string $dept): string
{
    return '<dialog data-register><form method="post" action="/kehadiran" data-register-form>'.csrf_field()
        .'<input type="hidden" name="department" value="'.e($dept).'"><h2>Daftar peserta</h2>'
        .attendee_fields().'<p class="error" data-register-error hidden></p>'
        .'<div class="actions"><button type="submit">Daftar</button><button type="button" class="secondary" data-close-register>Batal</button></div></form></dialog>';
}

function attendee_fields(): string
{
    return '<div class="row two"><label>No. staf<input name="staff_no" required autocomplete="off" maxlength="30" data-staff-lookup></label>'
        .'<label>Nama<input name="name" required autocomplete="off"></label></div>'
        .'<p class="muted" role="status" aria-live="polite" data-staff-status>Isi no. staf untuk mengesan nama, jawatan dan jabatan kakitangan MBSP.</p>'
        .'<div class="row two"><label>Jawatan<input name="post" autocomplete="off" placeholder="cth. Penolong Pengarah"></label>'
        .'<label>Unit / bahagian<input name="unit" autocomplete="off"></label></div>';
}

function page_entry(string $dept, array $attendees, array $item, array $pending, array $recent, array $pendingDocs = []): string
{
    $list = '';
    foreach ($recent as $r) {
        $list .= '<li><a href="/item/'.$r['id'].'"><strong>'.e($r['ref']).'</strong> '.e(KINDS[$r['kind']])
            .' · '.e(mb_strimwidth($r['comment'], 0, 90, '…')).'</a></li>';
    }

    return '<div class="entry"><form method="post" action="/item" class="card" enctype="multipart/form-data" data-item-form>'
        .'<h1>Rekod ulasan baharu</h1>'.item_form($dept, $attendees, $item, $pending, false, $pendingDocs)
        .'<div class="actions"><button type="submit">Simpan ulasan</button></div></form>'
        .'<aside class="card recent"><h2>Terkini</h2>'.($list ? '<ol>'.$list.'</ol>' : '<p class="muted">Belum ada ulasan.</p>')
        .'<a href="'.e(url('/senarai', ['jabatan' => $dept])).'">Lihat semua</a></aside></div>'.register_dialog($dept);
}

function page_edit(array $item, array $attendees, array $pending, array $pendingDocs = []): string
{
    return '<form method="post" action="/item/'.$item['id'].'" class="card" enctype="multipart/form-data" data-item-form>'
        .'<h1>'.e($item['ref']).' <small>direkod '.e($item['created_at']).'</small></h1>'
        .item_form($item['department'], $attendees, $item, $pending, true, $pendingDocs)
        .'<div class="actions"><button type="submit">Simpan perubahan</button><a class="button secondary" href="'
        .e(url('/senarai', ['jabatan' => $item['department']])).'">Kembali</a></div></form>'.register_dialog($item['department']);
}

function item_row(array $r, bool $print = false, ?callable $img = null): string
{
    $img ??= fn (string $f): string => '/gambar/'.$f;
    $who = $r['attendee_name'] ? e($r['attendee_name']).' <span class="muted">'.e($r['staff_no']).($r['unit'] ? ' · '.e($r['unit']) : '').'</span>' : '<span class="muted">—</span>';
    $shots = '';
    foreach ($r['images'] as $f) {
        $src = e($img($f));
        $tag = '<img src="'.$src.'" alt="Tangkapan skrin '.e($f).'"'.($print ? '' : ' loading="lazy"').'>';
        $shots .= str_starts_with($src, 'data:') ? $tag : '<a href="'.$src.'" target="_blank">'.$tag.'</a>';
    }
    $docs = '';
    foreach ($r['documents'] as $d) {
        $docs .= '<li>'.($print ? e($d['original_name']) : '<a href="/dokumen/'.e($d['file']).'">'.e($d['original_name']).'</a>')
            .' <span class="muted">'.e(human_size((int) $d['size'])).'</span></li>';
    }
    $ref = $print ? e($r['ref']) : '<a href="/item/'.$r['id'].'">'.e($r['ref']).'</a>';

    return '<article class="item status-'.e($r['status']).'"><header><strong class="ref">'.$ref.'</strong>'
        .'<span class="tag kind-'.e($r['kind']).'">'.e(KINDS[$r['kind']]).'</span><span class="tag">'.e($r['app_type']).'</span>'
        .'<span class="tag status">'.e(STATUSES[$r['status']]).'</span></header>'
        .'<p class="comment">'.nl2br(e($r['comment'])).'</p>'
        .'<p class="meta">Dibangkitkan oleh: '.$who.($r['page_url'] ? ' · Halaman: '.e($r['page_url']) : '').'</p>'
        .($r['settlement'] ? '<p class="settlement"><strong>Penyelesaian:</strong> '.nl2br(e($r['settlement'])).'</p>' : '')
        .($docs ? '<ul class="doc-list">'.$docs.'</ul>' : '')
        .($shots ? '<div class="thumbs">'.$shots.'</div>' : '').'</article>';
}

function page_list(string $dept, array $items, ?string $kind, ?string $status): string
{
    $kopts = '<option value="">Semua kategori</option>';
    foreach (KINDS as $k => $l) {
        $kopts .= '<option value="'.e($k).'"'.($k === $kind ? ' selected' : '').'>'.e($l).'</option>';
    }
    $sopts = '<option value="">Semua status</option>';
    foreach (STATUSES as $k => $l) {
        $sopts .= '<option value="'.e($k).'"'.($k === $status ? ' selected' : '').'>'.e($l).'</option>';
    }
    $rows = implode('', array_map('item_row', $items));

    return '<div class="toolbar"><h1>Senarai ulasan <small>'.count($items).' item</small></h1>'
        .'<form method="get" action="/senarai" class="filters"><input type="hidden" name="jabatan" value="'.e($dept).'">'
        .'<select name="jenis" onchange="this.form.submit()">'.$kopts.'</select><select name="status" onchange="this.form.submit()">'.$sopts.'</select></form>'
        .'<a class="button secondary" href="'.e(url('/eksport.csv', ['jabatan' => $dept])).'">Muat turun CSV</a>'
        .'<a class="button secondary" href="'.e(url('/eksport.zip', ['jabatan' => $dept])).'">CSV + gambar (ZIP)</a></div>'
        .($rows ?: '<p class="muted">Tiada ulasan.</p>');
}

function page_attendees(string $dept, array $attendees): string
{
    $rows = '';
    foreach ($attendees as $a) {
        $rows .= '<tr><td>'.e($a['staff_no']).'</td><td>'.e($a['name']).'</td><td>'.e($a['post']).'</td><td>'.e($a['unit']).'</td><td>'.e($a['created_at']).'</td></tr>';
    }

    return '<div class="panel-stack"><form method="post" action="/kehadiran" class="card">'.csrf_field()
        .'<input type="hidden" name="department" value="'.e($dept).'"><h1>Daftar peserta</h1>'
        .'<p class="muted">No. staf yang sama akan dikemas kini, bukan digandakan.</p>'.attendee_fields()
        .'<div class="actions"><button type="submit">Daftar</button></div></form>'
        .'<section class="card"><h2>Peserta ('.count($attendees).')</h2>'
        .($rows ? '<div class="table-wrap" tabindex="0" role="region" aria-label="Senarai peserta"><table><thead><tr><th>No. staf</th><th>Nama</th><th>Jawatan</th><th>Unit</th><th>Didaftar</th></tr></thead><tbody>'.$rows.'</tbody></table></div>'
            : '<p class="muted">Belum ada peserta.</p>').'</section></div>';
}

function summary_body(string $dept, string $date, array $items, array $attendees, ?callable $img = null): string
{
    $by = [];
    foreach ($items as $i) {
        $by[$i['kind']][] = $i;
    }
    $sections = '';
    foreach (KINDS as $k => $label) {
        if (empty($by[$k])) {
            continue;
        }
        $sections .= '<h2>'.e($label).' ('.count($by[$k]).')</h2>'.implode('', array_map(fn ($r) => item_row($r, true, $img), $by[$k]));
    }
    $att = '';
    foreach ($attendees as $a) {
        $att .= '<tr><td>'.e($a['staff_no']).'</td><td>'.e($a['name']).'</td><td>'.e($a['post']).'</td><td>'.e($a['unit']).'</td><td class="sign"></td></tr>';
    }

    return '<section class="summary"><h1>Ringkasan Bengkel URS iNDECS — '.e(DEPARTMENTS[$dept]['name']).'</h1>'
        .'<p>Tarikh: '.e(date_label($dept, $date)).' · Bilik Latihan Tingkat 13, Menara Bandaraya MBSP · '.count($items).' item</p>'
        .($sections ?: '<p class="muted">Tiada ulasan bagi tarikh ini.</p>')
        .'<h2>Kehadiran dan pengesahan</h2><table class="attendance"><thead><tr><th>No. staf</th><th>Nama</th><th>Jawatan</th><th>Unit</th><th>Tandatangan</th></tr></thead><tbody>'
        .($att ?: '<tr><td colspan="5" class="muted">Tiada peserta didaftarkan.</td></tr>').'</tbody></table>'
        .'<p>Kami mengesahkan senarai di atas mencerminkan perbincangan bengkel.</p></section>';
}

function date_label(string $dept, string $date): string
{
    return $date === 'semua' ? implode(', ', DEPARTMENTS[$dept]['dates']) : $date;
}

function page_summary(string $dept, string $date, array $items, array $attendees): string
{
    $dates = '';
    foreach (DEPARTMENTS[$dept]['dates'] as $d) {
        $dates .= '<option'.($d === $date ? ' selected' : '').'>'.e($d).'</option>';
    }
    $dates .= '<option value="semua"'.($date === 'semua' ? ' selected' : '').'>Semua tarikh</option>';

    return '<div class="toolbar no-print"><form method="get" action="/ringkasan" class="filters"><input type="hidden" name="jabatan" value="'.e($dept).'">'
        .'<label>Tarikh <select name="tarikh" onchange="this.form.submit()">'.$dates.'</select></label></form>'
        .'<button type="button" onclick="window.print()">Cetak</button>'
        .'<a class="button secondary" href="'.e(url('/muat-turun/ringkasan.html', ['jabatan' => $dept, 'tarikh' => $date])).'">Muat turun</a></div>'
        .summary_body($dept, $date, $items, $attendees);
}

function html_document(string $title, string $css, string $body): string
{
    return '<!doctype html><html lang="ms"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>'.e($title).' — Bengkel URS iNDECS</title><style>'.str_replace('</', '<\/', $css).'</style></head><body><main>'.$body.'</main></body></html>';
}

/** A standalone copy of the summary: styles inlined, images supplied by $img (data URLs or ZIP paths). */
function summary_document(string $dept, string $date, array $items, array $attendees, string $css, callable $img): string
{
    return html_document('Ringkasan '.DEPARTMENTS[$dept]['short'].' '.date_label($dept, $date), $css, summary_body($dept, $date, $items, $attendees, $img));
}

/** Whole workshop: an overview table, then every department's full summary on its own pages. @param array<string, array{items: array, attendees: array}> $parts */
function workshop_body(array $parts, ?callable $img = null): string
{
    $dates = array_merge(...array_column(DEPARTMENTS, 'dates'));
    $head = '<th>Jabatan</th><th>Tarikh</th>';
    foreach (KINDS as $label) {
        $head .= '<th>'.e($label).'</th>';
    }
    $rows = '';
    $total = array_fill_keys(array_keys(KINDS), 0);
    $people = 0;
    foreach ($parts as $code => $p) {
        $n = array_fill_keys(array_keys(KINDS), 0);
        foreach ($p['items'] as $r) {
            $n[$r['kind']]++;
            $total[$r['kind']]++;
        }
        $people += count($p['attendees']);
        $rows .= '<tr><td>'.e(DEPARTMENTS[$code]['name']).'</td><td>'.e(date_label($code, 'semua')).'</td><td>'.implode('</td><td>', $n).'</td>'
            .'<td>'.count($p['items']).'</td><td>'.count($p['attendees']).'</td></tr>';
    }
    $sections = '';
    foreach ($parts as $code => $p) {
        $sections .= '<div class="dept-part">'.summary_body($code, 'semua', $p['items'], $p['attendees'], $img).'</div>';
    }

    return '<section class="summary workshop-cover"><h1>Ringkasan Bengkel URS iNDECS</h1>'
        .'<p>'.e(date('j/n/Y', strtotime(min($dates))).' – '.date('j/n/Y', strtotime(max($dates)))).' · Bilik Latihan Tingkat 13, Menara Bandaraya MBSP · '
        .array_sum($total).' item · '.$people.' pendaftaran peserta</p>'
        .'<div class="table-wrap" tabindex="0" role="region" aria-label="Ringkasan mengikut jabatan"><table><thead><tr>'.$head.'<th>Jumlah</th><th>Peserta</th></tr></thead><tbody>'.$rows.'</tbody>'
        .'<tfoot><tr><th colspan="2">Jumlah</th><th>'.implode('</th><th>', $total).'</th><th>'.array_sum($total).'</th><th>'.$people.'</th></tr></tfoot></table></div></section>'
        .$sections;
}

function workshop_document(array $parts, string $css, callable $img): string
{
    return html_document('Ringkasan keseluruhan', $css, workshop_body($parts, $img));
}

function page_workshop(array $parts): string
{
    return '<div class="toolbar no-print"><button type="button" onclick="window.print()">Cetak</button>'
        .'<a class="button secondary" href="/muat-turun/bengkel.html">Muat turun</a></div>'.workshop_body($parts);
}

/** @param list<array{dept: string, date: string, items: int, attendees: int}> $rows */
function page_downloads(array $rows): string
{
    $days = ['Ahad', 'Isnin', 'Selasa', 'Rabu', 'Khamis', 'Jumaat', 'Sabtu'];
    $body = '';
    foreach ($rows as $r) {
        $q = ['jabatan' => $r['dept'], 'tarikh' => $r['date']];
        $when = $r['date'] === 'semua' ? 'Semua tarikh' : $days[(int) date('w', strtotime($r['date']))].', '.date('j/n/Y', strtotime($r['date']));
        $body .= '<tr><td>'.e($when).'</td><td>'.e(DEPARTMENTS[$r['dept']]['name']).'</td><td>'.$r['items'].'</td><td>'.$r['attendees'].'</td>'
            .'<td class="downloads"><a class="button" href="'.e(url('/muat-turun/ringkasan.html', $q)).'">Ringkasan (HTML)</a>'
            .'<a class="button secondary" href="'.e(url('/muat-turun/pakej.zip', $q)).'">Pakej ZIP</a>'
            .'<a class="button secondary" href="'.e(url('/ringkasan', $q)).'">Cetak / PDF</a></td></tr>';
    }

    return '<h1>Muat turun ringkasan</h1>'
        .'<section class="card whole"><h2>Seluruh bengkel</h2><p>Semua jabatan dan semua hari dalam satu ringkasan: jadual keseluruhan, kemudian ulasan dan kehadiran setiap jabatan.</p>'
        .'<p class="downloads"><a class="button" href="/muat-turun/bengkel.html">Ringkasan (HTML)</a><a class="button secondary" href="/muat-turun/bengkel.zip">Pakej ZIP</a>'
        .'<a class="button secondary" href="/ringkasan/bengkel">Cetak / PDF</a></p></section>'
        .'<h2>Mengikut hari</h2>'
        .'<p class="muted">Ringkasan (HTML) ialah satu fail yang lengkap dengan gambar dan boleh dibuka tanpa laman ini. '
        .'Pakej ZIP mengandungi ringkasan, CSV untuk Excel, gambar dan dokumen bagi hari tersebut. Cetak / PDF membuka ringkasan untuk dicetak atau disimpan sebagai PDF.</p>'
        .'<div class="table-wrap" tabindex="0" role="region" aria-label="Ringkasan mengikut hari"><table class="download-table"><thead><tr><th>Hari</th><th>Jabatan</th><th>Item</th><th>Peserta</th><th>Muat turun</th></tr></thead>'
        .'<tbody>'.$body.'</tbody></table></div>';
}
