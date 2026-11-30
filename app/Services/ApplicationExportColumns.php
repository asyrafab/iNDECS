<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Application;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Explicit export allowlist: never accept a database column or relationship path from a request. */
final class ApplicationExportColumns
{
    public function groups(string $department): array
    {
        $groups = [
            'Permohonan' => $this->fields('', [
                'application_reference' => 'Rujukan iNDECS', 'external_reference' => 'Rujukan luar / OSC', 'id' => 'ID rekod',
                'application_type_id' => 'Jenis', 'title' => 'Tajuk', 'description' => 'Keterangan',
                'submission_date' => 'Tarikh permohonan', 'submission_year' => 'Tahun',
                'current_stage' => 'Peringkat', 'current_status' => 'Status', 'priority' => 'Keutamaan',
                'assigned_at' => 'Tarikh penugasan', 'due_date' => 'Tarikh akhir', 'row_version' => 'Versi rekod',
                'created_at' => 'Tarikh rekod dicipta', 'updated_at' => 'Tarikh rekod dikemas kini',
            ]) + ['assignee' => ['label' => 'Pegawai ditugaskan', 'path' => 'assignee.name'],
                'department' => ['label' => 'Jabatan bertanggungjawab', 'path' => 'responsibleDepartment.name'],
                'case_reference' => ['label' => 'Rujukan kes pembangunan', 'path' => 'developmentCase.reference'],
                'case_title' => ['label' => 'Tajuk kes pembangunan', 'path' => 'developmentCase.title']],
            'Tapak dan koordinat (WGS84)' => $this->fields('sites.*.', [
                'development_address' => 'Alamat tapak', 'district' => 'Daerah', 'mukim' => 'Mukim', 'state' => 'Negeri',
                'site_area' => 'Keluasan tapak', 'site_area_unit' => 'Unit keluasan tapak',
                'latitude' => 'Latitud (WGS84)', 'longitude' => 'Longitud (WGS84)',
                'boundary_status' => 'Status sempadan', 'boundary_confidence' => 'Keyakinan sempadan',
                'boundary_verified_at' => 'Tarikh pengesahan sempadan', 'arcgis_global_id' => 'Rujukan GIS',
            ]),
            'Kawasan pilihan raya (padanan koordinat)' => [
                'dun' => ['label' => 'DUN', 'electoral_area' => 'dun'],
                'parlimen' => ['label' => 'Parlimen', 'electoral_area' => 'parlimen'],
            ],
            'Lot' => $this->fields('lots.*.', [
                'lot_number' => 'Nombor lot', 'lot_type' => 'Jenis lot', 'section' => 'Seksyen lot',
                'mukim' => 'Mukim lot', 'district' => 'Daerah lot', 'state' => 'Negeri lot',
                'land_area' => 'Keluasan lot', 'land_area_unit' => 'Unit keluasan lot',
            ]),
        ];
        foreach (['applicant' => 'Pemohon', 'developer' => 'Pemaju', 'owner' => 'Pemilik tanah', 'consultant' => 'Perunding'] as $role => $label) {
            $groups[$label] = [];
            foreach (['name' => 'Nama', 'registration_number' => 'No. pendaftaran', 'email' => 'E-mel', 'phone' => 'Telefon', 'address' => 'Alamat', 'role' => 'Peranan'] as $field => $fieldLabel) {
                $groups[$label][$role.'_'.$field] = ['label' => $label.' · '.$fieldLabel, 'party_role' => $role, 'field' => $field];
            }
        }
        $groups['Pihak lain dan butiran berulang'] = [
            'all_parties' => ['label' => 'Semua pihak (peranan dan butiran dikemukakan)', 'dataset' => 'parties'],
            'site_details' => ['label' => 'Semua butiran tapak', 'dataset' => 'sites'],
            'lot_details' => ['label' => 'Semua butiran lot', 'dataset' => 'lots'],
        ];
        if ($department === 'osc') {
            // ADR-433: the OSC register's shared columns across departments.
            $groups['Fail dan pengaktifan OSC'] = $this->fields('', [
                'base_file_reference' => 'No. fail induk', 'activated_at' => 'Tarikh diaktifkan OSC',
                'timer_working_days' => 'Tempoh sasaran (hari bekerja)',
            ]) + $this->fields('pkm.', ['permission_category' => 'Kategori KM (PKM)', 'additional_applications_text' => 'Tambahan permohonan (PKM)']);
            // Workshop LSK-001 (Wave 3): department referrals.
            $groups['Rujukan jabatan'] = [
                'referral_jland' => ['label' => 'Rujukan Landskap', 'referral' => 'JLAND'],
                'referrals' => ['label' => 'Rujukan jabatan (semua)', 'dataset' => 'referrals'],
            ];
        }
        if ($department === 'perancang') {
            $groups['Borang Perancang'] = $this->fields('pkm.', [
                'permission_category' => 'Kategori KM', 'permission_type' => 'Jenis KM', 'amendment_scope' => 'Skop pindaan KM',
                'additional_applications_text' => 'Tambahan permohonan', 'related_km_reference' => 'Rujukan KM berkaitan / asal',
                'related_km_status' => 'Status KM berkaitan', 'assignor_name' => 'Penyerahan hak: penyerah', 'assignee_name' => 'Penyerahan hak: penerima',
                'developer_form49_ref' => 'Rujukan Borang 49', 'directors_text' => 'Pengarah syarikat (Borang 49)',
                'land_owner_type_text' => 'Jenis pemilik tanah', 'development_charge_amount' => 'Caj pemajuan (RM)',
                'development_charge_basis' => 'Asas pengiraan caj pemajuan',
                'existing_land_use' => 'Guna tanah sedia ada', 'proposed_land_use' => 'Guna tanah dicadangkan',
                'density' => 'Kepadatan', 'plot_ratio' => 'Nisbah plot', 'number_of_units' => 'Bilangan unit',
                'number_of_storeys' => 'Bilangan tingkat', 'building_height' => 'Ketinggian bangunan',
                'planning_standards' => 'Piawaian perancangan', 'technical_conditions' => 'Syarat teknikal',
                'approval_valid_until' => 'Kelulusan sah sehingga', 'legacy_mjkp_id' => 'ID MJKP',
                'legacy_no_fail' => 'No. fail warisan', 'legacy_fail_m' => 'Fail M', 'legacy_status_code' => 'Kod status MJKP',
                'legacy_status_kini' => 'Status kini MJKP', 'legacy_kategori' => 'Kategori MJKP', 'legacy_keluasan' => 'Keluasan MJKP',
                'legacy_xid' => 'Koordinat X asal MJKP', 'legacy_yid' => 'Koordinat Y asal MJKP',
                'brief_form_code' => 'Kod borang brif', 'committee_name' => 'Jawatankuasa mesyuarat',
                'meeting_number' => 'Bil. mesyuarat', 'meeting_date' => 'Tarikh mesyuarat',
                'meeting_paper_ref' => 'Kertas mesyuarat bil.', 'layout_plan_ref' => 'Pelan susun atur bil.',
                'osc_reference' => 'No. rujukan OSC (brif)', 'is_appeal' => 'Permohonan rayuan',
                'initial_submitted_at' => 'Tarikh dikemukakan (brif)', 'resubmitted_at' => 'Tarikh dikemukakan semula (brif)',
                'plan_fee_paid_at' => 'Tarikh bayaran pelan', 'plan_fee_amount' => 'Bayaran pelan (RM)',
                'gdv_amount' => 'Gross Development Value / GDV (RM)',
                'total_floor_area_sqft' => 'Jumlah luas ruang lantai (kp)', 'total_floor_area_sqm' => 'Jumlah luas ruang lantai (m²)',
                'density_allowed_without_charge' => 'Kepadatan dibenarkan tanpa caj',
                'density_max_with_charge' => 'Kepadatan maksima dikenakan caj',
                'density_proposed_text' => 'Kepadatan dicadangkan (brif)',
                'plot_ratio_allowed_without_charge' => 'Nisbah plot dibenarkan tanpa caj',
                'plot_ratio_allowed_with_charge' => 'Nisbah plot dibenarkan dengan caj',
                'plot_ratio_proposed_text' => 'Nisbah plot dicadangkan (brif)',
                'open_space_required_sqm' => 'Kawasan lapang diperlukan (m²)',
                'open_space_provided_sqm' => 'Kawasan lapang disediakan (m²)',
                'open_space_percentage' => 'Peratus kawasan lapang (%)',
                'car_parking_required' => 'TLK kereta diperlukan', 'car_parking_provided' => 'TLK kereta disediakan',
                'motorcycle_parking_required' => 'TLK motosikal diperlukan', 'motorcycle_parking_provided' => 'TLK motosikal disediakan',
                'oku_parking_provided' => 'TLK OKU disediakan', 'evcb_parking_provided' => 'TLK EVCB disediakan',
                'developer_company_name' => 'Nama syarikat pemaju (SSM)', 'developer_ssm_number' => 'No. syarikat pemaju (SSM)',
                'developer_registered_address' => 'Alamat pendaftaran pemaju', 'developer_operating_address' => 'Alamat operasi pemaju',
                'developer_directors' => 'Pengarah syarikat pemaju', 'land_owners_text' => 'Pemilik tanah (brif)',
                'power_of_attorney_ref' => 'Rujukan surat kuasa (P.A.)', 'land_category' => 'Kategori tanah',
                'declared_land_area_text' => 'Keluasan tanah (brif)', 'site_placement' => 'Perletakan tapak',
                'declared_coordinates_text' => 'Koordinat dinyatakan (brif)', 'declared_parliament' => 'Parlimen dinyatakan (brif)',
                'declared_dun' => 'KADUN dinyatakan (brif)', 'site_condition' => 'Keadaan semasa tapak',
                'assessment_tax_note' => 'Catatan cukai taksiran', 'structure_plan_zoning' => 'Zon Rancangan Struktur',
                'local_plan_zoning' => 'Zon Rancangan Tempatan', 'rezoning_notes' => 'Catatan perlingkungan semula',
                'road_access' => 'Jalan / laluan keluar masuk', 'drainage_outfall' => 'Sistem pengaliran',
                'infra_charge_density_amount' => 'Caj peningkatan infrastruktur - kepadatan (RM)',
                'infra_charge_floor_area_amount' => 'Caj peningkatan infrastruktur - ruang lantai setara (RM)',
                'infra_charge_plot_ratio_amount' => 'Caj peningkatan infrastruktur - nisbah plot (RM)',
                'sec21_notice_taken' => 'Tindakan Sek. 21(6) Akta 172 diambil',
                'objection_hearing_meeting' => 'Mesyuarat mendengar bantahan', 'objection_hearing_date' => 'Tarikh mendengar bantahan',
                'objection_summary' => 'Ringkasan pendengaran bantahan', 'director_opinion' => 'Pandangan Pengarah Perancang Bandar',
                'committee_decision_request' => 'Syor keputusan jawatankuasa', 'signatory_name' => 'Penandatangan brif',
                'prepared_by' => 'Disediakan oleh', 'reviewed_by_1' => 'Disemak (1) oleh', 'reviewed_by_2' => 'Disemak (2) oleh',
            ]);
            $groups['Borang Perancang']['components'] = ['label' => 'Komponen pembangunan', 'dataset' => 'components'];
            $groups['Borang Perancang']['pkm_facilities'] = ['label' => 'Kemudahan awam & TLK (brif)', 'dataset' => 'pkm_facilities'];
            $groups['Borang Perancang']['pkm_technical_reviews'] = ['label' => 'Ulasan jabatan teknikal (brif)', 'dataset' => 'pkm_technical_reviews'];
            $groups['Borang Perancang']['pkm_neighbour_notices'] = ['label' => 'Notis lot berjiran Sek. 21(6) (brif)', 'dataset' => 'pkm_neighbour_notices'];
            $groups['Borang Perancang']['pkm_issues'] = ['label' => 'Isu teknikal & ketidakpatuhan (brif)', 'dataset' => 'pkm_issues'];
            $groups['Borang Perancang']['pkm_conditions'] = ['label' => 'Syarat perakuan pengarah (brif)', 'dataset' => 'pkm_conditions'];
        } elseif ($department === 'bangunan') {
            $groups['Borang Bangunan'] = $this->fields('bangunan.', [
                'building_category' => 'Kategori bangunan', 'building_use' => 'Kegunaan bangunan',
                'number_of_storeys' => 'Bilangan tingkat', 'number_of_units' => 'Bilangan unit',
                'gross_floor_area' => 'Jumlah luas lantai (m²)', 'technical_notes' => 'Catatan teknikal',
            ]);
            $groups['Rekod warisan Bangunan'] = $this->fields('legacyBuilding.source_payload.', [
                'pmn_id' => 'ID warisan (PmnID)', 'pmn_no_siri' => 'No. siri warisan', 'pmn_no_rujukan' => 'No. fail warisan',
                'pmn_status' => 'Kod status asal warisan', 'sk_kategori' => 'Kategori asal warisan',
                'pmn_pemohon' => 'Pemohon asal warisan', 'pmn_tuan_tanah' => 'Tuan tanah asal warisan',
                'pmn_no_lot' => 'Lot asal warisan', 'pmn_tkh_bayar' => 'Tarikh bayar warisan',
                'pmn_tkh_lulus' => 'Tarikh lulus warisan', 'pmn_tkh_tolak' => 'Tarikh tolak warisan',
                'pmn_tkh_batal' => 'Tarikh batal warisan', 'pmn_tkh_tarik_balik' => 'Tarikh tarik balik warisan',
                'pmn_tkh_tangguh' => 'Tarikh tangguh warisan', 'pmn_bayaran' => 'Fi pelan warisan (RM)',
                'pmn_bayaran_cagaran' => 'Cagaran warisan (RM)', 'pmn_no_rjk_perancang' => 'Rujukan perancang warisan',
                'pmn_keputusan_osc' => 'Keputusan OSC warisan', 'pmn_keputusan_ydp' => 'Keputusan YDP warisan',
            ]) + [
                'legacy_consultants' => ['label' => 'Perunding warisan (butiran penuh)', 'path' => 'legacyBuilding.consultants_payload'],
                'legacy_blocks' => ['label' => 'Kumpulan bangunan warisan (butiran penuh)', 'path' => 'legacyBuilding.buildings_payload'],
                'legacy_ccc' => ['label' => 'CCC warisan (mengikut rujukan fail; semak pautan dikongsi)', 'dataset' => 'legacy_ccc'],
                'legacy_link_status' => ['label' => 'Semakan pautan warisan', 'path' => 'legacyBuilding.review_notes'],
                'legacy_source' => ['label' => 'Permohonan warisan (butiran sumber penuh)', 'path' => 'legacyBuilding.source_payload'],
            ];
        } elseif ($department === 'landskap') {
            $groups['Borang Landskap'] = $this->fields('landscape.', [
                'landscape_category' => 'Kategori landskap', 'open_space_area' => 'Keluasan kawasan lapang',
                'softscape_area' => 'Keluasan softscape', 'hardscape_area' => 'Keluasan hardscape',
                'existing_trees' => 'Pokok sedia ada', 'retained_trees' => 'Pokok dikekalkan', 'proposed_trees' => 'Pokok dicadangkan',
                'proposed_species' => 'Spesies dicadangkan', 'buffer_planting' => 'Tanaman penampan',
                'recreation_facilities' => 'Kemudahan rekreasi', 'replacement_conditions' => 'Syarat tanaman gantian',
            ]);
        } elseif ($department !== 'osc') {
            $groups['Borang Kejuruteraan'] = $this->fields('earthworks.', [
                'existing_level' => 'Aras sedia ada', 'platform_level' => 'Aras platform', 'cut_volume' => 'Isipadu korekan',
                'fill_volume' => 'Isipadu tambakan', 'slope_gradient' => 'Kecerunan', 'retaining_structures' => 'Struktur penahan',
                'erosion_sediment_control' => 'Kawalan hakisan dan kelodak', 'technical_notes' => 'Catatan teknikal PKT',
            ]) + $this->fields('drainage.', [
                'catchment_area' => 'Kawasan tadahan', 'design_flow_rate' => 'Kadar aliran reka bentuk',
                'drain_width' => 'Lebar parit', 'drain_depth' => 'Kedalaman parit', 'drain_reserve' => 'Rizab parit',
                'detention_volume' => 'Isipadu takungan', 'outfall_location' => 'Titik lepasan', 'technical_notes' => 'Catatan teknikal PKP',
            ]) + ['ljup_details' => ['label' => 'Jenis pencahayaan LJUP', 'dataset' => 'ljup']];
        }
        $groups['Dokumen dan sejarah'] = [
            'documents' => ['label' => 'Dokumen dan revisi (metadata)', 'dataset' => 'documents'],
            'stage_history' => ['label' => 'Sejarah peringkat', 'dataset' => 'stageHistory'],
        ];

        return $groups;
    }

