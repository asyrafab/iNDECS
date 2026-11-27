<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Lot;
use App\Models\Party;
use App\Models\Site;
use App\Models\User;
use App\Services\ApplicationExportColumns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

final class ApplicationExcelExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public static function departments(): array
    {
        return [
            ['perancang', 'JPBD', 'PKM', 'planning_officer'],
            ['bangunan', 'JBANG', 'PB', 'building_officer'],
            ['landskap', 'JLAND', 'PL', 'landscape_officer'],
            ['kejuruteraan', 'JKEJ', 'PKT', 'engineering_officer'],
        ];
    }

    #[DataProvider('departments')]
    public function test_export_contains_all_authorised_records_and_valid_text_cells(string $department, string $id, string $type, string $role): void
    {
        $officer = User::factory()->create(['department_id' => $id, 'role' => $role, 'district' => 'Seberang Perai Tengah']);
        for ($i = 1; $i <= 26; $i++) {
            $this->record($id, $type, $i);
        }
        $foreign = $this->record($id, $type, 99, 'Seberang Perai Utara');
        $other = $this->record($id === 'JPBD' ? 'JBANG' : 'JPBD', $id === 'JPBD' ? 'PB' : 'PKM', 100);
        $this->actingAs($officer)->get(route($department.'.index'))->assertOk()->assertSee('Muat turun Excel');
        $response = $this->get(route($department.'.export', ['page' => 2]))->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $sheet = $this->sheet($response->baseResponse);
        $rows = $sheet->xpath('//*[local-name()="row"]');
        $this->assertCount(27, $rows);
        $text = $sheet->asXML();
        $this->assertStringNotContainsString($foreign->application_reference, $text);
        $this->assertStringNotContainsString($other->application_reference, $text);
        $this->assertStringContainsString('=HYPERLINK', $text);
        $this->assertStringContainsString('00123 &amp; café', $text);
        $this->assertCount(0, $sheet->xpath('//*[local-name()="f"]'));
        $this->assertCount(27 * count(app(ApplicationExportColumns::class)->columns($department)), $sheet->xpath('//*[local-name()="c"][@t="inlineStr"]'));
    }

    public function test_planning_export_reuses_search_status_category_year_and_boundary_filters(): void
    {
        $officer = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer', 'district' => 'Seberang Perai Tengah']);
        $match = $this->record('JPBD', 'PKM', 1);
        $nonmatch = $this->record('JPBD', 'PKM', 2);
        $filters = ['search' => '=HYPERLINK', 'status' => 'submitted', 'category' => 'Pembangunan Baharu', 'year' => 2026, 'boundary_status' => 'needs_review'];
        $this->actingAs($officer);
        foreach ([$filters, ['search' => 'no-such-record'], ['status' => 'in_review'], ['year' => 2025], ['boundary_status' => 'missing']] as $query) {
            $list = $this->get(route('perancang.index', $query))->assertOk()->viewData('applications');
            $sheet = $this->sheet($this->get(route('perancang.export', $query))->assertOk()->baseResponse);
            $this->assertCount($list->total() + 1, $sheet->xpath('//*[local-name()="row"]'));
            if ($query === $filters) {
                $this->assertStringContainsString($match->application_reference, $sheet->asXML());
                $this->assertStringNotContainsString($nonmatch->application_reference, $sheet->asXML());
            }
        }
    }

    #[DataProvider('departments')]
    public function test_export_requires_the_same_department_access(string $department, string $id, string $type, string $role): void
    {
        $this->get(route($department.'.export'))->assertRedirect(route('login'));
        $public = User::factory()->create(['account_type' => 'public', 'role' => 'public_applicant', 'department_id' => null]);
        $this->actingAs($public)->get(route($department.'.export'))->assertForbidden();
        $inactive = User::factory()->create(['department_id' => $id, 'role' => $role, 'is_active' => false]);
        $this->actingAs($inactive)->get(route($department.'.export'))->assertForbidden();
        $other = User::factory()->create(['department_id' => $id === 'JPBD' ? 'JBANG' : 'JPBD', 'role' => $id === 'JPBD' ? 'building_officer' : 'planning_officer']);
        $this->actingAs($other)->get(route($department.'.export'))->assertForbidden();
    }

    public function test_engineering_native_permission_does_not_export_ljup(): void
    {
        $officer = User::factory()->create(['department_id' => 'JKEJ', 'role' => 'engineering_officer']);
        DB::table('core.role_permissions')->where('role_id', 'engineering_officer')->where('permission_name', 'like', '%ljup%')->delete();
        $native = $this->record('JKEJ', 'PKT', 1);
        $ljup = $this->record('JKEJ', 'LJUP', 2);
        $sheet = $this->sheet($this->actingAs($officer)->get(route('kejuruteraan.export'))->assertOk()->baseResponse);
        $this->assertStringContainsString($native->application_reference, $sheet->asXML());
        $this->assertStringNotContainsString($ljup->application_reference, $sheet->asXML());
    }

    public function test_building_export_matches_type_search_and_status_filters(): void
    {
        $officer = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->record('JBANG', 'PB', 1);
        $this->record('JBANG', 'TEL', 2);
        $this->actingAs($officer);
        foreach ([['type' => 'TEL'], ['type' => 'PB', 'search' => '00123', 'status' => 'submitted'], ['status' => 'in_review']] as $filters) {
            $list = $this->get(route('bangunan.index', $filters))->assertOk()->viewData('applications');
            $sheet = $this->sheet($this->get(route('bangunan.export', $filters))->assertOk()->baseResponse);
            $this->assertCount($list->total() + 1, $sheet->xpath('//*[local-name()="row"]'));
            foreach ($list as $application) {
                $this->assertStringContainsString($application->application_reference, $sheet->asXML());
            }
        }
        $this->get(route('bangunan.export', ['type' => 'PKM']))->assertSessionHasErrors('type');
    }

    public function test_user_can_select_party_lot_and_coordinate_columns_in_requested_order(): void
    {
        $officer = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $application = $this->record('JPBD', 'PKM', 1);
        $application->sites->first()->update(['latitude' => '5.1234567', 'longitude' => '100.7654321']);
        $lot = Lot::create(['lot_number' => 'PT 00123', 'mukim' => 'Mukim 6', 'district' => 'Seberang Perai Tengah']);
        $application->lots()->attach($lot);
        foreach (['applicant' => 'Pemohon Asal', 'developer' => 'Pemaju Asal', 'owner' => 'Pemilik Asal', 'architect' => 'Arkitek Asal', 'engineer' => 'Jurutera Asal'] as $role => $name) {
            $party = Party::create(['name' => 'Nama terkini berbeza']);
            $application->applicationParties()->create(['party_id' => $party->id, 'role' => $role, 'submitted_snapshot' => ['name' => $name, 'registration_number' => '000123']]);
        }
        $columns = ['developer_name', 'applicant_name', 'owner_name', 'consultant_name', 'lots_all_lot_number', 'sites_all_latitude', 'sites_all_longitude'];
        $response = $this->actingAs($officer)->get(route('perancang.export', ['choose_columns' => 1, 'columns' => $columns]))->assertOk();
        $sheet = $this->sheet($response->baseResponse);
        $values = $sheet->xpath('//*[local-name()="row"][@r="2"]/*[local-name()="c"]/*[local-name()="is"]/*[local-name()="t"]');
        $this->assertSame(['Pemaju Asal', 'Pemohon Asal', 'Pemilik Asal', "Arkitek Asal\nJurutera Asal", 'PT 00123', '5.1234567', '100.7654321'], array_map('strval', $values));
        $this->assertStringNotContainsString('Nama terkini berbeza', $sheet->asXML());
        $this->assertStringNotContainsString('Sejarah peringkat', $sheet->asXML());
    }

    public function test_column_allowlist_rejects_empty_unknown_nested_and_other_department_fields(): void
    {
        $officer = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $this->actingAs($officer);
        $this->get(route('perancang.export', ['choose_columns' => 1]))->assertSessionHasErrors('columns');
        foreach ([['assignee.password'], ['bangunan_building_category'], [['title']], ['title', 'title']] as $columns) {
            $this->get(route('perancang.export', ['columns' => $columns]))->assertSessionHasErrors();
        }
        $this->get(route('perancang.export', ['columns' => 'title']))->assertSessionHasErrors('columns');
        $sheet = $this->sheet($this->get(route('perancang.export', ['columns' => ['title']]))->assertOk()->baseResponse);
        $this->assertCount(1, $sheet->xpath('//*[local-name()="c"]'));
        $this->assertStringContainsString('ref="A1:A1"', $sheet->asXML());
    }

    public function test_long_details_are_preserved_in_continuation_sheet_instead_of_truncated(): void
    {
        $officer = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $application = $this->record('JPBD', 'PKM', 1);
        $full = str_repeat('Butiran panjang 🌳 ', 6000);
        $application->update(['description' => $full]);
        $response = $this->actingAs($officer)->get(route('perancang.export', ['columns' => ['description']]))->assertOk()->baseResponse;
        $path = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $details = simplexml_load_string($zip->getFromName('xl/worksheets/sheet2.xml'));
        $fragments = $details->xpath('//*[local-name()="row"][@r!="1"]/*[local-name()="c"][starts-with(@r,"D")]/*[local-name()="is"]/*[local-name()="t"]');
        $this->assertSame($full, implode('', array_map('strval', $fragments)));
        foreach ($fragments as $fragment) {
            $this->assertLessThanOrEqual(65534, strlen(mb_convert_encoding((string) $fragment, 'UTF-16LE', 'UTF-8')));
        }
        $zip->close();
        $sheet = $this->sheet($response);
        $this->assertStringContainsString('Butiran penuh: helaian Butiran lanjutan', $sheet->asXML());
    }

    private function record(string $department, string $type, int $number, string $district = 'Seberang Perai Tengah'): Application
    {
        $application = Application::create([
            'responsible_department_id' => $department, 'application_type_id' => $type,
            'application_reference' => $type.'/2026/'.str_pad((string) $number, 5, '0', STR_PAD_LEFT),
            'external_reference' => '00123 & café', 'title' => '=HYPERLINK("https://example.test")',
            'submission_date' => '2026-11-20', 'submission_year' => 2026,
            'current_stage' => 'registration', 'current_status' => 'submitted', 'priority' => 'normal',
        ]);
        $site = Site::create(['district' => $district, 'mukim' => 'Mukim 6', 'development_address' => "Jalan Ujian\x01", 'boundary_status' => 'needs_review']);
        $application->sites()->attach($site);
        if ($type === 'PKM') {
            $application->pkm()->create(['permission_category' => $number === 1 ? 'Pembangunan Baharu' : 'Pindaan', 'permission_type' => 'Kebenaran Merancang Penuh', 'proposed_land_use' => 'Perumahan', 'existing_land_use' => 'Pertanian']);
        }

        return $application;
    }

    private function sheet(BinaryFileResponse $response): \SimpleXMLElement
    {
        $path = $response->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml'] as $part) {
                $this->assertNotFalse(simplexml_load_string($zip->getFromName($part)));
            }
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            $this->assertNotFalse($sheet);

            return $sheet;
        } finally {
            unlink($path);
        }
    }
}
