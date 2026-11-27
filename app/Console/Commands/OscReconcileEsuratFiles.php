<?php

namespace App\Console\Commands;

use App\Services\Osc\EsuratFileReconciliationService;
use Illuminate\Console\Command;

final class OscReconcileEsuratFiles extends Command
{
    protected $signature = 'osc:reconcile-esurat-files {--directory=output/esurat-reconciliation-2026-11-27} {--cohort= : JSON array of application IDs within the review directory} {--references-only} {--apply}';

    protected $description = 'Reconcile source-backed file anatomy and shared-site cases, preserving original application identities';

    public function handle(EsuratFileReconciliationService $service): int
    {
        $directory = base_path($this->option('directory'));
        $ids = $this->option('cohort') ? json_decode(file_get_contents($directory.'/'.$this->option('cohort')), true, flags: JSON_THROW_ON_ERROR) : null;
        $plan = $service->prepare($directory, $ids, (bool) $this->option('references-only'));
        $json = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $planName = 'reconciliation-plan-'.substr(hash('sha256', $json), 0, 16).'.json';
        file_put_contents($directory.'/'.$planName, $json);
        file_put_contents($directory.'/reconciliation-plan.json', $json);
        $this->line(json_encode(['dispositions' => $plan['dispositions'], 'reference_patches' => count($plan['patches']), 'case_groups' => count($plan['case_groups']), 'holds' => count($plan['holds'])]));
        if ($this->option('apply')) {
            $result = $service->apply($plan);
            $this->line(json_encode($result));
            if (array_sum($result) > 0) {
                file_put_contents($directory.'/applied-plan.json', $json);
                file_put_contents($directory.'/apply-result.json', json_encode(['plan' => $planName, 'plan_sha256' => hash('sha256', $json), 'result' => $result], JSON_PRETTY_PRINT));
            }
        }

        return self::SUCCESS;
    }
}