    private function fields(string $prefix, array $labels): array
    {
        $fields = [];
        foreach ($labels as $field => $label) {
            $fields[str_replace(['.', '*'], ['_', 'all'], $prefix.$field)] = ['label' => $label, 'path' => $prefix.$field];
        }

        return $fields;
    }

    public function columns(string $department): array
    {
        return array_merge(...array_values($this->groups($department)));
    }

    public function selected(string $department, mixed $selection, bool $choosing): array
    {
        $columns = $this->columns($department);
        if ($selection === null && ! $choosing) {
            return $columns;
        }
        $validated = Validator::make(['columns' => $selection], [
            'columns' => ['required', 'array', 'min:1', 'max:'.count($columns)],
            'columns.*' => ['required', 'string', 'distinct', Rule::in(array_keys($columns))],
        ], ['columns.required' => 'Pilih sekurang-kurangnya satu lajur Excel.'])->validate();

        return array_replace(array_flip($validated['columns']), array_intersect_key($columns, array_flip($validated['columns'])));
    }

    public function relations(string $department, array $columns): array
    {
        $relations = [];
        foreach ($columns as $column) {
            $root = explode('.', $column['path'] ?? '')[0];
            if (isset($column['electoral_area'])) {
                $relations[] = 'electoralSites';
            }
            if (in_array($root, ['sites', 'lots', 'assignee', 'responsibleDepartment', 'developmentCase', 'pkm', 'bangunan', 'landscape', 'earthworks', 'drainage', 'legacyBuilding'], true)) {
                $relations[] = $root;
            }
            if (isset($column['referral'])) {
                $relations[] = 'referrals';
            }
            if (isset($column['party_role']) || ($column['dataset'] ?? '') === 'parties') {
                $relations[] = 'applicationParties';
            }
            $dataset = $column['dataset'] ?? '';
            $relations = array_merge($relations, match ($dataset) {
                'sites', 'lots' => [$dataset], 'components' => ['pkm.components'],
                'pkm_facilities' => ['pkm.facilities'], 'pkm_technical_reviews' => ['pkm.technicalReviews'],
                'pkm_neighbour_notices' => ['pkm.neighbourNotices'], 'pkm_issues' => ['pkm.issues'],
                'pkm_conditions' => ['pkm.conditions'],
                'ljup' => ['ljup'], 'documents' => ['documents.documentType', 'documents.uploader', 'documents.verifier'],
                'stageHistory' => ['stageHistory.actor'], 'referrals' => ['referrals.toDepartment', 'referrals.replier'], 'legacy_ccc' => ['legacyBuilding.ccc'], default => [],
            });
        }

        return array_values(array_unique($relations));
    }

