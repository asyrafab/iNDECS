<?php

namespace App\Services\Perancang;

use App\Models\PkmApplication;
use App\Models\PkmFacility;
use Illuminate\Validation\Rule;

/**
 * Workshop PRC-002: the optional PKM detail sections officers may fill at registration or later.
 * One definition drives the form partial, validation, saving and the "Butiran belum diisi" list.
 */
class PkmDetailFields
{
    public const PENYERAHAN_CATEGORY = 'Penyerahan Hak Kebenaran Merancang';

    /** Kategori KM offered on the registration form. */
    public const CATEGORIES = ['Pembangunan Baharu', 'Perubahan Material Penggunaan', 'Pindaan Pelan', 'Pelanjutan Tempoh',
        self::PENYERAHAN_CATEGORY, 'Lain-lain'];

    /** Tambahan permohonan that may accompany one PKM (any combination). */
    public const ADDITIONAL_APPLICATIONS = [
        'nama_taman_jalan' => 'Nama Taman & Jalan',
        'pecah_sempadan' => 'Pecah Sempadan',
        'perlanjutan_km' => 'Perlanjutan Kebenaran Merancang',
        'tukarguna' => 'Tukarguna',
        'skim_kejiranan_berpengawal' => 'Skim Kejiranan Berpengawal',
    ];

    public const LAND_OWNER_TYPES = ['individu' => 'Individu', 'syarikat' => 'Syarikat'];

    public const FACILITY_TYPES = ['kemudahan_awam' => 'Kemudahan awam', 'kawasan_lapang' => 'Kawasan lapang',
        'tlk' => 'Tempat letak kenderaan', 'utiliti' => 'Utiliti', 'lain_lain' => 'Lain-lain'];

    /** Optional supporting documents (also inserted by migration 2026_11_27_000300). */
    public const SUPPORTING_DOCUMENTS = [
        ['code' => 'support_letter', 'name' => 'Surat Sokongan', 'description' => 'Surat sokongan agensi atau wakil rakyat bagi cadangan, jika ada.', 'order' => 70],
        ['code' => 'special_approval_letter', 'name' => 'Surat Kelulusan Perlingkungan Semula / Kelulusan Khas', 'description' => 'Kelulusan perlingkungan semula atau kelulusan khas Pihak Berkuasa Negeri yang berkaitan.', 'order' => 80],
        ['code' => 'impact_assessment', 'name' => 'Laporan SIA / TIA / EIA', 'description' => 'Laporan Penilaian Impak Sosial, Trafik atau Alam Sekitar yang berkaitan.', 'order' => 90],
        ['code' => 'water_supply_approval', 'name' => 'Ulasan / Kelulusan Enakmen Bekalan Air', 'description' => 'Ulasan atau kelulusan di bawah enakmen bekalan air, jika berkaitan.', 'order' => 100],
    ];

