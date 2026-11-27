@php
    $relatedRoute = \App\Services\Osc\FileDossierGroupingService::routeFor($related);
    $canOpenRelated = auth()->check() && auth()->user()->canAccessApplication($related);
@endphp
@if ($relatedRoute && $canOpenRelated)
    <x-application-reference :application="$related" :url="route($relatedRoute, $related)" />
@else
    <x-application-reference :application="$related" />
@endif
