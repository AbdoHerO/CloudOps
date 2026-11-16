@extends('layouts.app')
@section('title', 'MCP token')
@section('crumbs', 'Settings')
@section('content')
<x-page-head title="MCP token ready" subtitle="Shown only now. Copy the prompt and give it to your AI agent." />

<div class="mx-auto grid max-w-3xl gap-5">
    <x-alert tone="warn" title="This is the only time the token is shown.">
        It gives {{ $token->scope === 'full' ? 'full control of this panel' : 'read access to this panel' }} as your account. Give it only to an agent you trust, never paste it in a public place, and revoke it in Settings → MCP access when it is no longer needed.
    </x-alert>

    <div class="card">
        <div class="card-head"><h2>Prompt for the agent</h2><button type="button" class="btn btn-primary btn-sm" data-copy-from="#mcp-prompt"><x-icon name="copy" :size="14" /> Copy the prompt</button></div>
        <div class="card-pad"><pre id="mcp-prompt" class="code-block mono max-h-[32rem] overflow-auto whitespace-pre-wrap text-[12px]">{{ $prompt }}</pre></div>
    </div>

    <div class="card">
        <div class="card-head"><h2>Token only</h2><button type="button" class="btn btn-secondary btn-sm" data-copy-from="#mcp-token"><x-icon name="copy" :size="14" /> Copy</button></div>
        <div class="card-pad grid gap-2 text-[13px] soft">
            <pre id="mcp-token" class="mono overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-surface-2 p-4 text-[13px] text-ink">{{ $plain }}</pre>
            <p>"{{ $token->name }}" · {{ \App\Models\McpToken::SCOPES[$token->scope] }} · {{ $token->expires_at ? 'expires '.$token->expires_at->toDayDateTimeString().' UTC' : 'no expiry' }} · endpoint <span class="mono">{{ $endpoint }}</span></p>
        </div>
    </div>

    <a class="btn btn-secondary w-fit" href="{{ route('mcp.index') }}"><x-icon name="arrow-left" :size="16" /> Back to MCP access</a>
</div>
@endsection
