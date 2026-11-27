<?php

namespace Tests\Feature\Perancang;

use App\Enums\Perancang\AmendmentScope;
use App\Models\Application;
use App\Models\User;
use App\Services\ApplicationExportColumns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-004: Pindaan KM records whether it is keseluruhan, tambahan or sebahagian. */
class PkmAmendmentScopeTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->actingAs(User::query()->firstOrFail());
    }

    public function test_an_amendment_records_its_scope(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'permission_type' => 'Pindaan Kebenaran Merancang',
            'amendment_scope' => 'tambahan',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $pkm = Application::query()->firstOrFail()->pkm;
        $this->assertSame(AmendmentScope::Tambahan, $pkm->amendment_scope);
        $this->assertSame('Pindaan Tambahan (KM telah dibangunkan, tambahan pembangunan)', $pkm->amendment_scope->label());
    }

    public function test_pindaan_pelan_category_also_needs_a_scope(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'permission_category' => 'Pindaan Pelan',
        ]))->assertSessionHasErrors('pkm.amendment_scope');

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_an_amendment_without_a_scope_is_rejected(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'permission_type' => 'Pindaan Kebenaran Merancang',
        ]))->assertSessionHasErrors('pkm.amendment_scope');
    }

    public function test_an_unknown_scope_is_rejected(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'permission_type' => 'Pindaan Kebenaran Merancang',
            'amendment_scope' => 'separuh',
        ]))->assertSessionHasErrors('pkm.amendment_scope');
    }

    public function test_a_new_development_cannot_carry_an_amendment_scope(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'amendment_scope' => 'keseluruhan',
        ]))->assertSessionHasErrors('pkm.amendment_scope');
    }

    public function test_the_scope_is_shown_on_the_record_and_offered_in_the_export(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'permission_type' => 'Pindaan Kebenaran Merancang',
            'amendment_scope' => 'sebahagian',
        ]));
        $application = Application::query()->firstOrFail();

        $this->get(route('perancang.show', $application))
            ->assertOk()
            ->assertSee('Skop pindaan')
            ->assertSee('Pindaan Sebahagian (KM belum dibangunkan, hanya sebahagian pembangunan berubah)');

        $this->get(route('perancang.create'))->assertOk()->assertSee('name="pkm[amendment_scope]"', false);

        $columns = app(ApplicationExportColumns::class);
        $column = collect($columns->columns('perancang'))->firstWhere('path', 'pkm.amendment_scope');
        $this->assertNotNull($column);
        $this->assertSame(['Pindaan Sebahagian (KM belum dibangunkan, hanya sebahagian pembangunan berubah)'],
            $columns->values($application->load('pkm'), [$column]));
    }
}
