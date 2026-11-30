<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\BangunanApplication;
use App\Models\Department;
use App\Models\DepartmentReferral;
use App\Models\User;
use App\Notifications\Referrals\ReferralReplied;
use App\Notifications\Referrals\ReferralSent;
use App\Services\CorePermissionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Workshop LSK-001 (Wave 3): any department refers an application to another for its view.
 * The receiving department sees only a summary, within the same district rule as its own records.
 */
final class DepartmentReferralService
{
    public const DEPARTMENTS = ['JPBD', 'JBANG', 'JKEJ', 'JLAND'];

    /** @var array<int, bool> per-request answers; the service is bound scoped (one per request) */
    private array $responders = [];

    public function __construct(private readonly CorePermissionService $permissions, private readonly ReferralDetector $detector) {}

    /** @return array<string, string> department id => name, in a stable order */
    public function departments(): array
    {
        $names = Department::query()->whereIn('id', self::DEPARTMENTS)->pluck('name', 'id');

        return collect(self::DEPARTMENTS)->mapWithKeys(fn (string $id) => [$id => $names[$id] ?? $id])->all();
    }

    /** Owning-department officers who can open the record, or OSC (and system admin) for any application. */
    public function canSend(User $user, Application $application): bool
    {
        if ($this->permissions->userCan($user, 'core.referrals.send') && ($user->role === 'system_admin' || $user->canPerformOsc('osc.applications.view'))) {
            return true;
        }

        return $user->department_id === $application->responsible_department_id
            && $this->permissions->userCan($user, 'core.referrals.send', $user->department_id)
            && $this->canOpen($user, $application);
    }

    public function canRespond(User $user): bool
    {
        return $this->responders[$user->id] ??= $user->role === 'system_admin'
            ? $this->permissions->userCan($user, 'core.referrals.respond')
            : in_array($user->department_id, self::DEPARTMENTS, true) && $this->permissions->userCan($user, 'core.referrals.respond', $user->department_id);
    }

    /** Referrals addressed to the user's department for records within their district rule. */
    public function inbox(User $user, ?string $department = null): Builder
    {
        $query = DepartmentReferral::query()->whereHas('application', fn (Builder $application) => $application->visibleToReferralOfficer($user));
        if (! $this->canRespond($user)) {
            return $query->whereRaw('false');
        }
        if ($user->role === 'system_admin') {
            return $department !== null && in_array($department, self::DEPARTMENTS, true) ? $query->where('to_department_id', $department) : $query;
        }

        return $query->where('to_department_id', $user->department_id);
    }

    public function openCount(User $user): int
    {
        return $this->canRespond($user) ? $this->inbox($user)->whereIn('status', DepartmentReferral::OPEN)->count() : 0;
    }

    /** @return Collection<int, DepartmentReferral> */
    public function forApplication(Application $application): Collection
    {
        return DepartmentReferral::query()->where('application_id', $application->id)
            ->with(['toDepartment', 'fromDepartment', 'requester', 'taker', 'replier'])->latest('created_at')->get();
    }

