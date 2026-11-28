<?php

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\PublicHoliday;
use App\Services\WorkingCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Workshop PRC-007 (ADR-433): working-day timer by Kategori KM and add-ons (longest applicable setting). */
class PkmTimerService
{
    private const ZONE = 'Asia/Kuala_Lumpur';

    /** @var array<string, true>|null public holidays (Y-m-d) loaded once per request */
    private ?array $holidays = null;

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

    /**
     * Malaysian calendar days: working days used since activation and left until the due date.
     *
     * @return array{used: int, left: int, overdue: bool}|null
     */
    public function progress(Application $application, ?CarbonInterface $now = null): ?array
    {
        if ($application->activated_at === null || $application->due_date === null) {
            return null;
        }
        $today = CarbonImmutable::parse(($now ?? CarbonImmutable::now())->setTimezone(self::ZONE)->toDateString(), self::ZONE);
        $start = CarbonImmutable::parse($application->activated_at->copy()->setTimezone(self::ZONE)->toDateString(), self::ZONE);
        $due = CarbonImmutable::parse($application->due_date->toDateString(), self::ZONE);
        $overdue = $today->greaterThan($due);

        return ['used' => $this->countWorkingDays($start, $today), 'left' => $overdue ? 0 : $this->countWorkingDays($today, $due), 'overdue' => $overdue];
    }

    /** Working days after $from up to and including $to, using one holiday lookup per request. */
    private function countWorkingDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $this->holidays ??= array_fill_keys(PublicHoliday::query()->pluck(PublicHoliday::query()->getModel()->getKeyName())
            ->map(fn ($date) => substr((string) $date, 0, 10))->all(), true);
        $count = 0;
        for ($day = $from->addDay(); $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            if (! $day->isWeekend() && ! isset($this->holidays[$day->toDateString()])) {
                $count++;
            }
        }

        return $count;
    }
}
