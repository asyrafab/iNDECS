<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\BangunanApplication;
use App\Models\PkmApplication;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Workshop PRC-003 Part 1: a KM is valid one year from issue, extendable a year at a time up to 4
 * times (5 years at most), and becomes permanent when its Bangunan plan records Borang B and the
 * start of work while the KM is still valid.
 */
final class KmValidityService
{
    public const MAX_EXTENSIONS = 4;

    public const EXPIRING_DAYS = 90;

    public const STATES = ['sah' => 'Sah', 'akan_tamat' => 'Akan tamat', 'tamat' => 'Tamat tempoh', 'kekal' => 'Kekal', 'tiada' => 'Tiada rekod tempoh'];

    private const ZONE = 'Asia/Kuala_Lumpur';

    public function state(?PkmApplication $pkm): string
    {
        if ($pkm === null || ($pkm->km_permanent_at === null && ($pkm->km_issued_on === null || $pkm->approval_valid_until === null))) {
            return 'tiada';
        }
        if ($pkm->km_permanent_at !== null) {
            return 'kekal';
        }
        $until = $pkm->approval_valid_until->toDateString();

        return match (true) {
            $until < $this->today() => 'tamat',
            $until <= $this->today(self::EXPIRING_DAYS) => 'akan_tamat',
            default => 'sah',
        };
    }

    public function stateLabel(string $state): string
    {
        return self::STATES[$state] ?? $state;
    }

    /** @return Collection<int, object> extensions in order */
    public function extensions(Application $application): Collection
    {
        return DB::table('perancang.km_extensions as e')->leftJoin('users as u', 'u.id', '=', 'e.recorded_by')
            ->where('e.application_id', $application->id)->orderBy('e.sequence')->get(['e.*', 'u.name as recorded_by_name']);
    }

    /** Bangunan plans linked to this PKM. */
    public function linkedPlans(Application $application): Collection
    {
        return Application::query()->whereIn('id', BangunanApplication::query()->where('pkm_application_id', $application->id)->select('application_id'))
            ->with('bangunan')->orderBy('application_reference')->get();
    }

