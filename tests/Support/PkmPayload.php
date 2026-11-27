<?php

declare(strict_types=1);

namespace Tests\Support;

/** A valid officer PKM registration payload (mirrors PkmRegistrationTest). */
trait PkmPayload
{
    private function pkmPayload(array $pkm = [], array $extra = []): array
    {
        $payload = [
                'application_title' => 'Cadangan Perumahan Bersepadu',
                'application_description' => 'Cadangan 120 unit kediaman berserta kemudahan.',
                'external_reference' => 'OSC/2026/0142',
                'submission_date' => '2026-07-14',
                'priority' => 'normal',
                'applicant' => [
                    'party_type' => 'organisation',
                    'name' => 'Pemaju Seberang Sdn. Bhd.',
                    'registration_number' => '202601234567',
                    'email' => 'projek@example.test',
                    'phone' => '04-555 0123',
                    'address' => 'Perai, Pulau Pinang',
                ],
                'consultant' => [
                    'party_type' => 'organisation',
                    'role' => 'town_planner',
                    'name' => 'Rancang Utara PLT',
                    'registration_number' => 'LPBM-999',
                    'email' => 'planner@example.test',
                    'phone' => '04-555 0456',
                ],
                'site' => [
                    'development_address' => 'Lot 101 dan Lot 102, Mukim 6',
                    'district' => 'Seberang Perai Tengah',
                    'mukim' => 'Mukim 6',
                    'state' => 'Pulau Pinang',
                    'site_area' => '4.2500',
                    'site_area_unit' => 'hectare',
                ],
                'lots' => [
                    [
                        'lot_number' => 'Lot 101',
                        'lot_type' => 'Lot',
                        'section' => null,
                        'land_area' => '2.1000',
                        'land_area_unit' => 'hectare',
                    ],
                    [
                        'lot_number' => 'Lot 102',
                        'lot_type' => 'Lot',
                        'section' => null,
                        'land_area' => '2.1500',
                        'land_area_unit' => 'hectare',
                    ],
                ],
                'pkm' => [
                    'permission_category' => 'Pembangunan Baharu',
                    'permission_type' => 'Kebenaran Merancang Penuh',
                    'existing_land_use' => 'Pertanian',
                    'proposed_land_use' => 'Perumahan',
                    'density' => '28.24',
                    'plot_ratio' => '1.250',
                    'number_of_units' => 120,
                    'number_of_storeys' => 3,
                    'building_height' => '12.50',
                    'planning_standards' => 'Tertakluk kepada semakan teknikal.',
                ],
                'components' => [
                    [
                        'name' => 'Rumah Teres Dua Tingkat',
                        'category' => 'Kediaman',
                        'number_of_units' => 120,
                        'floor_area' => '18200.00',
                    ],
                ],
        ];
        $payload['pkm'] = [...$payload['pkm'], ...$pkm];

        return [...$payload, ...$extra];
    }

    /** Stand-in for OSC activation (ADR-433) where a test only needs the PKM past Pra-rundingan. */
    private function markActivatedByOsc(\App\Models\Application $application): \App\Models\Application
    {
        $application->forceFill(['current_stage' => \App\Enums\ApplicationStage::Registration, 'activated_at' => now()])->save();

        return $application->fresh();
    }
}
