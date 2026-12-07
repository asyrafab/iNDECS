<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Gis\GisLayer;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaItemPaper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AgendaEvidence
{
    public function __construct(private readonly MeetingMapService $map) {}

    /**
     * Publication calls this with its item rows locked. A shared lock on the layers serialises
     * snapshot promotion with the write of the publication's retention references.
     *
     * @param  Collection<int, AgendaItem>  $items
     * @return array{schema_version: int, layers: list<array<string, mixed>>, items: array<string, array<string, mixed>>}
     */
    public function capture(Collection $items, bool $publishing = false): array
    {
        $layers = GisLayer::query()->where('is_active', true)->where('kind', 'reference')
            ->whereNotNull('active_snapshot_id')->orderBy('id')
            ->when($publishing, fn ($query) => $query->sharedLock())->get();
        $manifest = [
            'schema_version' => 1,
            'layers' => $layers->map(fn (GisLayer $layer): array => [
                'id' => $layer->id,
                'snapshot_id' => $layer->active_snapshot_id,
                'label' => $layer->label,
                'sort_order' => $layer->sort_order,
                'properties' => array_values(config('gis.layers.'.$layer->id.'.properties', [])),
            ])->all(),
            'items' => [],
        ];
        $lotLayer = $layers->firstWhere('id', 'lots');
        $itemIds = $items->pluck('id');
        $papers = AgendaItemPaper::query()->select(['id', 'agenda_item_id', 'version', 'sha256'])
            ->whereIn('agenda_item_id', $itemIds)->distinct('agenda_item_id')
            ->orderBy('agenda_item_id')->orderByDesc('version')->get()->keyBy('agenda_item_id');
        $plans = DB::table('core.osc_layout_images')->where('owner_type', 'agenda_item')->whereIn('owner_id', $itemIds)
            ->select(['owner_id', 'id', 'row_version', 'sha256', 'mime_type', 'width', 'height'])
            ->selectRaw('ST_AsGeoJSON(corners) AS geojson')->get()->keyBy('owner_id');

        foreach ($items as $item) {
            $paper = $papers->get($item->id);
            $plan = $plans->get($item->id);
            $corners = $plan === null ? null : array_slice(json_decode($plan->geojson, true)['coordinates'][0], 0, 4);
            [$geometry, $source] = $this->map->itemGeometry($item, $lotLayer, $corners);

            $manifest['items'][$item->id] = [
                'paper' => $paper === null ? null : $paper->only(['id', 'version', 'sha256']),
                'plan' => $plan === null ? null : [
                    'id' => $plan->id,
                    'revision' => $plan->row_version,
                    'sha256' => $plan->sha256,
                    'mime_type' => $plan->mime_type,
                    'width' => $plan->width,
                    'height' => $plan->height,
                    'corners' => $corners,
                ],
                'map' => ['geometry' => $geometry, 'source' => $source],
            ];
        }

        return $manifest;
    }

    /** @param array<string, mixed> $manifest */
    public function fingerprint(array $manifest): string
    {
        return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
    }
}