    public function issue(User $actor, Application $application, array $input): void
    {
        $data = Validator::make($input, ['km_issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()]],
            [], ['km_issued_on' => 'tarikh KM dikeluarkan'])->validateWithBag('km');

        DB::transaction(function () use ($actor, $application, $data): void {
            $pkm = $this->lockPkm($application);
            if (DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->whereIn('state', FollowupService::OPEN_STATES)->exists()) {
                $this->fail('km_issued_on', 'Borang C1 tidak boleh direkodkan selagi tindakan susulan Borang J belum diputuskan oleh Jawatankuasa OSC.');
            }
            if ($pkm->km_permanent_at !== null || DB::table('perancang.km_extensions')->where('application_id', $application->id)->exists()) {
                $this->fail('km_issued_on', 'Tarikh KM dikeluarkan tidak boleh diubah selepas perlanjutan direkodkan atau KM menjadi kekal.');
            }
            $before = ['km_issued_on' => $pkm->km_issued_on?->toDateString(), 'approval_valid_until' => $pkm->approval_valid_until?->toDateString()];
            $issued = CarbonImmutable::parse($data['km_issued_on'], self::ZONE);
            $pkm->forceFill(['km_issued_on' => $issued->toDateString(), 'approval_valid_until' => $this->yearAfter($issued->subDay())])->save();
            $this->audit($application->id, 'km_issued_recorded', $actor, $before,
                ['km_issued_on' => $issued->toDateString(), 'approval_valid_until' => $this->yearAfter($issued->subDay())]);
            $this->settleLinkedPlans($actor, $application);
        });
    }

    public function extend(User $actor, Application $application, array $input, string $source = 'pegawai'): void
    {
        $data = Validator::make($input, [
            'approved_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'letter_reference' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], ['approved_on' => 'tarikh perlanjutan diluluskan', 'letter_reference' => 'rujukan surat'])->validateWithBag('km');

        DB::transaction(function () use ($actor, $application, $data, $source): void {
            $pkm = $this->lockPkm($application);
            if ($pkm->approval_valid_until === null || $pkm->km_issued_on === null) {
                $this->fail('approved_on', 'Rekodkan tarikh KM dikeluarkan dahulu.');
            }
            if ($pkm->km_permanent_at !== null) {
                $this->fail('approved_on', 'KM ini sudah kekal; perlanjutan tidak diperlukan.');
            }
            $count = DB::table('perancang.km_extensions')->where('application_id', $application->id)->count();
            if ($count >= self::MAX_EXTENSIONS) {
                $this->fail('approved_on', 'Had '.self::MAX_EXTENSIONS.' perlanjutan (5 tahun keseluruhan) telah dicapai.');
            }
            if ($data['approved_on'] < $pkm->km_issued_on->toDateString()) {
                $this->fail('approved_on', 'Tarikh perlanjutan tidak boleh sebelum tarikh KM dikeluarkan.');
            }
            $lastApproved = DB::table('perancang.km_extensions')->where('application_id', $application->id)->max('approved_on');
            if ($lastApproved !== null && $data['approved_on'] < substr((string) $lastApproved, 0, 10)) {
                $this->fail('approved_on', 'Tarikh perlanjutan tidak boleh sebelum perlanjutan sebelumnya.');
            }
            $previous = $pkm->approval_valid_until->toDateString();
            $next = $this->yearAfter(CarbonImmutable::parse($previous, self::ZONE));
            DB::table('perancang.km_extensions')->insert(['application_id' => $application->id, 'sequence' => $count + 1,
                'approved_on' => $data['approved_on'], 'previous_valid_until' => $previous, 'new_valid_until' => $next,
                'letter_reference' => trim($data['letter_reference']), 'source' => $source, 'notes' => $data['notes'] ?? null,
                'recorded_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            $pkm->forceFill(['approval_valid_until' => $next])->save();
            $this->audit($application->id, 'km_extension_recorded', $actor, ['approval_valid_until' => $previous],
                ['sequence' => $count + 1, 'approved_on' => $data['approved_on'], 'approval_valid_until' => $next, 'letter_reference' => trim($data['letter_reference']), 'source' => $source]);
            $this->settleLinkedPlans($actor, $application);
        });
    }

    public function removeLatest(User $actor, Application $application, int $extensionId, array $input): void
    {
        $data = Validator::make($input, ['reason' => ['required', 'string', 'max:500']], [], ['reason' => 'sebab'])->validateWithBag('km');

        DB::transaction(function () use ($actor, $application, $extensionId, $data): void {
            $pkm = $this->lockPkm($application);
            $latest = DB::table('perancang.km_extensions')->where('application_id', $application->id)->orderByDesc('sequence')->first();
            if ($latest === null || (int) $latest->id !== $extensionId) {
                $this->fail('extension', 'Hanya perlanjutan terakhir boleh dibuang.');
            }
            if ($pkm->km_permanent_at !== null) {
                $this->fail('extension', 'KM ini sudah kekal; rekod perlanjutan dikekalkan.');
            }
            if ($latest->source === 'portal') {
                $this->fail('extension', 'Perlanjutan ini diluluskan daripada permohonan portal pemohon dan tidak boleh dibuang.');
            }
            DB::table('perancang.km_extensions')->where('id', $latest->id)->delete();
            $pkm->forceFill(['approval_valid_until' => substr((string) $latest->previous_valid_until, 0, 10)])->save();
            $this->audit($application->id, 'km_extension_removed', $actor, (array) $latest,
                ['reason' => trim($data['reason']), 'approval_valid_until' => substr((string) $latest->previous_valid_until, 0, 10)]);
        });
    }

    /** The one PKM a reference (file number or iNDECS reference) names, ignoring case and spaces. */
    public function resolvePkm(?string $reference): ?Application
    {
        $reference = mb_strtoupper(trim((string) $reference));
        if ($reference === '') {
            return null;
        }
        $matches = Application::query()->where('application_type_id', 'PKM')->withoutTechnicalDuplicates()
            ->where(fn (Builder $query) => $query->whereRaw('upper(base_file_reference) = ?', [$reference])->orWhereRaw('upper(application_reference) = ?', [$reference]))
            ->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function linkPlan(User $actor, Application $plan, array $input): void
    {
        $data = Validator::make($input, ['pkm_reference' => ['required', 'string', 'max:160']], [], ['pkm_reference' => 'no. rujukan PKM'])->validateWithBag('km');
        $pkm = $this->resolvePkm($data['pkm_reference'])
            ?? $this->fail('pkm_reference', 'Tiada satu PKM yang tepat dengan rujukan ini. Gunakan no. fail induk atau rujukan iNDECS PKM.');
        if (! $this->sameDistrict($plan, $pkm)) {
            $this->fail('pkm_reference', 'PKM ini berada di daerah lain daripada tapak pelan. Semak no. rujukan PKM.');
        }

        DB::transaction(function () use ($actor, $plan, $pkm): void {
            $record = BangunanApplication::query()->where('application_id', $plan->id)->lockForUpdate()->firstOrFail();
            if ($record->pkm_application_id !== null && $record->pkm_application_id !== $pkm->id && $this->madePermanent($record)) {
                $this->fail('pkm_reference', 'Pelan ini telah menjadikan KM berkaitan kekal; pautan PKM tidak boleh ditukar.');
            }
            $before = ['pkm_application_id' => $record->pkm_application_id];
            $record->forceFill(['pkm_application_id' => $pkm->id])->save();
            $this->audit($plan->id, 'bangunan_pkm_linked', $actor, $before, ['pkm_application_id' => $pkm->id, 'pkm_reference' => $pkm->base_file_reference ?: $pkm->application_reference]);
            $this->audit($pkm->id, 'km_plan_linked', $actor, [], ['plan_application_id' => $plan->id, 'plan_reference' => $plan->application_reference]);
            $this->settlePermanence($actor, $record->fresh());
        });
    }

    public function recordBorangB(User $actor, Application $plan, array $input): void
    {
        $data = Validator::make($input, [
            'borang_b_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'work_started_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today(), 'after_or_equal:borang_b_date'],
        ], [], ['borang_b_date' => 'tarikh Borang B', 'work_started_on' => 'tarikh kerja bermula'])->validateWithBag('km');

        $status = $plan->current_status instanceof \BackedEnum ? $plan->current_status->value : (string) $plan->current_status;
        if (in_array($status, ['rejected', 'withdrawn'], true)) {
            $this->fail('borang_b_date', 'Borang B tidak boleh direkodkan bagi pelan yang ditolak atau ditarik balik.');
        }

        DB::transaction(function () use ($actor, $plan, $data): void {
            $record = BangunanApplication::query()->where('application_id', $plan->id)->lockForUpdate()->firstOrFail();
            if ($this->madePermanent($record)) {
                $this->fail('borang_b_date', 'Borang B ini telah menjadikan KM berkaitan kekal dan tidak boleh diubah.');
            }
            $before = $record->only(['borang_b_date', 'work_started_on']);
            $record->forceFill(['borang_b_date' => $data['borang_b_date'], 'work_started_on' => $data['work_started_on'],
                'borang_b_recorded_by' => $actor->id, 'borang_b_recorded_at' => now()])->save();
            $this->audit($plan->id, 'borang_b_recorded', $actor, array_map(fn ($value) => $value?->toDateString(), $before), $data);
            $this->settlePermanence($actor, $record->fresh());
        });
    }

    /** True when the plan's Borang B came after its KM had already expired (so it stays not permanent). */
    public function borangBAfterExpiry(?BangunanApplication $record, ?PkmApplication $pkm): bool
    {
        return $record?->borang_b_date !== null && $pkm !== null && $pkm->km_permanent_at === null
            && $pkm->approval_valid_until !== null && $record->borang_b_date->toDateString() > $pkm->approval_valid_until->toDateString();
    }

    /** @param ?string $state one of STATES keys, or null for every tracked KM */
    public function list(User $user, ?string $state, int $perPage = 50, string $pageName = 'page'): LengthAwarePaginator
    {
        $query = $this->tracked($user)->with('pkm');
        $today = $this->today();
        $soon = $this->today(self::EXPIRING_DAYS);
        $rule = match ($state) {
            'kekal' => fn (Builder $pkm) => $pkm->whereNotNull('km_permanent_at'),
            'tamat' => fn (Builder $pkm) => $pkm->whereNull('km_permanent_at')->whereDate('approval_valid_until', '<', $today),
            'akan_tamat' => fn (Builder $pkm) => $pkm->whereNull('km_permanent_at')->whereDate('approval_valid_until', '>=', $today)->whereDate('approval_valid_until', '<=', $soon),
            'sah' => fn (Builder $pkm) => $pkm->whereNull('km_permanent_at')->whereDate('approval_valid_until', '>', $soon),
            default => null,
        };
        if ($rule !== null) {
            $query->whereHas('pkm', $rule);
        }

        return $query->orderBy(PkmApplication::query()->select('approval_valid_until')->whereColumn('perancang.app_pkm_applications.application_id', 'core.applications.id'))
            ->orderBy('id')->paginate($perPage, ['*'], $pageName)->withQueryString();
    }

    private function tracked(User $user): Builder
    {
        return Application::query()->where('application_type_id', 'PKM')->visibleTo($user)->withoutTechnicalDuplicates()
            ->whereHas('pkm', fn (Builder $pkm) => $pkm->where(fn (Builder $q) => $q->whereNotNull('km_issued_on')->orWhereNotNull('km_permanent_at')));
    }

    /** Makes the linked KM permanent when Borang B and work started are recorded within its validity. */
    private function settlePermanence(User $actor, BangunanApplication $record): void
    {
        if ($record->pkm_application_id === null || $record->borang_b_date === null || $record->work_started_on === null) {
            return;
        }
        $pkm = PkmApplication::query()->whereKey($record->pkm_application_id)->lockForUpdate()->first();
        if ($pkm === null || $pkm->km_permanent_at !== null || $pkm->km_issued_on === null || $pkm->approval_valid_until === null) {
            return;
        }
        $borangB = $record->borang_b_date->toDateString();
        if ($borangB < $pkm->km_issued_on->toDateString() || $borangB > $pkm->approval_valid_until->toDateString()) {
            return;
        }
        $pkm->forceFill(['km_permanent_at' => now(), 'km_permanent_by_application_id' => $record->application_id])->save();
        $this->audit($pkm->application_id, 'km_made_permanent', $actor, ['approval_valid_until' => $pkm->approval_valid_until?->toDateString()],
            ['by_application_id' => $record->application_id, 'borang_b_date' => $record->borang_b_date->toDateString(), 'work_started_on' => $record->work_started_on->toDateString()]);
    }

    /** Re-checks permanence for every plan linked to this PKM (after its validity changed). */
    private function settleLinkedPlans(User $actor, Application $application): void
    {
        foreach (BangunanApplication::query()->where('pkm_application_id', $application->id)->whereNotNull('borang_b_date')->orderBy('borang_b_date')->get() as $record) {
            $this->settlePermanence($actor, $record);
        }
    }

    private function madePermanent(BangunanApplication $record): bool
    {
        return $record->pkm_application_id !== null && PkmApplication::query()->whereKey($record->pkm_application_id)
            ->where('km_permanent_by_application_id', $record->application_id)->exists();
    }

    /** True unless both records have districts and none of them match. */
    private function sameDistrict(Application $plan, Application $pkm): bool
    {
        $districts = fn (Application $application) => $application->sites()->pluck('district')->merge($application->lots()->pluck('district'))->filter()->unique();
        $planDistricts = $districts($plan);
        $pkmDistricts = $districts($pkm);

        return $planDistricts->isEmpty() || $pkmDistricts->isEmpty() || $planDistricts->intersect($pkmDistricts)->isNotEmpty();
    }

    private function lockPkm(Application $application): PkmApplication
    {
        return PkmApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
    }

    /** The day before the next anniversary of the day after $until (one more year of validity). */
    private function yearAfter(CarbonImmutable $until): string
    {
        return $until->addDay()->addYear()->subDay()->toDateString();
    }

    private function today(int $plusDays = 0): string
    {
        return CarbonImmutable::now(self::ZONE)->addDays($plusDays)->toDateString();
    }

    private function audit(string $id, string $event, User $actor, array $before, array $after): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $id, 'event' => $event, 'actor_id' => $actor->id,
            'before_values' => $before, 'after_values' => $after, 'ip_address' => request()?->ip()]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message])->errorBag('km');
    }
}
