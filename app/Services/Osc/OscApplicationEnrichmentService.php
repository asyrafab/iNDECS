<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Enums\DocumentVerificationStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OscApplicationEnrichmentService
{
    public const MINUTE_DOC_TYPE_CODE = 'osc_minute_attachment';

    /**
     * Enrich PKT, PKP, and PL applications using cross-referenced PKM, Bangunan, and JKOSC Minute Paper data.
     *
     * @return array<string, int>
     */
    public function enrichAll(): array
    {
        $now = now();
        $docTypeId = $this->ensureMinuteDocumentType($now);

        $stats = [
            'total_kej_land_applications' => 0,
            'matched_by_osc_stem' => 0,
            'matched_by_lot_mukim' => 0,
            'titles_enriched' => 0,
            'addresses_enriched' => 0,
            'parties_added' => 0,
            'extensions_enriched' => 0,
            'development_cases_linked' => 0,
            'minute_documents_attached' => 0,
        ];

        // 1. Build lookup indexes from PKM, Bangunan, and JKOSC full papers
        [$byOscStem, $byLotKey] = $this->buildCrossDepartmentIndexes();

        // 2. Link Development Cases across ALL departments (PKM, Bangunan, PKT, PKP, PL) sharing an exact OSC stem
        $stats['development_cases_linked'] = $this->linkDevelopmentCasesByOscStem($byOscStem, $now);

        // 3. Load all PKT, PKP, and PL applications with their primary site, lots, parties, and linked JKOSC decisions
        $apps = DB::table('core.applications as a')
            ->join('core.application_sites as asite', function ($join): void {
                $join->on('asite.application_id', '=', 'a.id')->where('asite.is_primary', '=', true);
            })
            ->join('core.sites as s', 's.id', '=', 'asite.site_id')
            ->whereIn('a.application_type_id', ['PKT', 'PKP', 'PL'])
            ->select([
                'a.id',
                'a.application_type_id',
                'a.application_reference',
                'a.external_reference',
                'a.title',
                'a.description',
                'a.submission_year',
                's.id as site_id',
                's.development_address',
                's.district',
                's.mukim',
            ])
            ->orderBy('a.id')
            ->get();

        $stats['total_kej_land_applications'] = $apps->count();

        foreach ($apps->chunk(150) as $chunk) {
            $appIds = $chunk->pluck('id')->all();

            $lotsByApp = DB::table('core.application_lots as al')
                ->join('core.lots as l', 'l.id', '=', 'al.lot_id')
                ->whereIn('al.application_id', $appIds)
                ->select('al.application_id', 'l.lot_number')
                ->get()
                ->groupBy('application_id');

            $partiesByApp = DB::table('core.application_parties')
                ->whereIn('application_id', $appIds)
                ->select('application_id', 'role')
                ->get()
                ->groupBy('application_id');

            $decisionsByApp = DB::table('core.osc_minute_decisions as d')
                ->join('core.osc_minute_meetings as m', 'm.id', '=', 'd.minute_meeting_id')
                ->whereIn('d.application_id', $appIds)
                ->select([
                    'd.application_id',
                    'd.department_file_ref',
                    'd.osc_file_ref',
                    'd.paper_code',
                    'd.decision_code',
                    'd.decision_date',
                    'd.decision_text',
                    'd.conditions_text',
                    'm.meeting_number',
                    'm.local_attachment_path',
                    'm.attachment_sha256',
                ])
                ->orderBy('d.decision_date')
                ->orderBy('d.id')
                ->get()
                ->groupBy('application_id');

            DB::transaction(function () use ($chunk, $lotsByApp, $partiesByApp, $decisionsByApp, $byOscStem, $byLotKey, $docTypeId, $now, &$stats): void {
                foreach ($chunk as $app) {
                    $decisions = ($decisionsByApp->get($app->id) ?? collect())->all();
                    $lotNumbers = ($lotsByApp->get($app->id) ?? collect())->pluck('lot_number')->all();
                    $existingRoles = ($partiesByApp->get($app->id) ?? collect())->pluck('role')->flip()->all();

                    $oscStem = $this->extractOscStem((string) ($app->external_reference ?? ''));
                    if ($oscStem === '') {
                        foreach ($decisions as $dec) {
                            $oscStem = $this->extractOscStem((string) ($dec->osc_file_ref ?? ''));
                            if ($oscStem !== '') {
                                break;
                            }
                        }
                    }

                    $context = null;
                    $matchKind = null;
                    if ($oscStem !== '' && isset($byOscStem[$oscStem])) {
                        $context = $byOscStem[$oscStem];
                        $matchKind = 'osc_stem';
                        $stats['matched_by_osc_stem']++;
                    } else {
                        $context = $this->matchContextByLot($app->district, $app->mukim, $lotNumbers, (int) $app->submission_year, $byLotKey);
                        if ($context !== null) {
                            $matchKind = 'lot_mukim';
                            $stats['matched_by_lot_mukim']++;
                        }
                    }

                    // A. Enrich generic table title & description if sibling project proposal is known
                    $typePrefix = match ($app->application_type_id) {
                        'PKT' => 'Pelan Kerja Tanah',
                        'PKP' => 'Pelan Jalan & Parit',
                        'PL' => 'Pelan Landskap',
                        default => $app->application_type_id,
                    };

                    $projectTitle = $context['project_title'] ?? null;
                    $isGenericTitle = str_starts_with((string) $app->title, 'Pelan Kerja Tanah (KTUP) —')
                        || str_starts_with((string) $app->title, 'Pelan Jalan dan Parit (JP) —')
                        || str_starts_with((string) $app->title, 'Pelan Landskap (PL) —');

                    if ($isGenericTitle && $projectTitle !== null && mb_strlen($projectTitle) >= 20) {
                        $cleanProposal = preg_replace('/^(?:Permohonan\s+Kebenaran\s+Merancang\s+(?:Untuk|Bagi)\s+)/iu', '', $projectTitle) ?? $projectTitle;
                        $newTitle = Str::limit($typePrefix.' — '.$cleanProposal, 250, '…');
                        $newDesc = (string) $app->description;
                        if (! str_contains($newDesc, 'Tajuk Cadangan Penuh:')) {
                            $newDesc .= ' · Tajuk Cadangan Penuh: '.$projectTitle;
                        }
                        DB::table('core.applications')->where('id', $app->id)->update([
                            'title' => $newTitle,
                            'description' => $newDesc,
                            'updated_at' => $now,
                        ]);
                        $stats['titles_enriched']++;
                    }

                    // B. Enrich site address if sibling has a fuller street/location address
                    $richAddress = $context['address'] ?? null;
                    if ($richAddress !== null && mb_strlen($richAddress) > mb_strlen((string) $app->development_address) + 10) {
                        DB::table('core.sites')->where('id', $app->site_id)->update([
                            'development_address' => $richAddress,
                            'updated_at' => $now,
                        ]);
                        $stats['addresses_enriched']++;
                    }

                    // C. Add missing consultant / owner / developer parties from matched sibling evidence
                    if ($context !== null) {
                        if (! isset($existingRoles['consultant']) && ! empty($context['consultant_name'])) {
                            $this->insertParty($app->id, 'consultant', [
                                'party_type' => 'organisation',
                                'name' => (string) $context['consultant_name'],
                                'registration_number' => $context['consultant_reg'] ?? null,
                                'phone' => $context['consultant_phone'] ?? null,
                            ], $now);
                            $stats['parties_added']++;
                        }
                        if (! isset($existingRoles['owner']) && ! empty($context['owner_name'])) {
                            $this->insertParty($app->id, 'owner', [
                                'party_type' => 'organisation',
                                'name' => (string) $context['owner_name'],
                            ], $now);
                            $stats['parties_added']++;
                        }
                        if (! isset($existingRoles['developer']) && ! empty($context['developer_name'])) {
                            $this->insertParty($app->id, 'developer', [
                                'party_type' => 'organisation',
                                'name' => (string) $context['developer_name'],
                                'registration_number' => $context['developer_ssm'] ?? null,
                                'address' => $context['developer_address'] ?? null,
                            ], $now);
                            $stats['parties_added']++;
                        }
                    }

                    // D. Enrich department extension fields (PKT / PKP / PL)
                    $this->enrichExtensionRow($app, $decisions, $context, $matchKind, $now);
                    $stats['extensions_enriched']++;

                    // E. Attach official JKOSC Minit Mesyuarat file in core.application_documents
                    $latestWithFile = null;
                    foreach (array_reverse($decisions) as $dec) {
                        if (! empty($dec->local_attachment_path)) {
                            $latestWithFile = $dec;
                            break;
                        }
                    }
                    if ($latestWithFile !== null && $this->attachMinuteDocument($app->id, $docTypeId, $latestWithFile, $now)) {
                        $stats['minute_documents_attached']++;
                    }
                }
            });
        }

        return $stats;
    }

    private function enrichExtensionRow(object $app, array $decisions, ?array $context, ?string $matchKind, mixed $now): void
    {
        $combinedConditions = implode("\n", array_filter(array_merge(
            array_map(fn ($d) => (string) ($d->conditions_text ?? ''), $decisions),
            [$context['conditions_text'] ?? '', $context['pkm_conditions'] ?? ''],
        )));

        $noteLines = [];
        foreach ($decisions as $d) {
            if (! empty($d->department_file_ref)) {
                $noteLines['dept_ref'] = 'No. Fail Jabatan: '.$d->department_file_ref;
            }
            if (! empty($d->osc_file_ref)) {
                $noteLines['osc_ref'] = 'No. Rujukan OSC: '.$d->osc_file_ref;
            }
            $noteLines[] = sprintf(
                '[JKOSC %s · %s] Keputusan: %s%s',
                $d->meeting_number ?? '-',
                $d->decision_date ?? '-',
                $d->decision_code ?? '-',
                ! empty($d->decision_text) ? ' ('.Str::limit((string) $d->decision_text, 240, '…').')' : '',
            );
        }
        if ($context !== null) {
            if (! empty($context['zoning'])) {
                $noteLines[] = 'Zon Rancangan: '.$context['zoning'];
            }
            if (! empty($context['road_access'])) {
                $noteLines[] = 'Akses Jalan: '.$context['road_access'];
            }
            if (! empty($context['drainage_outfall'])) {
                $noteLines[] = 'Sistem Pengaliran: '.$context['drainage_outfall'];
            }
        }
        $techNotes = implode("\n", array_values($noteLines));

        if ($app->application_type_id === 'PKT') {
            $platformLevel = null;
            if (preg_match('/paras\s+(?:tanah|platform)[^\d]{0,35}(\d{1,2}\.\d{1,3})\s*(?:m|meter)\b/iu', $combinedConditions, $m)) {
                $val = (float) $m[1];
                if ($val >= 0.5 && $val <= 50.0) {
                    $platformLevel = $val;
                }
            }
            $retaining = str_contains(mb_strtolower($combinedConditions), 'tembok')
                ? 'Tertakluk kepada syarat binaan tembok penahan / tembok konkrit sempadan mengikut kelulusan Jabatan Kejuruteraan MBSP.'
                : 'Mengikut pelan kerja tanah dan spesifikasi Jabatan Kejuruteraan MBSP.';
            $escp = 'Tertakluk kepada Pelan Kawalan Hakisan dan Kelodak (ESCP), kolam perangkap kelodak dan spesifikasi JPS / Jabatan Kejuruteraan MBSP.';

            $update = [
                'retaining_structures' => $retaining,
                'erosion_sediment_control' => $escp,
                'technical_notes' => $techNotes !== '' ? $techNotes : null,
                'updated_at' => $now,
            ];
            if ($platformLevel !== null) {
                $update['platform_level'] = $platformLevel;
            }
            DB::table('kejuruteraan.app_pkt_applications')->where('application_id', $app->id)->update($update);
        } elseif ($app->application_type_id === 'PKP') {
            $outfall = $context['drainage_outfall'] ?? $context['road_access'] ?? null;
            if ($outfall === null && ! empty($app->development_address)) {
                $outfall = 'Mengikut pelan jalan & parit tapak: '.Str::limit((string) $app->development_address, 180, '…');
            }
            $drainReserve = null;
            if (preg_match('/rizab\s+parit[^\d]{0,25}(\d{1,2}(?:\.\d{1,2})?)\s*(?:m|meter)\b/iu', $combinedConditions, $m)) {
                $drainReserve = (float) $m[1];
            }
            $update = [
                'outfall_location' => $outfall,
                'technical_notes' => $techNotes !== '' ? $techNotes : null,
                'updated_at' => $now,
            ];
            if ($drainReserve !== null) {
                $update['drain_reserve'] = $drainReserve;
            }
            DB::table('kejuruteraan.app_pkp_applications')->where('application_id', $app->id)->update($update);
        } elseif ($app->application_type_id === 'PL') {
            $basisText = mb_strtoupper(((string) $app->title).' '.($context['project_title'] ?? '').' '.($context['land_use'] ?? ''));
            $category = match (true) {
                str_contains($basisText, 'PERUMAHAN') || str_contains($basisText, 'TERES') || str_contains($basisText, 'PANGSAPURI') || str_contains($basisText, 'KEDIAMAN') => 'Skim Perumahan & Kawasan Lapang',
                str_contains($basisText, 'KILANG') || str_contains($basisText, 'INDUSTRI') || str_contains($basisText, 'GUDANG') || str_contains($basisText, 'LOGISTIK') => 'Pembangunan Perindustrian',
                str_contains($basisText, 'KEDAI') || str_contains($basisText, 'PERNIAGAAN') || str_contains($basisText, 'KOMERSIAL') || str_contains($basisText, 'PEJABAT') || str_contains($basisText, 'STESEN MINYAK') => 'Pembangunan Perniagaan & Komersial',
                str_contains($basisText, 'SEKOLAH') || str_contains($basisText, 'MASJID') || str_contains($basisText, 'DEWAN') || str_contains($basisText, 'ASRAMA') => 'Kemudahan Awam & Institusi',
                str_contains($basisText, 'BERCAMPUR') => 'Pembangunan Bercampur',
                default => 'Pelan Landskap Pembangunan (JKOSC)',
            };

            $openSpace = ($matchKind === 'osc_stem' && isset($context['open_space_sqm']) && (float) $context['open_space_sqm'] > 0)
                ? (float) $context['open_space_sqm']
                : null;

            $update = [
                'landscape_category' => $category,
                'buffer_planting' => 'Penyediaan tanaman teduhan dan landskap lembut mengikut Garis Panduan Jabatan Landskap MBSP.',
                'recreation_facilities' => ! empty($context['recreation_text'])
                    ? (string) $context['recreation_text']
                    : ($category === 'Skim Perumahan & Kawasan Lapang' ? 'Kawasan lapang dan kemudahan rekreasi mengikut pelan susun atur berlulus.' : null),
                'replacement_conditions' => $techNotes !== '' ? $techNotes : null,
                'updated_at' => $now,
            ];
            if ($openSpace !== null) {
                $update['open_space_area'] = $openSpace;
            }
            DB::table('landskap.app_pl_applications')->where('application_id', $app->id)->update($update);
        }
    }

    private function attachMinuteDocument(string $appId, int $docTypeId, object $dec, mixed $now): bool
    {
        $relPath = str_replace('\\', '/', (string) $dec->local_attachment_path);
        $absPath = base_path($relPath);
        if (! is_file($absPath)) {
            return false;
        }
        $size = filesize($absPath);
        if ($size === false || $size <= 0) {
            return false;
        }

        $basename = basename($relPath);
        $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            default => 'application/octet-stream',
        };
        $sha256 = ! empty($dec->attachment_sha256) ? (string) $dec->attachment_sha256 : hash_file('sha256', $absPath);
        $storagePath = 'osc-minutes://'.preg_replace('#^output/osc-minutes/#', '', $relPath);
        $displayName = sprintf('Minit_Mesyuarat_JKOSC_%s.%s', str_replace(['/', ' '], ['-', '_'], (string) ($dec->meeting_number ?? 'OSC')), $ext ?: 'pdf');

        $existingId = DB::table('core.application_documents')
            ->where('application_id', $appId)
            ->where('document_type_id', $docTypeId)
            ->where('revision_number', 1)
            ->value('id');

        $payload = [
            'original_name' => Str::limit($displayName, 255, ''),
            'storage_path' => $storagePath,
            'mime_type' => $mime,
            'size_bytes' => $size,
            'checksum_sha256' => $sha256,
            'uploaded_by' => null,
            'uploaded_at' => $now,
            'verification_status' => DocumentVerificationStatus::Accepted->value,
            'verification_remarks' => 'Minit Mesyuarat JKOSC Bil. '.($dec->meeting_number ?? '-').' (sumber E-Surat MBSP).',
            'verified_by' => null,
            'verified_at' => $now,
            'is_current' => true,
            'supersedes_id' => null,
            'scan_status' => 'clean',
            'scanned_at' => $now,
            'updated_at' => $now,
        ];

        if ($existingId === null) {
            DB::table('core.application_documents')->insert([
                'id' => (string) Str::ulid(),
                'application_id' => $appId,
                'document_type_id' => $docTypeId,
                'revision_number' => 1,
                'created_at' => $now,
            ] + $payload);

            return true;
        }

        DB::table('core.application_documents')->where('id', $existingId)->update($payload);

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $byOscStem
     */
    private function linkDevelopmentCasesByOscStem(array $byOscStem, mixed $now): int
    {
        $apps = DB::table('core.applications')
            ->whereNotNull('external_reference')
            ->select(['id', 'external_reference', 'title', 'development_case_id'])
            ->get();

        $appsByStem = [];
        foreach ($apps as $a) {
            $stem = $this->extractOscStem((string) $a->external_reference);
            if ($stem !== '') {
                $appsByStem[$stem][] = $a;
            }
        }

        // Also check osc_minute_decisions.osc_file_ref for linked applications
        $decLinks = DB::table('core.osc_minute_decisions')
            ->whereNotNull('application_id')
            ->whereNotNull('osc_file_ref')
            ->select(['application_id', 'osc_file_ref', 'title'])
            ->get();
        $appMap = $apps->keyBy('id');
        foreach ($decLinks as $dl) {
            $stem = $this->extractOscStem((string) $dl->osc_file_ref);
            if ($stem !== '' && isset($appMap[$dl->application_id])) {
                $appsByStem[$stem][] = $appMap[$dl->application_id];
            }
        }

        $linkedAppsCount = 0;
        $existingCases = DB::table('core.development_cases')->pluck('id', 'reference')->all();

        DB::transaction(function () use ($appsByStem, $byOscStem, &$existingCases, $now, &$linkedAppsCount): void {
            foreach ($appsByStem as $stem => $group) {
                $uniqueApps = [];
                foreach ($group as $item) {
                    $uniqueApps[$item->id] = $item;
                }
                if (count($uniqueApps) < 2) {
                    continue;
                }

                $caseRef = 'MBSP/'.$stem;
                $caseTitle = $byOscStem[$stem]['project_title'] ?? reset($uniqueApps)->title;
                $caseTitle = Str::limit((string) $caseTitle, 250, '…');

                if (! isset($existingCases[$caseRef])) {
                    $caseId = (string) Str::ulid();
                    DB::table('core.development_cases')->insert([
                        'id' => $caseId,
                        'reference' => $caseRef,
                        'title' => $caseTitle,
                        'description' => 'Kes pembangunan bersepadu merentasi jabatan berdasarkan rujukan induk OSC '.$caseRef.'.',
                        'overall_status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $existingCases[$caseRef] = $caseId;
                } else {
                    $caseId = $existingCases[$caseRef];
                }

                $idsToUpdate = array_keys($uniqueApps);
                $linkedAppsCount += DB::table('core.applications')
                    ->whereIn('id', $idsToUpdate)
                    ->whereNull('development_case_id')
                    ->update(['development_case_id' => $caseId, 'updated_at' => $now]);
            }
        });

        return $linkedAppsCount;
    }

    /**
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<array<string, mixed>>>}
     */
    private function buildCrossDepartmentIndexes(): array
    {
        $byOscStem = [];
        $byLotKey = [];

        // A. Full presented papers in core.osc_minute_decisions (PKM & Bangunan papers have full Cadangan titles & addresses)
        $papers = DB::table('core.osc_minute_decisions')
            ->where('item_kind', 'paper')
            ->select([
                'osc_file_ref', 'title', 'applicant_name', 'consultant_name',
                'district', 'mukim', 'lots', 'conditions_text', 'decision_date',
            ])
            ->get();

        foreach ($papers as $p) {
            $ctx = [
                'project_title' => $p->title,
                'address' => $this->extractAddressFromTitle((string) $p->title),
                'consultant_name' => $p->consultant_name,
                'conditions_text' => $p->conditions_text,
                'year' => $p->decision_date ? (int) substr((string) $p->decision_date, 0, 4) : null,
            ];
            $stem = $this->extractOscStem((string) ($p->osc_file_ref ?? ''));
            if ($stem !== '') {
                $byOscStem[$stem] = array_filter($ctx) + ($byOscStem[$stem] ?? []);
            }
            $lots = is_string($p->lots) ? (json_decode($p->lots, true) ?: []) : [];
            foreach ($lots as $lt) {
                $lk = $this->makeLotKey($p->district, $p->mukim, (string) $lt);
                if ($lk !== null) {
                    $byLotKey[$lk][] = $ctx;
                }
            }
        }

        // B. PKM applications + extracted brief particulars
        $pkmRows = DB::select(<<<'SQL'
            SELECT
                a.id, a.title, a.external_reference, a.submission_year,
                p.osc_reference, p.proposed_land_use, p.technical_conditions,
                p.open_space_provided_sqm, p.road_access, p.drainage_outfall,
                p.local_plan_zoning, p.structure_plan_zoning,
                p.developer_company_name, p.developer_ssm_number, p.developer_registered_address,
                p.land_owners_text,
                s.development_address, s.district, s.mukim
            FROM core.applications a
            JOIN perancang.app_pkm_applications p ON p.application_id = a.id
            LEFT JOIN core.application_sites asite ON asite.application_id = a.id AND asite.is_primary = true
            LEFT JOIN core.sites s ON s.id = asite.site_id
            WHERE a.application_type_id = 'PKM'
        SQL);

        $pkmLots = DB::table('core.application_lots as al')
            ->join('core.lots as l', 'l.id', '=', 'al.lot_id')
            ->join('core.applications as a', 'a.id', '=', 'al.application_id')
            ->where('a.application_type_id', 'PKM')
            ->select('al.application_id', 'l.lot_number')
            ->get()
            ->groupBy('application_id');

        $pkmConsultants = DB::table('core.application_parties as ap')
            ->join('core.parties as pt', 'pt.id', '=', 'ap.party_id')
            ->join('core.applications as a', 'a.id', '=', 'ap.application_id')
            ->where('a.application_type_id', 'PKM')
            ->where('ap.role', 'consultant')
            ->select('ap.application_id', 'pt.name')
            ->get()
            ->keyBy('application_id');

        foreach ($pkmRows as $r) {
            $ctx = array_filter([
                'project_title' => $r->title,
                'address' => $r->development_address,
                'land_use' => $r->proposed_land_use,
                'pkm_conditions' => $r->technical_conditions,
                'open_space_sqm' => $r->open_space_provided_sqm,
                'road_access' => $r->road_access,
                'drainage_outfall' => $r->drainage_outfall,
                'zoning' => $r->local_plan_zoning ?: $r->structure_plan_zoning,
                'developer_name' => $r->developer_company_name,
                'developer_ssm' => $r->developer_ssm_number,
                'developer_address' => $r->developer_registered_address,
                'owner_name' => $r->land_owners_text,
                'consultant_name' => $pkmConsultants[$r->id]->name ?? null,
                'year' => (int) $r->submission_year,
            ], fn ($v) => $v !== null && $v !== '');

            foreach ([$r->osc_reference, $r->external_reference] as $candOsc) {
                $stem = $this->extractOscStem((string) ($candOsc ?? ''));
                if ($stem !== '') {
                    $byOscStem[$stem] = $ctx + ($byOscStem[$stem] ?? []);
                }
            }
            foreach (($pkmLots->get($r->id) ?? collect()) as $lRow) {
                $lk = $this->makeLotKey($r->district, $r->mukim, (string) $lRow->lot_number);
                if ($lk !== null) {
                    $byLotKey[$lk][] = $ctx;
                }
            }
        }

        // C. Bangunan legacy records (for owner, consultant firm/reg, and address)
        $bgnRows = DB::select(<<<'SQL'
            SELECT
                a.title, a.external_reference, a.submission_year,
                b.source_payload, b.consultants_payload,
                s.development_address, s.district, s.mukim
            FROM core.applications a
            JOIN bangunan.app_pb_legacy_records b ON b.application_id = a.id
            LEFT JOIN core.application_sites asite ON asite.application_id = a.id AND asite.is_primary = true
            LEFT JOIN core.sites s ON s.id = asite.site_id
            WHERE a.responsible_department_id = 'JBANG'
        SQL);

        foreach ($bgnRows as $b) {
            $src = is_string($b->source_payload) ? (json_decode($b->source_payload, true) ?: []) : [];
            $cons = is_string($b->consultants_payload) ? (json_decode($b->consultants_payload, true) ?: []) : [];
            $firstCon = $cons[0] ?? [];
            $ctx = array_filter([
                'project_title' => $b->title,
                'address' => $b->development_address !== 'Tidak direkodkan (warisan)' ? $b->development_address : null,
                'owner_name' => $src['pmn_tuan_tanah'] ?? null,
                'consultant_name' => $firstCon['prd_perunding'] ?? ($firstCon['prd_arkitek'] ?? null),
                'consultant_reg' => $firstCon['prd_no_daftar'] ?? null,
                'consultant_phone' => $firstCon['prd_tel'] ?? null,
                'year' => (int) $b->submission_year,
            ], fn ($v) => $v !== null && $v !== '');

            $lotRaw = (string) ($src['pmn_no_lot'] ?? '');
            foreach (preg_split('/\s*(?:,|&|;|\bdan\b)\s*/iu', $lotRaw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $lt) {
                $lk = $this->makeLotKey($b->district, $b->mukim, $lt);
                if ($lk !== null && count($byLotKey[$lk] ?? []) < 8) {
                    $byLotKey[$lk][] = $ctx;
                }
            }
        }

        return [$byOscStem, $byLotKey];
    }

    /**
     * @param  list<string>  $lotNumbers
     * @param  array<string, list<array<string, mixed>>>  $byLotKey
     * @return array<string, mixed>|null
     */
    private function matchContextByLot(?string $district, ?string $mukim, array $lotNumbers, int $year, array $byLotKey): ?array
    {
        foreach ($lotNumbers as $rawLot) {
            $lk = $this->makeLotKey($district, $mukim, $rawLot);
            if ($lk === null || ! isset($byLotKey[$lk])) {
                continue;
            }
            $candidates = $byLotKey[$lk];
            usort($candidates, function (array $a, array $b) use ($year): int {
                $da = isset($a['year']) ? abs(((int) $a['year']) - $year) : 99;
                $db = isset($b['year']) ? abs(((int) $b['year']) - $year) : 99;

                return $da <=> $db;
            });
            $best = $candidates[0];
            if (! isset($best['year']) || abs(((int) $best['year']) - $year) <= 4) {
                return $best;
            }
        }

        return null;
    }

    private function makeLotKey(?string $district, ?string $mukim, string $lotRaw): ?string
    {
        if (blank($district) || $district === 'Tidak direkodkan') {
            return null;
        }
        if (preg_match('/\b(?:PT|PLOT)\b/iu', $lotRaw)) {
            return null;
        }
        if (! preg_match('/\b(\d{1,6})\b/', $lotRaw, $mLot)) {
            return null;
        }
        $lotNo = ltrim($mLot[1], '0') ?: '0';
        $mukimKey = 'ANY';
        if (! blank($mukim) && preg_match('/(Mukim|Seksyen)\s*(\d{1,2})/iu', (string) $mukim, $mm)) {
            $mukimKey = strtoupper($mm[1][0]).((int) $mm[2]);
        }

        return strtoupper(trim($district)).'|'.$mukimKey.'|'.$lotNo;
    }

    private function extractAddressFromTitle(string $title): ?string
    {
        if (preg_match('/\b(Di\s+Atas\s+(?:Sebahagian\s+|Sbhg\.?\s+)?(?:Lot|PT|Plot)\b.+)$/iu', $title, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    private function insertParty(string $appId, string $role, array $data, mixed $now): void
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || $name === '-') {
            return;
        }
        $partyId = (string) Str::ulid();
        $row = [
            'party_type' => $data['party_type'] ?? 'organisation',
            'name' => Str::limit($name, 250, ''),
            'registration_number' => isset($data['registration_number']) ? Str::limit((string) $data['registration_number'], 250, '') : null,
            'email' => null,
            'phone' => isset($data['phone']) ? Str::limit((string) $data['phone'], 40, '') : null,
            'address' => $data['address'] ?? null,
        ];
        DB::table('core.parties')->insert(['id' => $partyId, ...$row, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('core.application_parties')->insert([
            'application_id' => $appId,
            'party_id' => $partyId,
            'role' => $role,
            'is_primary' => false,
            'submitted_snapshot' => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureMinuteDocumentType(mixed $now): int
    {
        DB::table('core.document_types')->insertOrIgnore([
            'code' => self::MINUTE_DOC_TYPE_CODE,
            'name' => 'Minit Mesyuarat Jawatankuasa Pusat Setempat (JKOSC)',
            'description' => 'Lampiran rasmi Minit Mesyuarat JKOSC daripada sistem E-Surat MBSP.',
            'allowed_extensions' => 'pdf,doc,docx',
            'max_file_size_kb' => 102400,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) DB::table('core.document_types')->where('code', self::MINUTE_DOC_TYPE_CODE)->value('id');
    }

    public function extractOscStem(string $oscRef): string
    {
        $s = preg_replace('/\s+/u', '', mb_strtoupper($oscRef)) ?? '';
        if (preg_match('/(15\/[UTS]\d{1,3}-\d{4}\/\d+)/u', $s, $m)) {
            // Normalise leading zeros on sequence segment e.g. 15/S72-2412/007 vs 15/S72-2412/0007
            if (preg_match('/^(15\/[UTS]\d{1,3}-\d{4})\/0*(\d+)$/u', $m[1], $parts)) {
                return $parts[1].'/'.str_pad($parts[2], 4, '0', STR_PAD_LEFT);
            }

            return $m[1];
        }

        return '';
    }
}
