<?php

declare(strict_types=1);

namespace App\Services\Perancang\BorangJ;

use App\Services\Osc\OscPhase6AgencyClearancesService;
use Illuminate\Support\Facades\DB;

/** Suggests who must answer a condition: agencies and MBSP departments named in it, and the developer for payments. */
final class PartySuggester
{
    /** The certifier of Borang J, never a party to be chased. */
    private const CERTIFIER = 'Jabatan Perancang Bandar';

    private const DEVELOPER_WORDS = ['bayaran', 'sumbangan', 'caj'];

    /** @return list<array{party_type: string, party_code: string}> */
    public function suggest(string $text): array
    {
        $found = [];
        $add = function (string $type, string $code, array $needles) use ($text, &$found): void {
            foreach ($needles as $needle) {
                if (preg_match($this->pattern($needle), $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                    $at = $match[0][1];
                    $key = $type.'|'.$code;
                    if (! isset($found[$key]) || $found[$key]['at'] > $at) {
                        $found[$key] = ['at' => $at, 'party_type' => $type, 'party_code' => $code];
                    }
                }
            }
        };

        foreach (OscPhase6AgencyClearancesService::AGENCIES as $code => $name) {
            $add('agency', (string) $code, [(string) $code, $name]);
        }
        foreach (DB::table('core.departments')->get(['id', 'name']) as $department) {
            if (mb_strtolower(trim($department->name)) === mb_strtolower(self::CERTIFIER)) {
                continue;
            }
            $add('department', (string) $department->id, [trim($department->name)]);
        }
        $add('pemaju', 'PEMAJU', self::DEVELOPER_WORDS);

        usort($found, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return array_map(fn (array $row) => ['party_type' => $row['party_type'], 'party_code' => $row['party_code']], $found);
    }

    private function pattern(string $needle): string
    {
        return '/(?<![\p{L}\p{N}_])'.preg_quote($needle, '/').'(?![\p{L}\p{N}_])/iu';
    }
}