    /** @return array<string, array{title: string, help: string, fields: array<string, array{label: string, type: string, options?: array<string, string>}>}> */
    public function groups(): array
    {
        return [
            'pemohon' => ['title' => 'Maklumat pemohon (pemaju / perunding)', 'help' => 'Butiran syarikat daripada SSM dan Borang 49.', 'fields' => [
                'developer_company_name' => ['label' => 'Nama syarikat pemaju', 'type' => 'text'],
                'developer_ssm_number' => ['label' => 'No. pendaftaran syarikat (SSM)', 'type' => 'text', 'max' => 100],
                'developer_form49_ref' => ['label' => 'Rujukan Borang 49', 'type' => 'text', 'max' => 100],
                'developer_registered_address' => ['label' => 'Alamat pendaftaran syarikat', 'type' => 'textarea'],
                'developer_operating_address' => ['label' => 'Alamat operasi syarikat', 'type' => 'textarea'],
            ]],
            'pembangunan' => ['title' => 'Data pembangunan', 'help' => 'Nilai pembangunan dan tempat letak kenderaan. Komponen dan kemudahan awam di bawah.', 'fields' => [
                'gdv_amount' => ['label' => 'Gross Development Value / GDV (RM)', 'type' => 'money'],
                'total_floor_area_sqm' => ['label' => 'Jumlah luas lantai (m²)', 'type' => 'number'],
                'car_parking_required' => ['label' => 'TLK kereta diperlukan', 'type' => 'integer'],
                'car_parking_provided' => ['label' => 'TLK kereta disediakan', 'type' => 'integer'],
                'motorcycle_parking_required' => ['label' => 'TLK motosikal diperlukan', 'type' => 'integer'],
                'motorcycle_parking_provided' => ['label' => 'TLK motosikal disediakan', 'type' => 'integer'],
                'oku_parking_provided' => ['label' => 'TLK OKU disediakan', 'type' => 'integer'],
                'evcb_parking_provided' => ['label' => 'TLK EVCB disediakan', 'type' => 'integer'],
            ]],
            'tanah' => ['title' => 'Perihal tanah', 'help' => 'Daripada geran dan carian rasmi.', 'fields' => [
                'land_owner_type' => ['label' => 'Pemilik tanah (geran)', 'type' => 'select', 'options' => self::LAND_OWNER_TYPES],
                'land_owners_text' => ['label' => 'Nama pemilik dan butiran geran', 'type' => 'textarea'],
                'land_category' => ['label' => 'Kategori tanah', 'type' => 'textarea'],
                'declared_land_area_text' => ['label' => 'Keluasan tanah', 'type' => 'textarea'],
                'declared_parliament' => ['label' => 'Parlimen', 'type' => 'text', 'max' => 100],
                'declared_dun' => ['label' => 'DUN', 'type' => 'text', 'max' => 100],
                'site_condition' => ['label' => 'Keadaan semasa tapak', 'type' => 'textarea'],
                'assessment_tax_note' => ['label' => 'Cukai taksiran', 'type' => 'textarea'],
                'site_placement' => ['label' => 'Perletakan (lokasi)', 'type' => 'textarea'],
            ]],
            'zon' => ['title' => 'Pengesahan zoning', 'help' => 'Zoning, kepadatan, nisbah plot dan status KM berkaitan.', 'fields' => [
                'local_plan_zoning' => ['label' => 'Zoning Rancangan Tempatan', 'type' => 'textarea'],
                'structure_plan_zoning' => ['label' => 'Zoning Rancangan Struktur', 'type' => 'textarea'],
                'density_allowed_without_charge' => ['label' => 'Kepadatan dibenarkan', 'type' => 'text', 'max' => 80],
                'density_max_with_charge' => ['label' => 'Kepadatan maksima (dengan caj)', 'type' => 'text', 'max' => 80],
                'plot_ratio_allowed_without_charge' => ['label' => 'Nisbah plot dibenarkan', 'type' => 'text', 'max' => 60],
                'plot_ratio_allowed_with_charge' => ['label' => 'Nisbah plot dibenarkan (dengan caj)', 'type' => 'text', 'max' => 60],
                'rezoning_notes' => ['label' => 'Kelulusan perlingkungan semula', 'type' => 'textarea'],
                'related_km_reference' => ['label' => 'Rujukan KM berkaitan / asal', 'type' => 'text', 'max' => 160],
                'related_km_status' => ['label' => 'Status KM berkaitan', 'type' => 'text', 'max' => 160],
            ]],
            'caj' => ['title' => 'Caj pemajuan', 'help' => 'Pengiraan caj pemajuan dan caj peningkatan infrastruktur.', 'fields' => [
                'development_charge_amount' => ['label' => 'Caj pemajuan (RM)', 'type' => 'money'],
                'development_charge_basis' => ['label' => 'Asas pengiraan caj pemajuan', 'type' => 'textarea'],
                'infra_charge_density_amount' => ['label' => 'Caj infrastruktur - kepadatan (RM)', 'type' => 'money'],
                'infra_charge_floor_area_amount' => ['label' => 'Caj infrastruktur - ruang lantai setara (RM)', 'type' => 'money'],
                'infra_charge_plot_ratio_amount' => ['label' => 'Caj infrastruktur - nisbah plot (RM)', 'type' => 'money'],
            ]],
            'penyerahan' => ['title' => 'Penyerahan hak', 'help' => 'Bagi Penyerahan Hak Kebenaran Merancang. Isi rujukan KM asal di bahagian Pengesahan zoning.', 'fields' => [
                'assignor_name' => ['label' => 'Penyerah hak (pemegang KM asal)', 'type' => 'text'],
                'assignee_name' => ['label' => 'Penerima hak', 'type' => 'text'],
            ]],
        ];
    }

