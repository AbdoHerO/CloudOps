{{-- The state of a Next.js website's process (app.runtime.status), as a badge. --}}
@php
    $state = $runtime['state'] ?? null;
    $live = collect($runtime['slots'] ?? [])->firstWhere('slot', $runtime['active_slot'] ?? '');
@endphp
@if ($state === 'running')
    <x-badge tone="ok">Running</x-badge>
    @if ($live)
        <span class="ml-1 text-[13px] soft">{{ round(($live['memory_bytes'] ?? 0) / 1048576) }} MB used{{ ($live['restarts'] ?? 0) > 0 ? ', restarted '.$live['restarts'].'× after crashes' : '' }}</span>
    @endif
@elseif ($state === 'suspended')
    <x-badge tone="warn">Suspended</x-badge>
@elseif ($state === 'not_deployed')
    <x-badge>Not deployed yet</x-badge>
@elseif ($state === 'stopped')
    <x-badge tone="bad">Stopped</x-badge> <span class="ml-1 text-[13px] soft">see Logs → Node.js</span>
@else
    <span class="muted">unknown</span>
@endif
