<?php

namespace App\Console\Commands;

use App\Services\Perancang\BorangJ\Prc008Cutover;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Borang J replaces the PRC-008 follow-up: converts its open rows once (safe to re-run). */
final class CutoverPrc008ToBorangJ extends Command
{
    protected $signature = 'pkm:borang-j-cutover';

    protected $description = 'Convert open PRC-008 amendment follow-ups to Borang J follow-ups';

    public function handle(Prc008Cutover $cutover): int
    {
        $result = $cutover->run(CarbonImmutable::now('Asia/Kuala_Lumpur'));
        $this->info("converted: {$result['converted']}, returned_items: {$result['returned_items']}, skipped: {$result['skipped']}");
        if ($result['skipped'] > 0) {
            $this->warn($result['skipped'].' baris PRC-008 dilangkau kerana PKM itu sudah mempunyai tindakan susulan Borang J yang terbuka; ia kekal terbuka.');
        }

        return self::SUCCESS;
    }
}
