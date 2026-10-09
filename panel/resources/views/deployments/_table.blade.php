{{-- Deployments. Optional: $withApplication (a column for the website); $compact (fewer columns);
     $retained and $current, on a website's page (the retained releases and the live one: a
     rollback button per row). --}}
@if ($deployments->isEmpty())
    <x-empty icon="rocket" title="No deployment yet">Deployments appear here with their status, source and duration.</x-empty>
@else
<div class="table-wrap">
    <table class="table">
        <thead><tr>
            <th>Deployment</th>
            @if ($withApplication ?? false)<th>Website</th>@endif
            <th>Status</th>
            @unless ($compact ?? false)<th>Source</th><th>Release</th>@endunless
            <th>Started</th><th>Duration</th>
            @isset($retained)<th></th>@endisset
        </tr></thead>
        <tbody>
        @foreach ($deployments as $d)
            <tr>
                <td>
                    <a href="{{ route('deployments.show', $d) }}" class="font-medium">#{{ $d->id }}</a>
                    <div class="text-xs muted">{{ ['manual' => 'Manual', 'webhook' => 'Git push', 'revert' => 'Rollback'][$d->trigger] ?? ucfirst($d->trigger) }} · {{ $d->actorLabel() }}</div>
                </td>
                @if ($withApplication ?? false)<td>{{ $d->application?->label() }}</td>@endif
                <td>
                    <x-status :value="$d->status" />
                    @if ($d->error_step)<div class="mt-1 text-xs muted">at {{ str_replace('_', ' ', $d->error_step) }}</div>@endif
                </td>
                @unless ($compact ?? false)
                    <td><span class="inline-flex items-center gap-1.5"><x-icon name="git-branch" :size="14" class="muted" /><span class="mono">{{ $d->ref }}</span></span>@if ($d->commit)<div class="mono text-xs muted">{{ substr($d->commit, 0, 10) }}</div>@endif</td>
                    <td class="mono text-xs soft">{{ $d->release ?? '—' }}</td>
                @endunless
                <td class="soft" title="{{ $d->started_at?->format('Y-m-d H:i:s') }}">{{ $d->started_at?->diffForHumans() ?? 'Queued' }}</td>
                <td class="soft">{{ $d->duration() ?? '—' }}</td>
                @isset($retained)
                    <td class="text-right">
                        @if ($d->release && $d->status === 'successful' && $d->release !== $current && in_array($d->release, $retained, true))
                            <form method="POST" action="{{ route('deployments.revert', $application) }}"
                                  data-confirm="The website will switch back to release {{ $d->release }} immediately. Nothing is rebuilt and the database is not changed." data-confirm-title="Roll back to this release?" data-confirm-label="Roll back">
                                @csrf
                                <input type="hidden" name="release" value="{{ $d->release }}">
                                <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="rotate-ccw" :size="14" /> Roll back to this</button>
                            </form>
                        @elseif ($d->release && $d->release === $current)
                            <x-badge tone="ok">Live</x-badge>
                        @endif
                    </td>
                @endisset
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
