<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PkmListPreferencesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->actingAs(User::query()->firstOrFail());
    }

    private function record(int $n, string $landUse = 'Perumahan'): Application
    {
        $app = Application::query()->create(['application_type_id' => 'PKM', 'application_reference' => sprintf('PKM/2026/%05d', $n),
            'base_file_reference' => sprintf('MBSP/70/39-24/%02d', $n), 'title' => 'Cadangan '.$n,
            'submission_year' => 2026, 'submission_date' => '2026-11-27', 'responsible_department_id' => 'JPBD',
            'current_stage' => 'registration', 'current_status' => 'submitted']);
        $app->forceFill(['base_file_reference' => sprintf('MBSP/70/39-24/%02d', $n)])->save();
        DB::table('perancang.app_pkm_applications')->insert(['application_id' => $app->id, 'proposed_land_use' => $landUse, 'permission_category' => 'Baharu', 'permission_type' => 'Pembangunan', 'existing_land_use' => 'Pertanian']);

        return $app;
    }

    public function test_sorting_applies_before_pagination_and_preserves_filters(): void
    {
        for ($n = 17; $n >= 1; $n--) {
            $this->record($n);
        }
        $response = $this->get(route('perancang.index', ['sort' => 'reference', 'direction' => 'asc', 'category' => 'Baharu']))->assertOk();
        $rows = $response->viewData('applications');
        $this->assertSame('MBSP/70/39-24/01', $rows->first()->base_file_reference);
        $this->assertSame('MBSP/70/39-24/15', $rows->last()->base_file_reference);
        $this->assertStringContainsString('sort=reference', $rows->nextPageUrl());
        $this->assertStringContainsString('category=Baharu', $rows->nextPageUrl());
        $page2 = $this->get(route('perancang.index', ['sort' => 'reference', 'direction' => 'asc', 'category' => 'Baharu', 'page' => 2]))->assertOk();
        $this->assertSame('MBSP/70/39-24/16', $page2->viewData('applications')->first()->base_file_reference);
        $response->assertSee('data-resizable-table="pkm-applications"', false)->assertSee('Susun mengikut')->assertSee('Set semula lebar');
    }

    public function test_relation_sorts_use_the_land_use_and_primary_site_actually_displayed(): void
    {
        $first = $this->record(1, 'Zon industri');
        $second = $this->record(2, 'Agrikultur');
        foreach ([[$first, 'Mukim 2'], [$second, 'Mukim 1']] as [$app, $mukim]) {
            $site = Site::query()->create(['development_address' => 'Tapak', 'district' => 'Seberang Perai Tengah', 'mukim' => $mukim, 'state' => 'Pulau Pinang']);
            $app->sites()->attach($site->id, ['is_primary' => true]);
        }
        $other = Site::query()->create(['development_address' => 'Tambahan', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 0', 'state' => 'Pulau Pinang']);
        $first->sites()->attach($other->id, ['is_primary' => false]);
        foreach (['land_use', 'location'] as $sort) {
            $response = $this->get(route('perancang.index', ['sort' => $sort, 'direction' => 'asc']))->assertOk();
            $this->assertSame($second->id, $response->viewData('applications')->first()->id);
            $this->assertSame('Mukim 2', $response->viewData('applications')->last()->sites->first()->mukim);
        }
    }

    public function test_unrecognised_sort_input_falls_back_without_becoming_sql(): void
    {
        $this->record(1);
        $second = $this->record(2);
        $response = $this->get(route('perancang.index', ['sort' => 'id;select pg_sleep(1)', 'direction' => 'desc nulls first']))->assertOk();
        $this->assertSame('submitted', $response->viewData('selectedSort'));
        $this->assertSame('desc', $response->viewData('selectedDirection'));
        $this->assertSame($second->id, $response->viewData('applications')->first()->id);
        foreach (['title', 'stage', 'status', 'submitted'] as $sort) {
            $this->get(route('perancang.index', ['sort' => $sort, 'direction' => 'asc']))->assertOk();
        }
    }
}
