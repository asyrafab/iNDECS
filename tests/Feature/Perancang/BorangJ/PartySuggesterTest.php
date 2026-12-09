<?php

namespace Tests\Feature\Perancang\BorangJ;

use App\Services\Perancang\BorangJ\PartySuggester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PartySuggesterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        DB::table('core.departments')->insertOrIgnore(['id' => 'JPP', 'name' => 'Jabatan Perkhidmatan Perbandaran', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_suggests_agencies_departments_and_developer(): void
    {
        $text = 'semua syarat dan ulasan daripada JKR, TNB, Jabatan Kejuruteraan dan Jabatan Perkhidmatan Perbandaran dipatuhi ... menjelaskan bayaran caj';

        $this->assertSame([
            ['party_type' => 'agency', 'party_code' => 'JKR'],
            ['party_type' => 'agency', 'party_code' => 'TNB'],
            ['party_type' => 'department', 'party_code' => 'JKEJ'],
            ['party_type' => 'department', 'party_code' => 'JPP'],
            ['party_type' => 'pemaju', 'party_code' => 'PEMAJU'],
        ], (new PartySuggester)->suggest($text));
    }

    public function test_does_not_match_inside_words(): void
    {
        $this->assertSame([], (new PartySuggester)->suggest('PTDX'));
    }

    public function test_certifier_is_never_suggested(): void
    {
        $this->assertSame([], (new PartySuggester)->suggest('Jabatan Perancang Bandar'));
    }
}
