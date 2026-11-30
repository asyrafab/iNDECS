<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\IssuedLetter;
use App\Services\Kejuruteraan\LjupLetterService;
use Illuminate\Console\Command;

/** KEJ-001: re-queue letters whose rendering or signing did not finish. */
final class RetryPendingLetters extends Command
{
    protected $signature = 'letters:retry {--id= : One letter id}';

    protected $description = 'Retry official letters that are still pending or failed';

    public function handle(LjupLetterService $letters): int
    {
        // Failed letters are retried one at a time (--id), after an officer has looked at why they failed.
        $query = $this->option('id')
            ? IssuedLetter::query()->whereIn('state', ['pending', 'failed'])->whereKey((string) $this->option('id'))
            : IssuedLetter::query()->where('state', 'pending')->orderBy('created_at');
        $count = 0;
        foreach ($query->pluck('id') as $id) {
            $letters->retry(null, $id);
            $count++;
        }
        $this->info($count.' surat dihantar semula.');

        return self::SUCCESS;
    }
}
