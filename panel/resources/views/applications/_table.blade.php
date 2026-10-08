@if ($applications->isEmpty())
    <p class="muted">No application yet.</p>
@else
<table>
    <thead><tr><th>Application</th><th>Hostnames</th><th>PHP</th><th>Live release</th><th>Branch</th></tr></thead>
    <tbody>
    @foreach ($applications as $app)
        <tr>
            <td><a href="{{ route('applications.show', $app) }}">{{ $app->slug }}</a> <span class="muted">{{ $app->type }}</span></td>
            <td>{{ $app->hostnames->pluck('hostname')->implode(', ') }}</td>
            <td>{{ $app->php_version }}</td>
            <td>{{ $app->current_release ?? '—' }}</td>
            <td class="mono">{{ $app->repository_branch }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif
