{{-- Guided start (ADR-414): AMIRA's scripted questions, rendered by amira-intake.js. Hidden until started. --}}
@php($intakeDraft = null)
@if ($draft?->exists && $draft->application_type_id !== null && in_array($draft->application_type_id, \App\Models\BangunanApplication::TYPES, true))
    @php($intakeDraft = ['id' => $draft->id, 'type' => $draft->application_type_id,
        'answers' => array_filter($draft->only(['work_type', 'building_category', 'storeys', 'floor_area']), fn ($value) => $value !== null),
        'offer' => $draft->work_type === null || $draft->building_category === null || $draft->storeys === null])
@endif
<script type="application/json" id="amira-intake-script">@json(app(\App\Services\Intake\IntakeScript::class)->forView())</script>
<section class="amira-intake" data-amira-intake @if ($intakeDraft) data-intake-draft="{{ json_encode($intakeDraft) }}" @endif aria-live="polite" hidden></section>
