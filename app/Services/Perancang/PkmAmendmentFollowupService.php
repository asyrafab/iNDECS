<?php

declare(strict_types=1);

namespace App\Services\Perancang;

/**
 * Workshop PRC-008 (retired): Borang J replaced the amendment follow-up, and its page section and dashboard
 * panel now read Borang J. Only the open states remain, for the cutover of rows that predate it (Prc008Cutover).
 */
final class PkmAmendmentFollowupService
{
    public const OPEN = ['menunggu_mesyuarat', 'dalam_agenda', 'perlu_manual', 'disyorkan_tolak'];
}