    public function send(User $actor, Application $application, array $input, ?string $ipAddress = null): DepartmentReferral
    {
        $owner = (string) $application->responsible_department_id;
        $data = Validator::make($input, [
            'to_department_id' => ['required', 'string', Rule::in(array_values(array_diff(self::DEPARTMENTS, [$owner])))],
            'reason' => ['required', 'string', 'max:2000'],
            'reply_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Kuala_Lumpur')->toDateString()],
            'from_detection' => ['nullable', 'boolean'],
        ], [], ['to_department_id' => 'jabatan', 'reason' => 'perkara yang dirujuk', 'reply_by' => 'tarikh jawapan diperlukan'])->validateWithBag('referral');
        $to = $data['to_department_id'];
        $detection = $this->detector->detect($application, $to);

        try {
            return DB::transaction(function () use ($actor, $application, $data, $owner, $to, $detection, $ipAddress): DepartmentReferral {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['referral:'.$application->id.':'.$to]);
                if (DepartmentReferral::query()->where('application_id', $application->id)->where('to_department_id', $to)->whereIn('status', DepartmentReferral::OPEN)->exists()) {
                    throw ValidationException::withMessages(['to_department_id' => 'Rujukan kepada jabatan ini masih belum dijawab.'])->errorBag('referral');
                }
                $fromDetection = (bool) ($data['from_detection'] ?? false) && $detection !== null;
                $referral = DepartmentReferral::query()->create([
                    'application_id' => $application->id, 'from_department_id' => $owner, 'to_department_id' => $to,
                    'reason' => trim($data['reason']), 'reply_by' => $data['reply_by'] ?? null,
                    'trigger' => $fromDetection ? 'detection' : 'manual',
                    'matched_terms' => $fromDetection ? $detection['terms'] : null,
                    // Kept for every referral sent while words matched, so its reply covers that text.
                    'detection_fingerprint' => $detection['fingerprint'] ?? null,
                    'status' => 'menunggu', 'requested_by' => $actor->id,
                ]);
                $this->audit($referral, 'referral_sent', $actor, [], $referral->only(['to_department_id', 'reason', 'reply_by', 'trigger', 'matched_terms']), $ipAddress);
                DB::afterCommit(fn () => $this->notify($this->recipients($referral), new ReferralSent($referral)));

                return $referral;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['to_department_id' => 'Rujukan kepada jabatan ini masih belum dijawab.'])->errorBag('referral');
        }
    }

    public function take(User $actor, DepartmentReferral $referral, ?string $ipAddress = null): DepartmentReferral
    {
        return $this->change($referral, function (DepartmentReferral $locked) use ($actor, $ipAddress): void {
            if ($locked->taken_by !== null && $locked->taken_by !== $actor->id) {
                throw ValidationException::withMessages(['referral' => 'Rujukan ini sedang diteliti oleh '.($locked->taker?->name ?? 'pegawai lain').'.'])->errorBag('referral');
            }
            $before = $locked->only(['status', 'taken_by']);
            $locked->forceFill(['status' => 'diambil', 'taken_by' => $actor->id, 'taken_at' => now(), 'row_version' => $locked->row_version + 1])->save();
            $this->audit($locked, 'referral_taken', $actor, $before, $locked->only(['status', 'taken_by']), $ipAddress);
        });
    }

    public function reply(User $actor, DepartmentReferral $referral, array $input, ?string $ipAddress = null): DepartmentReferral
    {
        $data = Validator::make($input, [
            'position' => ['required', Rule::in(array_keys(DepartmentReferral::POSITIONS))],
            'comments' => ['nullable', 'string', 'max:5000', Rule::requiredIf(($input['position'] ?? null) !== 'tidak_berkaitan')],
        ], [], ['position' => 'pendirian', 'comments' => 'ulasan'])->validate();

        return $this->change($referral, function (DepartmentReferral $locked) use ($actor, $data, $ipAddress): void {
            $before = $locked->only(['status', 'taken_by']);
            $locked->forceFill(['status' => 'dijawab', 'position' => $data['position'], 'comments' => filled($data['comments'] ?? null) ? trim($data['comments']) : null,
                'replied_by' => $actor->id, 'replied_at' => now(), 'taken_by' => $locked->taken_by ?? $actor->id, 'taken_at' => $locked->taken_at ?? now(),
                'row_version' => $locked->row_version + 1])->save();
            $this->audit($locked, 'referral_replied', $actor, $before, $locked->only(['status', 'position', 'comments']), $ipAddress);
            DB::afterCommit(fn () => $this->notify(collect([$locked->requester])->filter(), new ReferralReplied($locked)));
        });
    }

    public function withdraw(User $actor, DepartmentReferral $referral, ?string $ipAddress = null): DepartmentReferral
    {
        return $this->change($referral, function (DepartmentReferral $locked) use ($actor, $ipAddress): void {
            $locked->forceFill(['status' => 'ditarik_balik', 'withdrawn_by' => $actor->id, 'withdrawn_at' => now(), 'row_version' => $locked->row_version + 1])->save();
            $this->audit($locked, 'referral_withdrawn', $actor, [], $locked->only(['status']), $ipAddress);
        });
    }

    /** Receiving officers who may see the referral: same department, respond permission, district rule. */
    public function recipients(DepartmentReferral $referral): \Illuminate\Support\Collection
    {
        return User::query()->where('department_id', $referral->to_department_id)->where('account_type', 'staff')->where('is_active', true)->get()
            ->filter(fn (User $user) => $this->permissions->userCan($user, 'core.referrals.respond', $referral->to_department_id)
                && Application::query()->whereKey($referral->application_id)->visibleToReferralOfficer($user)->exists())
            ->values();
    }

    /** The owner's normal module access plus its district rule (the record pages' own check). */
    private function canOpen(User $user, Application $application): bool
    {
        $type = (string) $application->application_type_id;
        $module = match (true) {
            $type === 'PKM' => $user->canAccessPkm(),
            $type === 'PL' => $user->canAccessLandskap(),
            $type === 'LJUP' => $user->canPerformLjup('access'),
            in_array($type, ['PKT', 'PKP'], true) => $user->canPerformEngineering('access', $type),
            in_array($type, BangunanApplication::TYPES, true) => $user->canPerformBangunan('access', $type),
            default => false,
        };
        if (! $module) {
            return false;
        }
        $query = Application::query()->whereKey($application->id);

        return ($type === 'LJUP' ? $query->visibleToLjupOfficer($user) : $query->visibleTo($user))->exists();
    }

    private function change(DepartmentReferral $referral, callable $apply): DepartmentReferral
    {
        return DB::transaction(function () use ($referral, $apply): DepartmentReferral {
            $locked = DepartmentReferral::query()->lockForUpdate()->findOrFail($referral->id);
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['referral' => 'Rujukan ini sudah dijawab atau ditarik balik.'])->errorBag('referral');
            }
            $apply($locked);

            return $locked;
        });
    }

    private function audit(DepartmentReferral $referral, string $event, User $actor, array $before, array $after, ?string $ipAddress): void
    {
        AuditLog::query()->create(['auditable_type' => DepartmentReferral::class, 'auditable_id' => $referral->id, 'event' => $event,
            'actor_id' => $actor->id, 'before_values' => $before, 'after_values' => $after + ['application_id' => $referral->application_id],
            'ip_address' => $ipAddress]);
    }

    private function notify(iterable $users, object $notification): void
    {
        foreach ($users as $user) {
            try {
                $user->notify($notification);
            } catch (Throwable $exception) {
                // An email failure never undoes the referral (ADR-433 pattern).
                report($exception);
            }
        }
    }
}
