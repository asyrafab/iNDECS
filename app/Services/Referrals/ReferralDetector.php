<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Models\Application;
use App\Models\BangunanApplication;
use App\Models\DepartmentReferral;
use App\Models\PkmApplication;
use App\Models\User;
use App\Services\CorePermissionService;
use Illuminate\Support\Facades\DB;

/**
 * Workshop LSK-002 (Wave 3): finds words in an application's own free text that suggest a
 * department (Landskap for now) should be asked. It only alerts; the officer decides.
 */
final class ReferralDetector
{
    public const QUIET_STATUSES = ['approved', 'rejected', 'withdrawn', 'closed'];

    /**
     * @return array{terms: list<string>, sources: array<string, list<string>>, fingerprint: string}|null
     */
    public function detect(Application $application, string $department): ?array
    {
        $words = array_values(array_filter((array) config('referrals.detection.'.$department, []), 'is_string'));
        if ($words === [] || $application->responsible_department_id === $department) {
            return null;
        }
        $terms = [];
        $sources = [];
        $matchedTexts = [];
        foreach ($this->texts($application) as [$label, $text]) {
            $found = array_values(array_filter($words, fn (string $word) => preg_match($this->pattern($word), $text) === 1));
            if ($found === []) {
                continue;
            }
            $sources[$label] = array_values(array_unique([...($sources[$label] ?? []), ...$found]));
            $terms = [...$terms, ...$found];
            $matchedTexts[] = $label."\n".preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
        }
        if ($terms === []) {
            return null;
        }
        sort($matchedTexts);
        // Order of terms follows the configured list so the alert reads the same every time.
        $terms = array_values(array_intersect($words, array_unique($terms)));

        return ['terms' => $terms, 'sources' => $sources, 'fingerprint' => hash('sha256', $department."\n".implode("\n\n", $matchedTexts))];
    }

    /** The alert to show this user on the record, or null when quiet. */
    public function alert(User $user, Application $application, string $department = 'JLAND', ?bool $canSend = null): ?array
    {
        // Decided and closed records (most imported history) stay quiet; the alert is for work in progress.
        $status = $application->current_status instanceof \BackedEnum ? $application->current_status->value : (string) $application->current_status;
        if (in_array($status, self::QUIET_STATUSES, true) || ! ($canSend ?? app(DepartmentReferralService::class)->canSend($user, $application))) {
            return null;
        }
        $detection = $this->detect($application, $department);
        if ($detection === null) {
            return null;
        }
        $referrals = DepartmentReferral::query()->where('application_id', $application->id)->where('to_department_id', $department);
        if ((clone $referrals)->whereIn('status', DepartmentReferral::OPEN)->exists()
            || (clone $referrals)->where('status', 'dijawab')->where('detection_fingerprint', $detection['fingerprint'])->exists()
            || DB::table('core.referral_detection_dismissals')->where(['application_id' => $application->id, 'department_id' => $department,
                'fingerprint' => $detection['fingerprint']])->exists()) {
            return null;
        }

        return $detection + ['department' => $department];
    }

    /** Dismisses only the text the officer was shown: a stale fingerprint is ignored. */
    public function dismiss(User $user, Application $application, ?string $shownFingerprint, string $department = 'JLAND'): bool
    {
        $detection = $this->detect($application, $department);
        if ($detection === null || ! is_string($shownFingerprint) || ! hash_equals($detection['fingerprint'], $shownFingerprint)) {
            return false;
        }
        DB::transaction(function () use ($user, $application, $department, $detection): void {
            $inserted = DB::table('core.referral_detection_dismissals')->insertOrIgnore([
                'application_id' => $application->id, 'department_id' => $department, 'fingerprint' => $detection['fingerprint'],
                'matched_terms' => json_encode($detection['terms']), 'dismissed_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted > 0) {
                \App\Models\AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $application->id,
                    'event' => 'referral_detection_dismissed', 'actor_id' => $user->id,
                    'after_values' => ['department_id' => $department, 'matched_terms' => $detection['terms']], 'ip_address' => request()?->ip()]);
            }
        });

        return true;
    }

    /**
     * Free text written for this application. Fixed-list codes (facility types, add-on codes) are
     * left out: they would match every record that has, for example, open space.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function texts(Application $application): array
    {
        $texts = [['Tajuk', $application->title], ['Keterangan', $application->description]];
        $type = (string) $application->application_type_id;
        if ($type === 'PKM' && ($pkm = $application->pkm) !== null) {
            $texts = [...$texts, ...$this->pkmTexts($pkm, '')];
        }
        if (in_array($type, BangunanApplication::TYPES, true)) {
            $texts[] = ['Catatan teknikal', $application->bangunan?->technical_notes];
            foreach ($this->relatedPkms($application) as $pkm) {
                $texts = [...$texts, ...$this->pkmTexts($pkm, ' berkaitan')];
            }
        }

        return array_values(array_filter($texts, fn (array $row) => is_string($row[1]) && trim($row[1]) !== ''));
    }

    /** @return list<array{0: string, 1: ?string}> */
    private function pkmTexts(PkmApplication $pkm, string $suffix): array
    {
        $texts = [];
        if ($suffix === '') {
            $texts[] = ['Guna tanah dicadangkan', $pkm->proposed_land_use];
            $texts[] = ['Piawaian perancangan', $pkm->planning_standards];
            foreach ($pkm->facilities()->get(['name', 'notes']) as $facility) {
                $texts[] = ['Kemudahan', trim($facility->name.' '.$facility->notes)];
            }
        }
        $texts[] = ['Syarat teknikal'.$suffix, $pkm->technical_conditions];
        foreach ($pkm->conditions->pluck('condition_text') as $condition) {
            $texts[] = ['Syarat KM'.$suffix, $condition];
        }

        return $texts;
    }

    /** PKMs sharing the plan's base file reference or development case. */
    private function relatedPkms(Application $application): \Illuminate\Support\Collection
    {
        if (blank($application->base_file_reference) && blank($application->development_case_id)) {
            return collect();
        }

        return PkmApplication::query()->whereIn('application_id', Application::query()->where('application_type_id', 'PKM')
            ->whereKeyNot($application->id)
            ->where(function ($query) use ($application): void {
                $query->whereRaw('false');
                if (filled($application->base_file_reference)) {
                    $query->orWhere('base_file_reference', $application->base_file_reference);
                }
                if (filled($application->development_case_id)) {
                    $query->orWhere('development_case_id', $application->development_case_id);
                }
            })->select('id'))->orderBy('application_id')->limit(10)->with('conditions')->get();
    }

    private function pattern(string $word): string
    {
        $parts = array_map(fn (string $part) => preg_quote($part, '/'), preg_split('/\s+/u', trim($word)) ?: []);

        return '/(?<![\p{L}\p{N}])'.implode('\s+', $parts).'(?![\p{L}\p{N}])/iu';
    }
}
