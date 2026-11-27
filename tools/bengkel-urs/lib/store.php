<?php

declare(strict_types=1);

require_once __DIR__.'/config.php';

/** SQLite + screenshot files for the workshop. Everything lives under one data folder. */
final class Store
{
    private function __construct(private PDO $db, private string $shots, private string $docs) {}

    public static function open(string $dir): self
    {
        $shots = $dir.DIRECTORY_SEPARATOR.'shots';
        $docs = $dir.DIRECTORY_SEPARATOR.'docs';
        foreach ([$shots, $docs] as $folder) {
            if (! is_dir($folder) && ! mkdir($folder, 0777, true) && ! is_dir($folder)) {
                throw new RuntimeException("Tidak dapat mencipta folder $folder");
            }
        }
        $db = new PDO('sqlite:'.$dir.DIRECTORY_SEPARATOR.'bengkel.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS attendees (
                id INTEGER PRIMARY KEY,
                department TEXT NOT NULL,
                staff_no TEXT NOT NULL,
                name TEXT NOT NULL,
                post TEXT NOT NULL DEFAULT '',
                unit TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                UNIQUE (department, staff_no)
            );
            CREATE TABLE IF NOT EXISTS items (
                id INTEGER PRIMARY KEY,
                department TEXT NOT NULL,
                seq INTEGER NOT NULL,
                ref TEXT NOT NULL UNIQUE,
                app_type TEXT NOT NULL,
                kind TEXT NOT NULL,
                comment TEXT NOT NULL,
                attendee_id INTEGER REFERENCES attendees(id),
                page_url TEXT NOT NULL DEFAULT '',
                status TEXT NOT NULL DEFAULT 'baharu',
                settlement TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                UNIQUE (department, seq)
            );
            CREATE TABLE IF NOT EXISTS images (
                id INTEGER PRIMARY KEY,
                item_id INTEGER NOT NULL REFERENCES items(id),
                file TEXT NOT NULL UNIQUE
            );
            CREATE TABLE IF NOT EXISTS documents (
                id INTEGER PRIMARY KEY,
                item_id INTEGER NOT NULL REFERENCES items(id),
                file TEXT NOT NULL UNIQUE,
                original_name TEXT NOT NULL,
                size INTEGER NOT NULL
            );
            SQL);

