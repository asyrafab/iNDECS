<?php

namespace App\Services\Perancang;

use App\Models\Application;
use App\Services\WorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Workshop PRC-007: working-day timer by Kategori KM and add-ons (longest applicable setting). */
class PkmTimerService
{
    public function __construct(private readonly WorkingCalendar $calendar) {}

    public function workingDaysFor(Application $application): int
    {
        $pkm = $application->pkm;
        $days = DB::table('perancang.timer_settings')
            ->where(fn ($query) => $query->where(['scope' => 'category', 'code' => (string) $pkm?->permission_category])
                ->orWhere(fn ($addons) => $addons->where('scope', 'addon')->whereIn('code', $pkm?->additional_applications ?? [])))
            ->max('working_days');

        return (int) ($days ?? DB::table('perancang.timer_settings')->where('scope', 'category')->max('working_days') ?? 60);
    }

    public function dueDate(CarbonImmutable $start, int $workingDays): CarbonImmutable
    {
        return $this->calendar->addWorkingDays($start, $workingDays);
    }

    /** @return array{used: int, left: int, overdue: bool}|null working days since activation and until the due date */
    public function progress(Application $application, ?CarbonImmutable $today = null): ?array
    {
        if ($application->activated_at === null || $application->due_date === null) {
            return null;
        }
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $start = CarbonImmutable::parse($application->activated_at)->startOfDay();
        $due = CarbonImmutable::parse($application->due_date)->startOfDay();
        $used = $this->countWorkingDays($start, $today);
        $overdue = $today->greaterThan($due);

        return ['used' => $used, 'left' => $overdue ? 0 : $this->countWorkingDays($today, $due), 'overdue' => $overdue];
    }

    /** Working days after $from up to and including $to. */
    private function countWorkingDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $count = 0;
        for ($day = $from->addDay(); $day->lessThanOrEqualTo($to) && $count < 2000; $day = $day->addDay()) {
            $count += $this->calendar->isWorkingDay($day) ? 1 : 0;
        }

        return $count;
    }
}
