@extends('layouts.app')
@section('title', 'MCP access')
@section('crumbs', 'Settings')
@section('content')
<x-page-head title="Settings" subtitle="Server-wide settings, for administrators." />

<nav class="segmented mb-4" aria-label="Settings">
    <a href="{{ route('storage.show') }}"><x-icon name="cloud" :size="14" /> Backup storage</a>
    <a href="{{ route('kept.index') }}"><x-icon name="archive" :size="14" /> Kept backups</a>
    <a href="{{ route('mcp.index') }}" aria-current="page"><x-icon name="sparkles" :size="14" /> MCP access</a>
</nav>

<x-alert tone="info" class="mb-5" title="Let an AI agent run this panel for you.">
    An MCP token lets an AI agent (Claude Code, Claude Desktop, Cursor, any MCP client) do through <span class="mono">{{ $endpoint }}</span> everything you can do in this panel: create and deploy websites, edit their settings and files, manage domains, HTTPS, databases and backups. It acts as <strong>your account</strong>, with your permissions and the same checks and confirmations as the buttons. {{ $toolCount }} tools ({{ $readCount }} of them only read). Every call is in the audit log.
</x-alert>

@if ($behindAccess)
    <x-alert tone="warn" class="mb-5" title="This panel is behind Cloudflare Access.">
        An AI agent cannot sign in to Cloudflare Access. In Cloudflare Zero Trust, either add an application for <span class="mono">{{ parse_url($endpoint, PHP_URL_HOST) }}/mcp</span> with a <strong>Bypass</strong> policy (the MCP token stays required), or create a <strong>service token</strong>, allow it with a <em>Service Auth</em> policy on the panel's application, and give the agent its two headers (<span class="mono">CF-Access-Client-Id</span>, <span class="mono">CF-Access-Client-Secret</span>) besides the MCP token.
    </x-alert>
@endif

<div class="grid gap-5 lg:grid-cols-[1fr_380px]">
    <section class="card">
        <div class="card-head"><div><h2>Tokens</h2><p class="mt-1 text-[13px] soft">A token is shown once, when it is made. Revoke it as soon as an agent no longer needs it.</p></div></div>
        @if ($tokens->isEmpty())
            <div class="card-pad text-[13px] muted">No MCP token yet.</div>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Name</th><th>Access</th><th>Made by</th><th>Last used</th><th>Expires</th><th class="w-10"></th></tr></thead>
                    <tbody>
                        @foreach ($tokens as $t)
                            @php $state = $t->status(); @endphp
                            <tr>
                                <td><div class="font-medium">{{ $t->name }}</div><div class="mono text-xs muted">{{ $t->prefix }}…</div></td>
                                <td>
                                    <x-badge :tone="$t->scope === 'full' ? 'brand' : 'plain'">{{ \App\Models\McpToken::SCOPES[$t->scope] ?? $t->scope }}</x-badge>
                                    @if ($state !== 'active')<x-badge tone="bad">{{ ucfirst($state) }}</x-badge>@endif
                                </td>
                                <td class="text-[13px]">{{ $t->user?->email ?? '—' }}</td>
                                <td class="text-[13px]">{{ $t->last_used_at ? $t->last_used_at->diffForHumans().' · '.$t->calls.' calls' : 'never' }}@if ($t->last_used_ip)<div class="mono text-xs muted">{{ $t->last_used_ip }}</div>@endif</td>
                                <td class="text-[13px]">{{ $t->expires_at?->toDateString() ?? 'never' }}</td>
                                <td>
                                    @if ($state === 'active')
                                        <form method="POST" action="{{ route('mcp.destroy', $t) }}" data-confirm="The agents using it lose access at once." data-confirm-title="Revoke the token &quot;{{ $t->name }}&quot;?" data-confirm-label="Revoke" data-confirm-danger>
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="trash-2" :size="14" /> Revoke</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="card">
        <div class="card-head"><h2>New token</h2></div>
        <form method="POST" action="{{ route('mcp.store') }}" class="card-pad grid gap-3" autocomplete="off">
            @csrf
            <div class="field">
                <label class="label" for="mcp-name">Name</label>
                <input class="input" id="mcp-name" name="name" value="{{ old('name', 'Claude') }}" required maxlength="80" placeholder="Claude Code on my laptop">
                <span class="help">Which agent or computer uses it.</span>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div class="field">
                    <label class="label" for="mcp-scope">Access</label>
                    <select class="select" id="mcp-scope" name="scope">
                        @foreach (\App\Models\McpToken::SCOPES as $key => $label)<option value="{{ $key }}" @selected($key === old('scope', 'full'))>{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="field">
                    <label class="label" for="mcp-days">Expires</label>
                    <select class="select" id="mcp-days" name="days">
                        @foreach ([0 => 'Never', 7 => 'In 7 days', 30 => 'In 30 days', 90 => 'In 90 days', 365 => 'In a year'] as $d => $label)<option value="{{ $d }}" @selected((string) $d === (string) old('days', '90'))>{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary"><x-icon name="key-round" :size="16" /> Create the token</button>
            <p class="text-xs muted"><strong>Full access</strong> can change and delete anything your account can. <strong>Read only</strong> can only look.</p>
        </form>
    </section>
</div>

<section class="card mt-5">
    <div class="card-head"><div><h2>The prompt for the agent</h2><p class="mt-1 text-[13px] soft">Shown with its token when you create one. Here without the token, for reference.</p></div></div>
    <div class="card-pad"><pre class="code-block mono max-h-96 overflow-auto whitespace-pre-wrap text-[12px]">{{ $template }}</pre></div>
</section>
@endsection
