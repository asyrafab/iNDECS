@props(['application', 'url' => null, 'heading' => false])
<span class="application-reference">
    @if ($url)
        <a class="reference-link" href="{{ $url }}"><span class="sr-only">Rujukan Fail Induk: </span>{{ $application->fileReferenceLabel() }}</a>
    @else
        <span @class(['record-reference' => $heading])><span class="sr-only">Rujukan Fail Induk: </span>{{ $application->fileReferenceLabel() }}</span>
    @endif
    <small class="muted">iNDECS: {{ $application->application_reference }}</small>
</span>