    public function values(Application $application, array $columns): array
    {
        return array_map(fn ($column) => $this->value($application, $column), array_values($columns));
    }

    private function value(Application $application, array $column): string
    {
        if (isset($column['electoral_area'])) {
            $sites = $application->electoralSites;
            if ($sites->isEmpty()) {
                return 'Tiada tapak direkodkan';
            }

            return $sites->map(fn ($site) => ($sites->count() > 1 ? $site->development_address.': ' : '').$site->electoralAreaLabel($column['electoral_area']))->implode("\n");
        }
        if (isset($column['referral'])) {
            $latest = $application->referrals->where('to_department_id', $column['referral'])->sortByDesc('created_at')->first();
            if ($latest === null) {
                return '';
            }

            return $latest->status === 'dijawab'
                ? 'Dijawab: '.$latest->positionLabel().' ('.$latest->replied_at?->timezone('Asia/Kuala_Lumpur')->format('d/m/Y').')'
                : $latest->statusLabel().' (dirujuk '.$latest->created_at->timezone('Asia/Kuala_Lumpur')->format('d/m/Y').')';
        }
        if (isset($column['party_role'])) {
            $roles = match ($column['party_role']) {
                'consultant' => ['consultant', 'principal_submitting_person', 'town_planner', 'architect', 'engineer'],
                'owner' => ['owner', 'landowner', 'land_owner'], default => [$column['party_role']],
            };

            return $application->applicationParties->whereIn('role', $roles)->sortBy('id')
                ->map(fn ($party) => $column['field'] === 'role' ? $party->role : ($party->submitted_snapshot[$column['field']] ?? ''))->implode("\n");
        }
        if (isset($column['dataset'])) {
            $value = match ($column['dataset']) {
                'parties' => $application->applicationParties->map(fn ($party) => ['role' => $party->role, 'primary' => $party->is_primary, 'details' => $party->submitted_snapshot])->all(),
                'sites' => $application->sites->map(fn ($site) => $site->only(['development_address', 'district', 'mukim', 'state', 'site_area', 'site_area_unit', 'latitude', 'longitude', 'boundary_status', 'boundary_confidence', 'boundary_match_tier', 'boundary_checks', 'boundary_verified_at']))->all(),
                'lots' => $application->lots->map(fn ($lot) => $lot->only(['lot_number', 'lot_type', 'section', 'district', 'mukim', 'state', 'land_area', 'land_area_unit']))->all(),
                'components' => $application->pkm?->components->map(fn ($component) => $component->only(['phase', 'name', 'category', 'number_of_units', 'number_of_storeys', 'unit_floor_area_sqft', 'total_floor_area_sqft', 'floor_area', 'percentage', 'notes']))->all(),
                'pkm_facilities' => $application->pkm?->facilities->map(fn ($f) => $f->only(['phase', 'facility_type', 'name', 'units_required', 'units_provided', 'units_surplus', 'area_text', 'area_sqm']))->all(),
                'pkm_technical_reviews' => $application->pkm?->technicalReviews->map(fn ($tr) => [
                    'item_number' => $tr->item_number, 'agency_code' => $tr->agency_code, 'agency_name' => $tr->agency_name,
                    'stance' => $tr->stance, 'reference_no' => $tr->reference_no, 'review_date' => $tr->review_date?->format('Y-m-d'),
                    'is_osc_online' => $tr->is_osc_online, 'comments' => $tr->comments,
                ])->all(),
                'pkm_neighbour_notices' => $application->pkm?->neighbourNotices->map(fn ($n) => [
                    'lot_number' => $n->lot_number, 'notice_date' => $n->notice_date?->format('Y-m-d'),
                    'has_objection' => $n->has_objection, 'status' => $n->objection_status_text, 'objector_name' => $n->objector_name,
                ])->all(),
                'pkm_issues' => $application->pkm?->issues->map(fn ($iss) => $iss->only(['issue_category', 'subject_or_agency', 'description', 'charge_amount']))->all(),
                'pkm_conditions' => $application->pkm?->conditions->map(fn ($c) => $c->only(['source', 'condition_number', 'condition_text']))->all(),
                'ljup' => $application->ljup?->only(['lighting_types']),
                'referrals' => $application->referrals->sortBy('created_at')->map(fn ($referral) => [
                    'to' => $referral->toDepartment?->name, 'date' => $referral->created_at?->toIso8601String(), 'reason' => $referral->reason,
                    'status' => $referral->statusLabel(), 'position' => $referral->positionLabel(), 'comments' => $referral->comments,
                    'replied_by' => $referral->replier?->name, 'replied_at' => $referral->replied_at?->toIso8601String(),
                ])->values()->all(),
                'legacy_ccc' => $application->legacyBuilding?->ccc->map(fn ($ccc) => ['link_status' => $ccc->link_status, 'source' => $ccc->source_payload])->all(),
                'documents' => $application->documents->map(fn ($document) => [
                    'name' => $document->original_name, 'type' => $document->documentType?->name,
                    'revision' => $document->revision_number, 'current' => $document->is_current, 'size_bytes' => $document->size_bytes,
                    'checksum_sha256' => $document->checksum_sha256, 'mime_type' => $document->mime_type,
                    'uploaded_at' => $document->uploaded_at?->toIso8601String(), 'uploaded_by' => $document->uploader?->name,
                    'verification' => $document->verification_status?->value, 'remarks' => $document->verification_remarks,
                    'verified_at' => $document->verified_at?->toIso8601String(), 'verified_by' => $document->verifier?->name,
                ])->all(),
                'stageHistory' => $application->stageHistory->map(fn ($history) => [
                    'date' => $history->created_at?->toIso8601String(), 'action' => $history->action, 'stage' => $history->new_stage?->label(),
                    'previous_stage' => $history->previous_stage?->label(), 'previous_status' => $history->previous_status?->label(),
                    'status' => $history->new_status?->label(), 'actor' => $history->actor?->name, 'remarks' => $history->remarks,
                ])->all(),
            };

            return $value ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
        }
        $value = data_get($application, $column['path']);
        if (str_contains($column['path'], '.*.')) {
            return implode("\n", array_map(fn ($item) => $this->text($item), $value ?? []));
        }

        return $this->text($value);
    }

    private function text(mixed $value): string
    {
        return match (true) {
            $value === null => '', $value instanceof DateTimeInterface => $value->format('d/m/Y H:i'),
            $value instanceof BackedEnum => method_exists($value, 'label') ? $value->label() : $value->value,
            is_array($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            is_bool($value) => $value ? 'Ya' : 'Tidak', default => (string) $value,
        };
    }
}
