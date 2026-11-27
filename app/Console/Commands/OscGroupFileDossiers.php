<?php

namespace App\Console\Commands;

use App\Services\Osc\FileDossierGroupingService;
use Illuminate\Console\Command;

class OscGroupFileDossiers extends Command
{
    protected $signature = 'osc:group-file-dossiers';

    protected $description = 'Group MBSP file dossiers and retain audited technical duplicate representations';

    public function handle(FileDossierGroupingService $service): int
    {
        foreach ($service->group() as $key => $value) {
            $this->line($key.': '.$value);
        }

        return self::SUCCESS;
    }
}
