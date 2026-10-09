{{-- Back / Continue of a wizard step (shown only once the wizard script runs; without it every step is on the page). --}}
<div class="card-foot wizard-only">
    @if (empty($first))
        <button type="button" class="btn btn-ghost" data-wizard-back><x-icon name="arrow-left" :size="16" /> Back</button>
    @else
        <a class="btn btn-ghost" href="{{ route('applications.index') }}">Cancel</a>
    @endif
    <button type="button" class="btn btn-primary" data-wizard-next>Continue <x-icon name="arrow-right" :size="16" /></button>
</div>
