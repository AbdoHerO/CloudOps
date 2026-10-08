{{-- Deployments. Optional: $withApplication (a column for the application); $retained and
     $current, on an application's page (the agent's retained releases and the live one: a
     rollback button per row). --}}
@if ($deployments->isEmpty())
    <p class="muted">No deployment yet.</p>
@else
<table>
    <thead><tr><th>#</th>@if ($withApplication ?? false)<th>Application</th>@endif<th>Status</th><th>Trigger</th><th>By</th><th>Ref</th><th>Commit</th><th>Release</th><th>Started</th><th>Finished</th><th>Duration</th>@isset($retained)<th></th>@endisset</tr></thead>
    <tbody>
    @foreach ($deployments as $d)
        <tr>
            <td><a href="{{ route('deployments.show', $d) }}">{{ $d->id }}</a></td>
            @if ($withApplication ?? false)<td>{{ $d->application?->label() }}</td>@endif
            <td><span @class(['pill', 'good' => $d->status === 'successful', 'bad' => in_array($d->status, ['failed', 'rolled_back'], true), 'wait' => in_array($d->status, ['pending', 'running'], true)])>{{ $d->status }}</span>
                @if ($d->error_step)<span class="muted">at {{ $d->error_step }}</span>@endif</td>
            <td>{{ $d->trigger }}</td>
            <td class="muted">{{ $d->requested_by }}</td>
            <td class="mono">{{ $d->ref }}</td>
            <td class="mono">{{ $d->commit ? substr($d->commit, 0, 10) : '—' }}</td>
            <td class="mono">{{ $d->release ?? '—' }}</td>
            <td class="muted">{{ $d->started_at?->format('Y-m-d H:i:s') ?? 'queued' }}</td>
            <td class="muted">{{ $d->finished_at?->format('H:i:s') ?? '—' }}</td>
            <td class="muted">{{ $d->duration() ?? '—' }}</td>
            @isset($retained)
                <td>
                    @if ($d->release && $d->status === 'successful' && $d->release !== $current && in_array($d->release, $retained, true))
                        <form method="POST" action="{{ route('deployments.revert', $application) }}" class="inline">
                            @csrf
                            <input type="hidden" name="release" value="{{ $d->release }}">
                            <button type="submit" class="small secondary">Roll back to this</button>
                        </form>
                    @elseif ($d->release && $d->release === $current)
                        <span class="pill good">live</span>
                    @endif
                </td>
            @endisset
        </tr>
    @endforeach
    </tbody>
</table>
@endif