    /** @return list<string> */
    public function fieldNames(): array
    {
        return array_merge(...array_map(fn (array $group) => array_keys($group['fields']), array_values($this->groups())));
    }

    /** Groups shown for a record: Penyerahan hak only for that category. */
    public function groupsFor(?string $category): array
    {
        $groups = $this->groups();
        if ($category !== self::PENYERAHAN_CATEGORY) {
            unset($groups['penyerahan']);
        }

        return $groups;
    }

    /** Validation for `details.*`, `pkm.additional_applications`, `directors` and `facilities`. */
    public function rules(?string $category, ?string $facilityOwnerId = null): array
    {
        $rules = [
            'pkm.additional_applications' => ['nullable', 'array', 'max:'.count(self::ADDITIONAL_APPLICATIONS)],
            'pkm.additional_applications.*' => ['string', 'distinct', Rule::in(array_keys(self::ADDITIONAL_APPLICATIONS))],
            'details' => ['nullable', 'array'],
            'directors' => ['nullable', 'array', 'max:30'],
            'directors.*.name' => ['nullable', 'string', 'max:255'],
            'directors.*.address' => ['nullable', 'string', 'max:2000'],
            'facilities' => ['nullable', 'array', 'max:100'],
            'facilities.*.id' => $facilityOwnerId === null ? ['prohibited']
                : ['nullable', 'string', Rule::exists(PkmFacility::class, 'id')->where('application_id', $facilityOwnerId)],
            'facilities.*.name' => ['nullable', 'string', 'max:255'], // nameless rows are skipped when saving
            'facilities.*.facility_type' => ['nullable', 'string', 'max:80'],
            'facilities.*.phase' => ['nullable', 'string', 'max:80'],
            'facilities.*.units_required' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'facilities.*.units_provided' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'facilities.*.area_text' => ['nullable', 'string', 'max:160'],
        ];
        foreach ($this->groups() as $group) {
            foreach ($group['fields'] as $name => $field) {
                $rules['details.'.$name] = match ($field['type']) {
                    'text' => ['nullable', 'string', 'max:'.($field['max'] ?? 255)],
                    'textarea' => ['nullable', 'string', 'max:20000'],
                    'money' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
                    'number' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
                    'integer' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                    'select' => ['nullable', Rule::in(array_keys($field['options']))],
                };
            }
        }
        if ($category === self::PENYERAHAN_CATEGORY) {
            foreach (['related_km_reference', 'assignor_name', 'assignee_name'] as $name) {
                $rules['details.'.$name][0] = 'required';
            }
        }

        return $rules;
    }

    public function attributes(): array
    {
        $attributes = ['pkm.additional_applications.*' => 'tambahan permohonan', 'directors.*.name' => 'nama pengarah',
            'directors.*.address' => 'alamat pengarah', 'facilities.*.name' => 'nama kemudahan', 'facilities.*.id' => 'kemudahan'];
        foreach ($this->groups() as $group) {
            foreach ($group['fields'] as $name => $field) {
                $attributes['details.'.$name] = mb_strtolower($field['label']);
            }
        }

        return $attributes;
    }

    /** Titles of the groups with nothing recorded yet. */
    public function missingGroups(PkmApplication $pkm): array
    {
        $missing = [];
        foreach ($this->groupsFor($pkm->permission_category) as $group) {
            $filled = array_filter(array_keys($group['fields']), fn (string $name) => filled($pkm->getAttribute($name)));
            if ($filled === []) {
                $missing[] = $group['title'];
            }
        }

        return $missing;
    }
}
