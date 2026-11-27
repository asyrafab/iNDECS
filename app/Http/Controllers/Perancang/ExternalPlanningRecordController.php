<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ExternalPlanningRecord;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Workshop PRC-006: register of Rundingan Seksyen 20A and Pengecualian PKM records. */
class ExternalPlanningRecordController extends Controller
{
    public function index(Request $request): View
    {
        $kind = array_key_exists($request->string('kind')->toString(), ExternalPlanningRecord::KINDS) ? $request->string('kind')->toString() : '';
        $search = trim($request->string('search')->toString());

        $records = ExternalPlanningRecord::query()
            ->when($kind !== '', fn ($query) => $query->where('kind', $kind))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn ($inner) => $inner->where('reference', 'ilike', $like)->orWhere('title', 'ilike', $like)
                    ->orWhere('issuing_body', 'ilike', $like)->orWhere('location', 'ilike', $like));
            })
            ->orderByDesc('decision_date')->orderByDesc('created_at')
            ->paginate(25)->withQueryString();

        return view('perancang.external.index', [
            'records' => $records, 'kind' => $kind, 'search' => $search,
            'canRegister' => $request->user()->canPerformPkm('perancang.pkm.register'),
        ]);
    }

    public function create(): View
    {
        return view('perancang.external.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(ExternalPlanningRecord::KINDS))],
            'reference' => ['required', 'string', 'max:160',
                Rule::unique(ExternalPlanningRecord::class, 'reference')->where('kind', $request->input('kind'))],
            'title' => ['required', 'string', 'max:500'],
            'issuing_body' => ['nullable', 'string', 'max:255'],
            'decision_date' => ['nullable', 'date'],
            'location' => ['nullable', 'string', 'max:2000'],
            'mukim' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'letter' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:20480'],
        ], [], [
            'kind' => 'jenis rekod', 'reference' => 'no. rujukan', 'title' => 'tajuk', 'issuing_body' => 'pihak berkuasa / agensi',
            'decision_date' => 'tarikh keputusan', 'location' => 'lokasi', 'letter' => 'surat',
        ]);

        $letter = $request->file('letter');
        $path = null;
        if ($letter !== null) {
            $path = sprintf('perancang/rekod-luar/%s.%s', Str::ulid(), strtolower($letter->getClientOriginalExtension()));
            abort_unless(Storage::disk('local')->put($path, $letter->getContent()), 500, 'Surat tidak dapat disimpan.');
        }

        try {
            $record = DB::transaction(function () use ($data, $letter, $path, $request): ExternalPlanningRecord {
                $record = ExternalPlanningRecord::query()->create([
                    ...collect($data)->except('letter')->all(),
                    'letter_path' => $path,
                    'letter_original_name' => $letter?->getClientOriginalName(),
                    'letter_checksum_sha256' => $letter ? hash_file('sha256', $letter->getRealPath()) : null,
                    'created_by' => $request->user()->id,
                ]);
                AuditLog::query()->create([
                    'auditable_type' => ExternalPlanningRecord::class,
                    'auditable_id' => $record->id,
                    'event' => 'created',
                    'actor_id' => $request->user()->id,
                    'after_values' => ['kind' => $record->kind, 'reference' => $record->reference],
                    'ip_address' => $request->ip(),
                ]);

                return $record;
            });
        } catch (\Throwable $error) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return redirect()->route('perancang.external.show', $record)->with('success', "Rekod {$record->reference} disimpan.");
    }

    public function show(ExternalPlanningRecord $record): View
    {
        return view('perancang.external.show', ['record' => $record->load('creator')]);
    }

    public function letter(ExternalPlanningRecord $record): StreamedResponse
    {
        abort_unless($record->letter_path !== null && Storage::disk('local')->exists($record->letter_path), 404);

        return Storage::disk('local')->download($record->letter_path, $record->letter_original_name ?? basename($record->letter_path));
    }
}
