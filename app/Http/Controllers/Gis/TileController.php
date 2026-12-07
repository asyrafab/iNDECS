<?php

declare(strict_types=1);

namespace App\Http\Controllers\Gis;

use App\Http\Controllers\Controller;
use App\Models\Gis\GisLayer;
use App\Services\Gis\VectorTileService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TileController extends Controller
{
    /** Large reference layers start at zoom 12 to avoid whole-cadastre queries at overview scale. */
    public const MIN_ZOOM = VectorTileService::MIN_ZOOM;

    public const MIN_ELECTORAL_ZOOM = VectorTileService::MIN_ELECTORAL_ZOOM;

    public const MAX_ZOOM = VectorTileService::MAX_ZOOM;

    public function show(Request $request, GisLayer $layer, int $z, int $x, int $y, VectorTileService $tiles): Response
    {
        abort_unless($request->user()?->canUseGisTiles(), 403);
        // The small electoral collections are safe at the regional overview zoom; cadastral limits stay unchanged.
        abort_unless(
            $layer->is_active && $layer->kind === 'reference' && $layer->active_snapshot_id !== null
                && VectorTileService::supportsCoordinates($layer->id, $z, $x, $y),
            404,
        );

        $response = new Response($tiles->tile($layer, $z, $x, $y), 200, [
            'Content-Type' => 'application/vnd.mapbox-vector-tile',
            'Cache-Control' => 'private, max-age=86400',
        ]);
        $etag = $layer->id === 'lots'
            ? $layer->active_snapshot_id.'-v2'
            : (string) $layer->active_snapshot_id;
        $response->setEtag($etag);
        $response->isNotModified($request);

        return $response;
    }
}