        return new self($db, $shots, $docs);
    }

    public function addAttendee(array $a): int
    {
        $staffNo = trim((string) ($a['staff_no'] ?? ''));
        $name = trim((string) ($a['name'] ?? ''));
        $dept = (string) ($a['department'] ?? '');
        if ($staffNo === '' || $name === '' || ! isset(DEPARTMENTS[$dept])) {
            throw new InvalidArgumentException('No. staf, nama dan jabatan diperlukan.');
        }
        $this->db->prepare(<<<'SQL'
            INSERT INTO attendees (department, staff_no, name, post, unit) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (department, staff_no) DO UPDATE SET name = excluded.name, post = excluded.post, unit = excluded.unit
            SQL)->execute([$dept, $staffNo, $name, trim((string) ($a['post'] ?? '')), trim((string) ($a['unit'] ?? ''))]);
        $q = $this->db->prepare('SELECT id FROM attendees WHERE department = ? AND staff_no = ?');
        $q->execute([$dept, $staffNo]);

        return (int) $q->fetchColumn();
    }

    public function attendees(string $department): array
    {
        $q = $this->db->prepare('SELECT * FROM attendees WHERE department = ? ORDER BY name');
        $q->execute([$department]);

        return $q->fetchAll();
    }

    /** Exact saved profile only; never guess between conflicting department records. */
    public function staffProfile(string $staffNo, string $department): ?array
    {
        $q = $this->db->prepare('SELECT department, name, post, unit FROM attendees WHERE staff_no = ? ORDER BY id DESC');
        $q->execute([$staffNo]);
        $profiles = [];
        foreach ($q->fetchAll() as $row) {
            $profile = array_intersect_key($row, array_flip(['name', 'post', 'unit']));
            if ($row['department'] === $department) {
                return $profile;
            }
            $profiles[json_encode($profile)] = $profile;
        }

        return count($profiles) === 1 ? reset($profiles) : null;
    }

    public function attendee(int $id): ?array
    {
        $q = $this->db->prepare('SELECT * FROM attendees WHERE id = ?');
        $q->execute([$id]);

        return $q->fetch() ?: null;
    }

    /**
     * @param list<array{data:string,mime:string}> $images
     * @param list<array{path:string,name:string}> $documents files already on disk (upload temp or pending stash); copied, never moved
     */
    public function createItem(array $i, array $images, array $documents = []): array
    {
        $fields = $this->validItem($i, true);
        foreach ($images as $img) {
            $this->validImage($img);
        }
        foreach ($documents as $doc) {
            self::validDocument($doc);
        }
        $written = [];
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT COALESCE(MAX(seq), 0) + 1 FROM items WHERE department = ?');
            $q->execute([$fields['department']]);
            $seq = (int) $q->fetchColumn();
            $ref = sprintf('%s-%03d', $fields['department'], $seq);
            $this->db->prepare(<<<'SQL'
                INSERT INTO items (department, seq, ref, app_type, kind, comment, attendee_id, page_url)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                SQL)->execute([$fields['department'], $seq, $ref, $fields['app_type'], $fields['kind'],
                $fields['comment'], $fields['attendee_id'], $fields['page_url']]);
            $id = (int) $this->db->lastInsertId();
            $this->addImages($id, $ref, $images, $written);
            $this->addDocuments($id, $ref, $documents, $written);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            foreach ($written as $path) {
                @unlink($path);
            }
            throw $e;
        }

        return $this->item($id);
    }

    /** @param list<array{data:string,mime:string}> $images */
    public function updateItem(int $id, array $fields, array $images = [], array $removeImages = [],
        array $documents = [], array $removeDocuments = []): void
    {
        $current = $this->item($id) ?? throw new InvalidArgumentException('Item tidak dijumpai.');
        $fields = $this->validItem($fields + $current, false);
        foreach ($images as $img) {
            $this->validImage($img);
        }
        foreach ($documents as $doc) {
            self::validDocument($doc);
        }
        $written = [];
        $this->db->beginTransaction();
        try {
            $this->db->prepare(<<<'SQL'
                UPDATE items SET app_type = ?, kind = ?, comment = ?, attendee_id = ?, page_url = ?, status = ?,
                    settlement = ?, updated_at = datetime('now', 'localtime') WHERE id = ?
                SQL)->execute([$fields['app_type'], $fields['kind'], $fields['comment'], $fields['attendee_id'],
                $fields['page_url'], $fields['status'], $fields['settlement'], $id]);
            foreach ($removeImages as $file) {
                if (in_array($file, $current['images'], true)) {
                    $this->db->prepare('DELETE FROM images WHERE item_id = ? AND file = ?')->execute([$id, $file]);
                }
            }
            $ownDocs = array_column($current['documents'], 'file');
            foreach ($removeDocuments as $file) {
                if (in_array($file, $ownDocs, true)) {
                    $this->db->prepare('DELETE FROM documents WHERE item_id = ? AND file = ?')->execute([$id, $file]);
                }
            }
            $this->addImages($id, $current['ref'], $images, $written);
            $this->addDocuments($id, $current['ref'], $documents, $written);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            foreach ($written as $path) {
                @unlink($path);
            }
            throw $e;
        }
        // Unlinked screenshots stay on disk so a mistaken removal never loses evidence.
    }

    public function item(int $id): ?array
    {
        $q = $this->db->prepare(<<<'SQL'
            SELECT items.*, attendees.name AS attendee_name, attendees.staff_no, attendees.unit, attendees.post
            FROM items LEFT JOIN attendees ON attendees.id = items.attendee_id WHERE items.id = ?
            SQL);
        $q->execute([$id]);
        $row = $q->fetch();
        if (! $row) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['images'] = $this->imagesFor($row['id']);
        $row['documents'] = $this->documentsFor($row['id']);

        return $row;
    }

    public function items(string $department, ?string $kind, ?string $status, ?string $date = null): array
    {
        $sql = <<<'SQL'
            SELECT items.*, attendees.name AS attendee_name, attendees.staff_no, attendees.unit, attendees.post
            FROM items LEFT JOIN attendees ON attendees.id = items.attendee_id WHERE items.department = ?
            SQL;
        $args = [$department];
        if ($kind !== null && $kind !== '') {
            $sql .= ' AND items.kind = ?';
            $args[] = $kind;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND items.status = ?';
            $args[] = $status;
        }
        if ($date !== null && $date !== '') {
            $sql .= ' AND date(items.created_at) = ?';
            $args[] = $date;
        }
        $q = $this->db->prepare($sql.' ORDER BY items.seq');
        $q->execute($args);
        $rows = $q->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['images'] = $this->imagesFor($row['id']);
            $row['documents'] = $this->documentsFor($row['id']);
        }

        return $rows;
    }

    public function counts(): array
    {
        $out = array_fill_keys(array_keys(DEPARTMENTS), 0);
        foreach ($this->db->query('SELECT department, COUNT(*) AS n FROM items GROUP BY department') as $r) {
            $out[$r['department']] = (int) $r['n'];
        }

        return $out;
    }

    public function imagePath(string $file): ?string
    {
        if (! preg_match('/^[A-Z]{3}-\d{3,}-\d+\.(png|jpg)$/', $file)) {
            return null;
        }
        $path = $this->shots.DIRECTORY_SEPARATOR.$file;

        return is_file($path) ? $path : null;
    }

    public function documentPath(string $file): ?string
    {
        if (! preg_match('/^[A-Z]{3}-\d{3,}-d\d+\.[a-z0-9]{1,5}$/', $file)) {
            return null;
        }
        $path = $this->docs.DIRECTORY_SEPARATOR.$file;

        return is_file($path) ? $path : null;
    }

    public function documentName(string $file): ?string
    {
        $q = $this->db->prepare('SELECT original_name FROM documents WHERE file = ?');
        $q->execute([$file]);

        return $q->fetchColumn() ?: null;
    }

    /** @throws InvalidArgumentException */
    public static function validDocument(array $doc): void
    {
        $name = (string) ($doc['name'] ?? '');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($ext, DOCUMENT_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Jenis fail tidak diterima: $name");
        }
        $size = is_file((string) ($doc['path'] ?? '')) ? filesize($doc['path']) : 0;
        if ($size === 0 || $size > MAX_DOCUMENT_BYTES) {
            throw new InvalidArgumentException("Fail kosong atau melebihi 50 MB: $name");
        }
    }

    private function documentsFor(int $itemId): array
    {
        $q = $this->db->prepare('SELECT file, original_name, size FROM documents WHERE item_id = ? ORDER BY id');
        $q->execute([$itemId]);

        return $q->fetchAll();
    }

    private function addDocuments(int $id, string $ref, array $documents, array &$written): void
    {
        foreach ($documents as $doc) {
            $ext = strtolower(pathinfo($doc['name'], PATHINFO_EXTENSION));
            $n = 1;
            do {
                $file = sprintf('%s-d%d.%s', $ref, $n++, $ext);
                $path = $this->docs.DIRECTORY_SEPARATOR.$file;
            } while (file_exists($path));
            if (! copy($doc['path'], $path)) {
                throw new RuntimeException('Gagal menyimpan dokumen.');
            }
            $written[] = $path;
            $name = mb_substr(str_replace(['/', '\\', "\0"], '_', $doc['name']), 0, 200);
            $this->db->prepare('INSERT INTO documents (item_id, file, original_name, size) VALUES (?, ?, ?, ?)')
                ->execute([$id, $file, $name, filesize($path)]);
        }
    }

    private function imagesFor(int $itemId): array
    {
        $q = $this->db->prepare('SELECT file FROM images WHERE item_id = ? ORDER BY id');
        $q->execute([$itemId]);

        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    private function addImages(int $id, string $ref, array $images, array &$written): void
    {
        foreach ($images as $img) {
            $n = 1;
            do {
                $file = sprintf('%s-%d.%s', $ref, $n++, $img['mime'] === 'image/png' ? 'png' : 'jpg');
                $path = $this->shots.DIRECTORY_SEPARATOR.$file;
            } while (file_exists($path));
            if (file_put_contents($path, $img['data']) === false) {
                throw new RuntimeException('Gagal menyimpan gambar.');
            }
            $written[] = $path;
            $this->db->prepare('INSERT INTO images (item_id, file) VALUES (?, ?)')->execute([$id, $file]);
        }
    }

    private function validImage(array $img): void
    {
        $data = (string) ($img['data'] ?? '');
        if ($data === '' || strlen($data) > MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('Gambar kosong atau melebihi 10 MB.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
        if (! in_array($mime, ['image/png', 'image/jpeg'], true) || $mime !== ($img['mime'] ?? '')) {
            throw new InvalidArgumentException('Hanya gambar PNG atau JPEG diterima.');
        }
    }

    private function validItem(array $i, bool $new): array
    {
        $dept = (string) ($i['department'] ?? '');
        $kind = (string) ($i['kind'] ?? '');
        $status = (string) ($i['status'] ?? 'baharu');
        $comment = trim((string) ($i['comment'] ?? ''));
        $type = trim((string) ($i['app_type'] ?? ''));
        if (! isset(DEPARTMENTS[$dept])) {
            throw new InvalidArgumentException('Jabatan tidak sah.');
        }
        if (! isset(KINDS[$kind])) {
            throw new InvalidArgumentException('Pilih kategori ulasan.');
        }
        if (! isset(STATUSES[$status])) {
            throw new InvalidArgumentException('Status tidak sah.');
        }
        if ($comment === '') {
            throw new InvalidArgumentException('Ulasan tidak boleh kosong.');
        }
        if ($type === '') {
            throw new InvalidArgumentException('Pilih jenis permohonan.');
        }
        $attendee = $i['attendee_id'] ?? null;
        $attendee = ($attendee === null || $attendee === '') ? null : (int) $attendee;

        return [
            'department' => $dept,
            'app_type' => $type,
            'kind' => $kind,
            'comment' => $comment,
            'attendee_id' => $attendee,
            'page_url' => trim((string) ($i['page_url'] ?? '')),
            'status' => $status,
            'settlement' => trim((string) ($i['settlement'] ?? '')),
        ];
    }
}
