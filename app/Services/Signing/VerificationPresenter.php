<?php

declare(strict_types=1);

namespace App\Services\Signing;

use App\Models\ApplicationDecision;
use App\Models\IssuedLetter;
use App\Models\PaidCheckJourney;
use App\Models\SignedDocument;

/**
 * KEJ-001: what the public verify page may show for a code. Record fields come from the database (so a copied QR
 * shows the true lot and owner); names are masked; no address, recipient, letter text, file path or IC number.
 */
final class VerificationPresenter
{
    public const KIND_LABELS = ['letter' => 'Surat keputusan', 'approved_plan' => 'Pelan diluluskan', 'listed' => 'Fail disenaraikan'];

    public function document(string $code): ?SignedDocument
    {
        $document = SignedDocument::query()->with('letter')->where('verification_code', VerificationCode::normalise($code))->first();

        return $document && $document->letter?->state === 'issued' ? $document : null;
    }

    public function for(string $code): ?array
    {
        $document = $this->document($code);
        if ($document === null) {
            return null;
        }
        $letter = $document->letter;
        $content = $letter->content_snapshot;
        $application = $letter->application()->first(['id', 'application_reference']);
        $psp = PaidCheckJourney::query()->where('paid_check_journeys.application_id', $letter->application_id)
            ->join('core.applicant_drafts as d', 'd.id', '=', 'paid_check_journeys.draft_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')->value('u.name');
        $superseding = $letter->status === 'superseded' && $letter->superseded_by
            ? IssuedLetter::query()->whereKey($letter->superseded_by)->where('state', 'issued')->value('verification_code') : null;

        return [
            'code' => $document->verification_code,
            'kind' => $document->kind,
            'kind_label' => self::KIND_LABELS[$document->kind] ?? $document->kind,
            'file_name' => $document->kind === 'letter' ? null : $document->file_name,
            'not_signed_reason_label' => $document->not_signed_reason ? (SignedDocument::NOT_SIGNED_LABELS[$document->not_signed_reason] ?? null) : null,
            'reference_no' => $letter->reference_no,
            'letter_code' => $letter->verification_code,
            'application_reference' => $application?->application_reference,
            'issued_date' => $letter->issued_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y'),
            'outcome_label' => ApplicationDecision::OUTCOME_LABELS[$content['outcome'] ?? ''] ?? null,
            'lots' => array_map(fn (array $lot): array => ['lot_number' => $lot['lot_number'], 'mukim' => $lot['mukim'], 'district' => $lot['district']],
                $content['lots'] ?? []),
            'owner_masked' => self::mask((string) ($content['owner'] ?? '')),
            'psp_masked' => self::mask((string) $psp),
            'issuer' => 'Jabatan Kejuruteraan, MBSP',
            'status' => $letter->status,
            'status_label' => $letter->statusLabel(),
            'revoked_date' => $letter->revoked_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y'),
            'superseded_by_code' => $superseding,
            'plans' => $document->kind === 'letter'
                ? $letter->documents()->where('kind', '!=', 'letter')->orderBy('id')->get(['file_name', 'verification_code', 'kind'])
                    ->map(fn (SignedDocument $d): array => ['file_name' => $d->file_name, 'code' => $d->verification_code, 'kind_label' => self::KIND_LABELS[$d->kind]])->all()
                : [],
            'signature_level' => $document->signed_sha256 ? $letter->signature_level : null,
        ];
    }

    /** signed | unsigned | listed | none, for a SHA-256 the visitor's browser computed. */
    public function check(SignedDocument $document, string $sha256): string
    {
        if ($document->signed_sha256 !== null && hash_equals($document->signed_sha256, $sha256)) {
            return 'signed';
        }
        if ($document->original_sha256 !== null && hash_equals($document->original_sha256, $sha256)) {
            return $document->kind === 'listed' ? 'listed' : 'unsigned';
        }

        return 'none';
    }

    /** Keeps the first word; later words become initials ("Syarikat Taman Bukit Sdn Bhd" → "Syarikat T. B. S. B."). */
    public static function mask(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        // Review M8: a word with a digit (an IC or company number typed into a name) is never shown, not even its first character.
        $hide = fn (string $w): bool => preg_match('/\d/u', $w) === 1;
        $first = array_shift($words);
        $first = $hide($first) ? 'X' : $first;

        return trim($first.' '.implode(' ', array_map(fn (string $w): string => ($hide($w) ? 'X' : mb_strtoupper(mb_substr($w, 0, 1))).'.', $words)));
    }
}
