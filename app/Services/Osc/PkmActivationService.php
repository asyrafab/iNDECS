<?php

namespace App\Services\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\Perancang\PkmAssignedToPic;
use App\Services\Perancang\PicRotationService;
use App\Services\Perancang\PkmTimerService;
use App\Services\Tasks\OfficerTaskAccess;
use App\Services\Tasks\OfficerTaskService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Workshop PRC-007 (ADR-433): OSC activates a Pra-rundingan PKM. One transaction allocates the
 * file number, moves the record to Pendaftaran, assigns the district PIC by rotation, creates the
 * PIC's task and starts the timer; the PIC email is sent only after commit.
 */
class PkmActivationService
{
    public const DEPARTMENT_FILE_CODE = '70';

    /** Series as found in imported file numbers (e.g. 39-75, 3-31, T44, 39-7A). */
    public const SERIES_PATTERN = '/^[A-Z0-9]{1,6}(-[A-Z0-9]{1,6})?$/';

    public function __construct(
        private readonly PicRotationService $rotation,
        private readonly PkmTimerService $timer,
        private readonly OfficerTaskService $tasks,
        private readonly OfficerTaskAccess $access,
    ) {}

    /** District used for the PIC rotation: the primary site's, else the first site's. */
    public static function districtOf(Application $application): string
    {
        $application->loadMissing('sites');

        return trim((string) ($application->sites->firstWhere('pivot.is_primary', true)?->district ?? $application->sites->first()?->district));
    }

    public function activate(Application $application, User $actor, string $series): Application
    {
        $series = strtoupper(trim($series));
        if (! preg_match(self::SERIES_PATTERN, $series)) {
            throw ValidationException::withMessages(['series' => 'Siri fail tidak sah. Contoh: 39-75 atau T44.']);
        }

        $activated = DB::transaction(function () use ($application, $actor, $series): Application {
            /** @var Application $locked */
            $locked = Application::query()->lockForUpdate()->findOrFail($application->id);
            if ($locked->application_type_id !== 'PKM' || $locked->current_stage !== ApplicationStage::PreConsultation) {
                throw ValidationException::withMessages(['series' => 'Permohonan ini tidak lagi menunggu pengaktifan OSC.']);
            }
            $locked->load(['pkm', 'sites']);
            $district = self::districtOf($locked);
            if ($district === '') {
                throw ValidationException::withMessages(['series' => 'Daerah tapak belum direkodkan; PIC tidak dapat ditentukan.']);
            }

            $serial = $this->nextSerial($series);
            $pic = $this->rotation->next($district, $locked, fn (User $candidate): bool => $this->access->applications($candidate, 'work')->whereKey($locked->id)->exists()
                && $this->access->applications($candidate)->whereKey($locked->id)->exists());
            $now = CarbonImmutable::now();
            $days = $this->timer->workingDaysFor($locked);
            $due = $this->timer->dueDate($now, $days)->setTimezone('Asia/Kuala_Lumpur')->toDateString();
            $before = ['current_stage' => $locked->current_stage->value, 'current_status' => $locked->current_status->value];
            $reference = sprintf('MBSP/%s/%s/%d', self::DEPARTMENT_FILE_CODE, $series, $serial);

            $locked->forceFill([
                'base_file_reference' => $reference,
                'file_department_code' => self::DEPARTMENT_FILE_CODE,
                'file_series_code' => $series,
                'file_serial_number' => (string) $serial,
                'current_stage' => ApplicationStage::Registration,
                'current_status' => ApplicationStatus::Submitted,
                'assigned_to' => $pic->id,
                'assigned_at' => $now,
                'due_date' => $due,
                'activated_at' => $now,
                'activated_by' => $actor->id,
                'timer_working_days' => $days,
                'row_version' => (int) $locked->row_version + 1,
            ])->save();

            $locked->stageHistory()->create([
                'previous_stage' => ApplicationStage::PreConsultation,
                'new_stage' => ApplicationStage::Registration,
                'previous_status' => ApplicationStatus::Submitted,
                'new_status' => ApplicationStatus::Submitted,
                'action' => 'osc_activated',
                'actor_id' => $actor->id,
                'remarks' => "Diaktifkan oleh OSC selepas pra-rundingan. Fail {$reference}; PIC {$pic->name} ({$district}); tempoh {$days} hari bekerja.",
            ]);
            AuditLog::query()->create([
                'auditable_type' => Application::class,
                'auditable_id' => $locked->id,
                'event' => 'osc_activated',
                'actor_id' => $actor->id,
                'before_values' => $before,
                'after_values' => ['base_file_reference' => $reference, 'current_stage' => ApplicationStage::Registration->value,
                    'assigned_to' => $pic->id, 'district' => $district, 'due_date' => $due, 'timer_working_days' => $days],
                'ip_address' => request()?->ip(),
            ]);
            $this->tasks->createForAssignee($actor, $locked, $pic, 'Semak permohonan PKM baharu',
                "Diaktifkan oleh OSC. Fail {$reference}. Tempoh sasaran {$days} hari bekerja.", $due);

            return $locked;
        });

        DB::afterCommit(function () use ($activated): void {
            try {
                $activated->assignee?->notify(new PkmAssignedToPic($activated));
            } catch (\Throwable $error) {
                report($error); // activation stands; the PIC still has the task in Tugasan pegawai
            }
        });

        return $activated->fresh(['assignee', 'sites', 'pkm']);
    }

    /** Next serial in MBSP/70/<series>/; an advisory lock serialises allocations per series. */
    private function nextSerial(string $series): int
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['pkm-file-serial:'.$series]);
        $max = DB::table('applications')
            ->where('file_department_code', self::DEPARTMENT_FILE_CODE)
            ->where('file_series_code', $series)
            ->whereRaw("file_serial_number ~ '^[0-9]+$'")
            ->max(DB::raw('file_serial_number::int'));

        return ((int) $max) + 1;
    }
}
