@if ($deployments->isEmpty())
    <p class="muted">No deployment yet.</p>
@else
<table>
    <thead><tr><th>#</th>@if ($withApplication ?? false)<th>Application</th>@endif<th>Status</th><th>Trigger</th><th>Ref</th><th>Commit</th><th>Release</th><th>Started</th></tr></thead>
    <tbody>
    @foreach ($deployments as $d)
        <tr>
            <td><a href="{{ route('deployments.show', $d) }}">{{ $d->id }}</a></td>
            @if ($withApplication ?? false)<td>{{ $d->application?->slug }}</td>@endif
            <td><span @class(['pill', 'good' => $d->status === 'successful', 'bad' => in_array($d->status, ['failed', 'rolled_back'], true), 'wait' => in_array($d->status, ['pending', 'running'], true)])>{{ $d->status }}</span></td>
            <td>{{ $d->trigger }}</td>
            <td class="mono">{{ $d->ref }}</td>
            <td class="mono">{{ $d->commit ? substr($d->commit, 0, 10) : '—' }}</td>
            <td class="mono">{{ $d->release ?? '—' }}</td>
            <td class="muted">{{ $d->started_at?->format('Y-m-d H:i:s') ?? 'queued' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif
