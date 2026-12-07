<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Osc\AgendaItemPaper;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

final class NadiPdfPages
{
    public function count(AgendaItemPaper $paper, User $actor): int
    {
        $path = $this->verifiedPath($paper, $actor);

        return $this->pageCount($paper->sha256, $path);
    }

    /** @return array{string, int} */
    public function render(AgendaItemPaper $paper, int $page, User $actor): array
    {
        $path = $this->verifiedPath($paper, $actor);
        $count = $this->pageCount($paper->sha256, $path);
        abort_if($page < 1 || $page > $count, 404, 'Halaman kertas kerja tidak tersedia.');
        $pageNumber = (string) $page;
        $image = $this->run([
            config('nadi.pdftoppm'), '-f', $pageNumber, '-l', $pageNumber, '-scale-to', '1800', '-singlefile', '-png', $path,
        ]);
        abort_unless(str_starts_with($image, "\x89PNG\r\n\x1a\n"), 409, 'Halaman kertas kerja tidak dapat dipaparkan.');

        return [$image, $count];
    }

    private function verifiedPath(AgendaItemPaper $paper, User $actor): string
    {
        $stream = AgendaEvidenceFile::open($paper->path, $paper->sha256, 'paper', [
            'paper_id' => $paper->id, 'item_id' => $paper->agenda_item_id, 'actor_id' => $actor->id,
        ]);
        fclose($stream);

        return Storage::disk('local')->path($paper->path);
    }

    private function pageCount(string $sha256, string $path): int
    {
        return Cache::remember('nadi:pdf-pages:'.$sha256, 3600, function () use ($path): int {
            $metadata = $this->run([config('nadi.pdfinfo'), $path]);
            abort_unless(preg_match('/^Pages:\s+([1-9]\d*)\s*$/m', $metadata, $matches), 409, 'Bilangan halaman tidak tersedia.');

            return (int) $matches[1];
        });
    }

    /** @param list<string> $command */
    private function run(array $command): string
    {
        try {
            $process = new Process($command, null, ['LC_ALL' => 'C'], timeout: 12);
            $process->run();
        } catch (ExceptionInterface) {
            abort(503, 'Pemapar PDF tidak tersedia.');
        }

        abort_if($process->getExitCode() === 127 || $process->getExitCode() === 9009, 503, 'Pemapar PDF tidak tersedia.');
        abort_unless($process->isSuccessful(), 409, 'Kertas kerja tidak dapat dibuka oleh pemapar PDF.');

        return $process->getOutput();
    }
}
