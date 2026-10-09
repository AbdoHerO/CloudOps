{{-- Websites as a list: name and primary domain, status, health, PHP, last deployment.
     $applications: Application[] with hostnames (healthChecks and deployments when loaded). --}}
@if ($applications->isEmpty())
    <x-empty icon="globe" title="No website yet">
        @can('create-website')
            Create your first website: upload a ZIP of it, or connect a Git repository. CloudOps prepares the server, the database and HTTPS for you.
            <x-slot:action>
                <a class="btn btn-primary" href="{{ route('import.create') }}"><x-icon name="file-up" :size="16" /> Upload a ZIP</a>
                <a class="btn btn-secondary" href="{{ route('applications.create') }}"><x-icon name="git-branch" :size="16" /> From Git</a>
            </x-slot:action>
        @else
            No website is shared with you yet. Ask the owner of the hosting account to add you.
        @endcan
    </x-empty>
@else
<div class="table-wrap">
    <table class="table">
        <thead><tr><th>Website</th><th>Status</th><th>Health</th><th>PHP</th><th>Last deployment</th><th class="w-10"></th></tr></thead>
        <tbody>
        @foreach ($applications as $app)
            @php
                $h = $app->relationLoaded('healthChecks') ? $app->healthChecks->first() : null;
                $last = $app->relationLoaded('deployments') ? $app->deployments->first() : null;
                $primary = $app->primaryHostname();
            @endphp
            <tr>
                <td>
                    <a href="{{ route('applications.show', $app) }}" class="flex items-center gap-3 text-ink hover:text-ink">
                        <span class="grid h-9 w-9 flex-none place-items-center rounded-[10px] bg-brand-soft text-sm font-semibold text-brand">{{ strtoupper(mb_substr($app->label(), 0, 1)) }}</span>
                        <span class="min-w-0">
                            <span class="block truncate font-medium">{{ $app->label() }}</span>
                            <span class="block truncate text-xs muted">{{ $primary ?? $app->slug }}</span>
                        </span>
                    </a>
                </td>
                <td>@if ($app->suspended_at)<x-badge tone="warn">Suspended</x-badge>@else<x-status :value="$app->status" />@endif</td>
                <td>
                    @if ($h)
                        <x-badge :tone="$h->healthy ? 'ok' : 'bad'" title="{{ $h->detail }}">{{ $h->healthy ? 'Healthy' : 'Unhealthy' }}</x-badge>
                    @else
                        <span class="muted">—</span>
                    @endif
                </td>
                <td class="soft">{{ $app->php_version }}</td>
                <td class="soft">
                    @if ($last)
                        <span class="inline-flex items-center gap-2 whitespace-nowrap"><x-status :value="$last->status" /> <span class="text-xs muted">{{ $last->created_at?->diffForHumans(short: true) }}</span></span>
                    @else
                        <span class="muted">Never</span>
                    @endif
                </td>
                <td><a href="{{ route('applications.show', $app) }}" class="btn btn-ghost btn-sm btn-icon" aria-label="Open {{ $app->label() }}"><x-icon name="chevron-right" :size="16" /></a></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
