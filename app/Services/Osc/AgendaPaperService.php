<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Contracts\DocumentScanner;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaItemPaper;
use App\Models\Osc\AgendaVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class AgendaPaperService
{
    private const MAX_BYTES = 50 * 1024 * 1024;

    public function __construct(private readonly DocumentScanner $scanner) {}

    public function upload(AgendaItem $item, UploadedFile $file, User $actor): AgendaItemPaper
    {
        abort_unless(
            OscAccess::canManage($actor) || $item->presenter_id === $actor->id || $item->proposed_by === $actor->id,
            403,
        );
        $realPath = $file->getRealPath();
        if (! $file->isValid() || $realPath === false || $file->getSize() === 0 || $file->getSize() > self::MAX_BYTES
            || (new \finfo(FILEINFO_MIME_TYPE))->file($realPath) !== 'application/pdf'
            || strlen($file->getClientOriginalName()) > 255) {
            throw ValidationException::withMessages(['paper' => 'Kertas kerja mestilah fail PDF tidak melebihi 50 MB.']);
        }

        $path = null;
        $scanError = null;
        try {
            return DB::transaction(function () use ($item, $file, $actor, $realPath, &$path, &$scanError): AgendaItemPaper {
                $record = AgendaItem::query()->lockForUpdate()->findOrFail($item->id);
                $version = ((int) $record->papers()->reorder()->max('version')) + 1;
                $path = 'osc/papers/'.$record->meeting_id.'/'.$record->id.'/v'.$version.'.pdf';
                if (! Storage::disk('local')->put($path, (string) file_get_contents($realPath))) {
                    throw ValidationException::withMessages(['paper' => 'Dokumen tidak dapat disimpan.']);
                }
                try {
                    $this->scanner->assertClean(Storage::disk('local')->path($path));
                } catch (Throwable $rejection) {
                    $scanError = $rejection;
                    throw ValidationException::withMessages(['paper' => 'Dokumen gagal imbasan keselamatan dan tidak diterima.']);
                }
                $sha256 = hash_file('sha256', $realPath);
                $paper = $record->papers()->create([
                    'version' => $version, 'original_name' => $file->getClientOriginalName(), 'path' => $path,
                    'mime_type' => 'application/pdf', 'size_bytes' => $file->getSize(), 'sha256' => $sha256,
                    'uploaded_by' => $actor->id,
                ]);
                $this->audit($record, 'osc_paper_uploaded', $actor, null,
                    ['paper_id' => $paper->id, 'version' => $version, 'sha256' => $sha256]);

                return $paper;
            });
        } catch (Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            if ($scanError !== null) {
                // Logged after the rollback so the record survives; the upload is still refused.
                Log::warning('eOSC+ agenda paper rejected by security scan.', [
                    'item_id' => $item->id, 'actor_id' => $actor->id, 'error' => $scanError->getMessage(),
                ]);
            }
            throw $error;
        }
    }

    public function download(AgendaItemPaper $paper, User $actor): StreamedResponse
    {
        $item = $paper->item()->with('meeting')->firstOrFail();
        abort_unless(OscAccess::canViewItem($actor, $item), 403);

        $disk = Storage::disk('local');
        $context = ['paper_id' => $paper->id, 'item_id' => $item->id, 'actor_id' => $actor->id];
        $stream = AgendaEvidenceFile::open($paper->path, $paper->sha256, 'paper', $context);
        fclose($stream);

        $this->audit($item, 'osc_paper_viewed', $actor, null, ['paper_id' => $paper->id, 'version' => $paper->version]);

        return $disk->download($paper->path, $paper->original_name, ['Content-Type' => 'application/pdf']);
    }

    /** @param array{id: string, version: int, sha256: string} $pin */
    public function published(AgendaVersion $agenda, AgendaItem $item, array $pin, User $actor): StreamedResponse
    {
        $paper = $this->publishedRecord($item, $pin);

        $reference = ['paper_id' => $paper->id, 'version' => $paper->version, 'agenda_version_id' => $agenda->id];
        $stream = AgendaEvidenceFile::open($paper->path, $pin['sha256'], 'paper', $reference + ['item_id' => $item->id, 'actor_id' => $actor->id]);
        $this->audit($item, 'osc_paper_viewed', $actor, null, $reference);

        return AgendaEvidenceFile::inline($stream, 'application/pdf', 'kertas.pdf');
    }

    /** @param array{id: string, version: int, sha256: string} $pin */
    public function publishedRecord(AgendaItem $item, array $pin): AgendaItemPaper
    {
        $paper = $item->papers()->whereKey($pin['id'])->where('version', $pin['version'])->where('sha256', $pin['sha256'])->first();
        abort_if($paper === null, 409, 'Fail kertas kerja agenda tidak tersedia.');

        return $paper;
    }

    public function auditPublishedPage(AgendaVersion $agenda, AgendaItem $item, AgendaItemPaper $paper, int $page, User $actor): void
    {
        $this->audit($item, 'osc_paper_viewed', $actor, null, [
            'paper_id' => $paper->id, 'version' => $paper->version, 'agenda_version_id' => $agenda->id, 'page' => $page,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(AgendaItem $item, string $event, User $actor, ?array $before, array $after): void
    {
        AuditLog::query()->create([
            'auditable_type' => AgendaItem::class, 'auditable_id' => $item->id, 'event' => $event,
            'actor_id' => $actor->id, 'before_values' => $before, 'after_values' => $after,
            'ip_address' => request()?->ip(),
        ]);
    }
}
