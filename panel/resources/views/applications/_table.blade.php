@if ($applications->isEmpty())
    <p class="muted">No application yet.</p>
@else
<table>
    <thead><tr><th>Application</th><th>Health</th><th>Hostnames</th><th>PHP</th><th>Live release</th><th>Branch</th></tr></thead>
    <tbody>
    @foreach ($applications as $app)
        <tr>
            <td><a href="{{ route('applications.show', $app) }}">{{ $app->slug }}</a> <span class="muted">{{ $app->type }}</span></td>
            @php($h = $app->relationLoaded('healthChecks') ? $app->healthChecks->first() : null)
            <td>@if ($h)<span @class(['pill', 'good' => $h->healthy, 'bad' => ! $h->healthy]) title="{{ $h->detail }}">{{ $h->healthy ? 'healthy' : 'unhealthy' }}</span>@else<span class="muted">—</span>@endif</td>
            <td>{{ $app->hostnames->pluck('hostname')->implode(', ') }}</td>
            <td>{{ $app->php_version }}</td>
            <td>{{ $app->current_release ?? '—' }}</td>
            <td class="mono">{{ $app->repository_branch }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif
