<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Osc\AgendaItem;
use App\Models\Osc\AgendaVersion;
use App\Models\Osc\Meeting;
use App\Models\User;
use Illuminate\Support\Collection;

final class PublishedAgenda
{
    public function versions(Meeting $meeting, User $actor): Collection
    {
        abort_unless(OscAccess::canManage($actor), 403);

        return $meeting->versions()->reorder()->latest('version')->select(['id', 'version', 'published_at'])
            ->selectRaw("COALESCE(evidence_manifest -> 'schema_version' = '1'::jsonb, false) AS readable")
            ->get()->map(fn (AgendaVersion $version): array => [
                'publication_id' => $version->id,
                'version' => $version->version,
                'published_at' => $version->published_at->toISOString(),
                'readable' => (bool) $version->readable,
            ]);
    }

    /** @return array{AgendaVersion, list<string>} */
    public function open(Meeting $meeting, int $number, User $actor): array
    {
        [$version, $completeAccess] = $this->publication($meeting, $number, $actor);
        $entries = collect($version->items);
        $itemQuery = $meeting->items()->reorder();
        if (! $completeAccess) {
            $entries = $entries->where('presenter_id', $actor->id);
            $itemQuery->where('presenter_id', $actor->id);
        }

        $visible = $itemQuery->whereIn('id', $entries->pluck('id'))->pluck('id');
        abort_if($visible->isEmpty(), 404);
        $this->requireManifest($version);

        return [$version, $visible->all()];
    }

    /** @return array{AgendaVersion, AgendaItem, array<string, mixed>} */
    public function item(Meeting $meeting, int $number, string $id, User $actor): array
    {
        [$version, $completeAccess] = $this->publication($meeting, $number, $actor);
        $entry = collect($version->items)->firstWhere('id', $id);
        abort_unless($entry !== null && ($completeAccess || $entry['presenter_id'] === $actor->id), 404);

        $item = $meeting->items()->reorder()->when(! $completeAccess, fn ($query) => $query->where('presenter_id', $actor->id))->find($id);
        abort_if($item === null, 404);
        $this->requireManifest($version);
        $evidence = $version->evidence_manifest['items'][$id] ?? null;
        abort_unless(is_array($evidence), 409, 'Bahan agenda yang diterbitkan tidak lengkap.');

        return [$version, $item, $evidence];
    }

    /** @return array{AgendaVersion, bool} */
    private function publication(Meeting $meeting, int $number, User $actor): array
    {
        $completeAccess = OscAccess::canManage($actor) || OscAccess::isMember($actor, $meeting);
        abort_unless($completeAccess || $meeting->items()->where('presenter_id', $actor->id)->exists(), 403);

        return [$meeting->versions()->where('version', $number)->firstOrFail(), $completeAccess];
    }

    public function canReadMeeting(Meeting $meeting, User $actor): bool
    {
        return OscAccess::canManage($actor) || OscAccess::isMember($actor, $meeting)
            || $meeting->items()->where('presenter_id', $actor->id)->exists();
    }

    private function requireManifest(AgendaVersion $version): void
    {
        abort_unless(($version->evidence_manifest['schema_version'] ?? null) === 1, 409, 'Terbitkan semula agenda untuk menyediakan versi bahan NADI.');
    }
}
