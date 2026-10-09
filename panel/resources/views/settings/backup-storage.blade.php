@extends('layouts.app')
@section('title', 'Backup storage')
@section('crumbs', 'Settings')
@section('content')
@php
    [$stateLabel, $stateTone] = \App\Models\BackupStorage::STATES[$state];
    $configured = $storage->isConfigured();
    $gb = fn (?int $b): string => $b === null ? '—' : ($b >= 1e9 ? sprintf('%.2f GB', $b / 1e9) : sprintf('%.1f MB', $b / 1e6));
    $usedPct = $storage->usage_bytes !== null ? (int) min(100, round($storage->usage_bytes / (\App\Models\BackupStorage::FREE_STORAGE_GB * 1e9) * 100)) : 0;
    $thisMonth = $storage->ops_month === now()->format('Y-m');
@endphp
<x-page-head title="Settings" subtitle="Server-wide settings, for administrators." />

<nav class="segmented mb-4" aria-label="Settings">
    <a href="{{ route('storage.show') }}" aria-current="page"><x-icon name="cloud" :size="14" /> Backup storage</a>
</nav>

@foreach ($warnings as $w)
    <x-alert tone="warn" class="mb-4" title="Usage warning">{{ $w }} Nothing is deleted to stay within a free allowance; lower the retention or add storage if needed.</x-alert>
@endforeach
@if ($storage->last_error)
    <x-alert tone="bad" class="mb-4" title="The last off-server copy failed">{{ $storage->last_error }} The local backups are not affected.</x-alert>
@endif

<div class="grid gap-5 lg:grid-cols-3">
    <div class="grid content-start gap-5 lg:col-span-2">
        <div class="card">
            <div class="card-head">
                <div><h2>Off-server backups · Cloudflare R2</h2><p class="mt-1 text-[13px] soft">Every backup is encrypted on this server, then copied to your private R2 bucket. If this server is lost, your websites can be restored from there.</p></div>
                <x-badge :tone="$stateTone">{{ $stateLabel }}</x-badge>
            </div>
            <dl class="card-pad grid grid-cols-[minmax(0,180px)_1fr] gap-x-4 gap-y-2.5 text-[13.5px]">
                <dt class="soft">Bucket</dt><dd>@if ($configured)<span class="mono">{{ $storage->bucket }}</span> <span class="muted">· prefix</span> <span class="mono">{{ $storage->prefix }}</span>@else<span class="muted">not configured</span>@endif</dd>
                <dt class="soft">Access key</dt><dd>@if ($storage->access_key_hint)<span class="mono">…{{ $storage->access_key_hint }}</span> <span class="muted">· secret saved, never shown</span>@else<span class="muted">none</span>@endif</dd>
                <dt class="soft">Last connection test</dt><dd>@if ($storage->last_test_at){{ $storage->last_test_at->diffForHumans() }} · @if ($storage->last_test_ok)<span class="text-ok">passed</span>@else<span class="text-bad">failed</span>@endif <span class="block text-xs muted">{{ $storage->last_test_message }}</span>@else<span class="muted">never</span>@endif</dd>
                <dt class="soft">Last off-server copy</dt><dd>{{ $storage->last_upload_at ? $storage->last_upload_at->diffForHumans().' ('.$storage->last_upload_at->format('Y-m-d H:i').' UTC)' : 'none yet' }}</dd>
                <dt class="soft">Copies</dt><dd>{{ $storage->enabled ? 'On: after every backup, the newest '.$storage->retention.' kept per website' : 'Off' }}</dd>
            </dl>
            @if ($configured)
                <div class="card-foot justify-start gap-2">
                    <form method="POST" action="{{ route('storage.toggle') }}">
                        @csrf
                        <button type="submit" @class(['btn btn-sm', 'btn-secondary' => $storage->enabled, 'btn-primary' => ! $storage->enabled])>
                            <x-icon :name="$storage->enabled ? 'pause' : 'play'" :size="14" /> {{ $storage->enabled ? 'Turn off-server copies off' : 'Turn off-server copies on' }}
                        </button>
                    </form>
                </div>
            @endif
        </div>

        <div class="card">
            <div class="card-head"><div><h2>{{ $configured ? 'Change the R2 settings' : 'Connect your R2 bucket' }}</h2><p class="mt-1 text-[13px] soft">Saving tests the new settings first. If the test fails, nothing changes and the working settings stay.</p></div></div>
            <form method="POST" action="{{ route('storage.save') }}" class="card-pad grid gap-4" autocomplete="off">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label class="label" for="account_id">Account ID</label>
                        <input @class(['input mono', 'input-error' => $errors->has('account_id')]) id="account_id" name="account_id" value="{{ old('account_id', $storage->account_id) }}" maxlength="32" placeholder="32 characters" spellcheck="false">
                        <span class="help">Cloudflare → R2 → Overview, on the right.</span>
                    </div>
                    <div class="field">
                        <label class="label" for="bucket">Bucket</label>
                        <input @class(['input mono', 'input-error' => $errors->has('bucket')]) id="bucket" name="bucket" value="{{ old('bucket', $storage->bucket ?? 'cloudops-backups') }}" required maxlength="63" spellcheck="false">
                        <span class="help">Keep it private: no public access, no public URL.</span>
                    </div>
                </div>
                <div class="field">
                    <label class="label" for="endpoint">S3 endpoint <span class="muted">(optional)</span></label>
                    <input @class(['input mono', 'input-error' => $errors->has('endpoint')]) id="endpoint" name="endpoint" value="{{ old('endpoint', $storage->endpoint) }}" maxlength="200" placeholder="https://<account id>.r2.cloudflarestorage.com" spellcheck="false">
                    <span class="help">Filled from the Account ID when empty. For an EU bucket: https://&lt;account id&gt;.eu.r2.cloudflarestorage.com.</span>
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label class="label" for="region">Region</label>
                        <input @class(['input mono', 'input-error' => $errors->has('region')]) id="region" name="region" value="{{ old('region', $storage->region ?: 'auto') }}" required maxlength="32" spellcheck="false">
                        <span class="help">R2 uses <span class="mono">auto</span>.</span>
                    </div>
                    <div class="field">
                        <label class="label" for="prefix">Folder in the bucket</label>
                        <input @class(['input mono', 'input-error' => $errors->has('prefix')]) id="prefix" name="prefix" value="{{ old('prefix', $storage->prefix ?? $defaultPrefix) }}" required maxlength="200" spellcheck="false">
                        <span class="help">CloudOps writes and deletes only under it.</span>
                    </div>
                </div>
                @if ($storage->access_key_hint)
                    <div class="grid gap-2 rounded-xl border border-line p-4">
                        <div class="text-[13.5px]">Access Key ID <span class="mono">…{{ $storage->access_key_hint }}</span> and its secret are saved (encrypted). They are never shown again.</div>
                        <details>
                            <summary class="btn btn-secondary btn-sm w-fit cursor-pointer list-none"><x-icon name="key-round" :size="14" /> Replace the key or the secret</summary>
                            <div class="form-grid mt-3">
                                <div class="field">
                                    <label class="label" for="access_key_id">New Access Key ID</label>
                                    <input class="input mono" id="access_key_id" name="access_key_id" maxlength="128" autocomplete="off" spellcheck="false" placeholder="leave empty to keep …{{ $storage->access_key_hint }}">
                                </div>
                                <div class="field">
                                    <label class="label" for="secret_access_key">New Secret Access Key</label>
                                    <input class="input mono" id="secret_access_key" name="secret_access_key" type="password" maxlength="128" autocomplete="new-password" spellcheck="false" placeholder="leave empty to keep the saved secret">
                                </div>
                            </div>
                            <p class="mt-2 text-xs muted">The new key is tested before it replaces the saved one. Backups already in R2 stay readable: they are encrypted with the backup key, not with the access key.</p>
                        </details>
                    </div>
                @else
                    <div class="form-grid">
                        <div class="field">
                            <label class="label" for="access_key_id">Access Key ID</label>
                            <input @class(['input mono', 'input-error' => $errors->has('access_key_id')]) id="access_key_id" name="access_key_id" maxlength="128" autocomplete="off" spellcheck="false">
                        </div>
                        <div class="field">
                            <label class="label" for="secret_access_key">Secret Access Key</label>
                            <input @class(['input mono', 'input-error' => $errors->has('secret_access_key')]) id="secret_access_key" name="secret_access_key" type="password" maxlength="128" autocomplete="new-password" spellcheck="false">
                        </div>
                    </div>
                    <p class="-mt-1 text-xs muted">From the R2 API token (Object Read &amp; Write, this bucket only). The secret is stored encrypted and never shown again.</p>
                @endif
                <div class="flex flex-wrap gap-2">
                    <button type="submit" formaction="{{ route('storage.test') }}" class="btn btn-secondary" data-loading="Testing…"><x-icon name="refresh-cw" :size="15" /> Test connection</button>
                    <button type="submit" class="btn btn-primary" data-loading="Testing and saving…"><x-icon name="cloud-upload" :size="16" /> {{ $configured ? 'Test and save' : 'Test and connect' }}</button>
                </div>
            </form>
        </div>

        @if ($configured)
            <div class="card">
                <div class="card-head"><div><h2>Retention and warnings</h2><p class="mt-1 text-[13px] soft">Older off-server copies beyond the retention are removed after each new copy, by exact name; at least one always stays.</p></div></div>
                <form method="POST" action="{{ route('storage.limits') }}" class="card-pad grid gap-4">
                    @csrf
                    @method('PUT')
                    <div class="form-grid">
                        <div class="field">
                            <label class="label" for="retention">Copies kept per website</label>
                            <input class="input" id="retention" name="retention" type="number" min="1" max="365" value="{{ old('retention', $storage->retention) }}" required>
                        </div>
                        <div class="field">
                            <label class="label" for="warn_storage_gb">Warn above (GB stored)</label>
                            <input class="input" id="warn_storage_gb" name="warn_storage_gb" type="number" step="0.1" min="0.1" value="{{ old('warn_storage_gb', $storage->warn_storage_gb) }}" required>
                        </div>
                        <div class="field">
                            <label class="label" for="warn_class_a">Warn above (write/list requests a month)</label>
                            <input class="input" id="warn_class_a" name="warn_class_a" type="number" min="1000" value="{{ old('warn_class_a', $storage->warn_class_a) }}" required>
                        </div>
                        <div class="field">
                            <label class="label" for="warn_class_b">Warn above (read requests a month)</label>
                            <input class="input" id="warn_class_b" name="warn_class_b" type="number" min="1000" value="{{ old('warn_class_b', $storage->warn_class_b) }}" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-secondary w-fit">Save</button>
                </form>
            </div>
        @endif
    </div>

    <div class="grid content-start gap-5">
        @if ($configured && $storage->connected_at)
            <div class="card">
                <div class="card-head"><h2>Usage</h2><span class="text-xs muted">{{ $storage->usage_checked_at ? 'read '.$storage->usage_checked_at->diffForHumans() : 'not read yet' }}</span></div>
                <div class="card-pad grid gap-4 text-[13px]">
                    <div>
                        <div class="flex justify-between"><span class="soft">Stored under the folder</span><span class="font-medium">{{ $gb($storage->usage_bytes) }}</span></div>
                        <progress @class(['meter mt-1.5', 'meter-warn' => $usedPct >= 80, 'meter-bad' => $usedPct >= 100]) value="{{ $usedPct }}" max="100"></progress>
                        <div class="mt-1 text-xs muted">{{ $storage->usage_objects ?? 0 }} objects · free allowance {{ \App\Models\BackupStorage::FREE_STORAGE_GB }} GB-month</div>
                    </div>
                    <div class="flex justify-between"><span class="soft">Write and list requests this month</span><span>~{{ number_format($thisMonth ? $storage->class_a_ops : 0) }} <span class="muted">/ 1M free</span></span></div>
                    <div class="flex justify-between"><span class="soft">Read requests this month</span><span>~{{ number_format($thisMonth ? $storage->class_b_ops : 0) }} <span class="muted">/ 10M free</span></span></div>
                    <p class="text-xs muted">Estimates of CloudOps' own requests, not billing data. Cloudflare's dashboard (R2 → Metrics, Billing) is authoritative: the S3 API does not report account-wide usage. Egress from R2 is free.</p>
                </div>
            </div>
        @endif

        <div class="card">
            <div class="card-head"><h2>Recovery key</h2></div>
            <div class="card-pad grid gap-3 text-[13px] soft">
                @if ($storage->hasKey())
                    <p>Backups are encrypted with a key whose private half is your <strong class="text-ink">recovery key</strong>, made {{ $storage->key_created_at?->diffForHumans() }}.
                        @if ($storage->key_confirmed_at) You confirmed it is saved. @else <span class="text-bad">Not confirmed as saved yet: off-server copies wait for it.</span>@endif</p>
                    <p>Without it, the copies in R2 cannot be read, not even by CloudOps on a new server. Keep it in a password manager, away from this server.</p>
                    <form method="POST" action="{{ route('storage.key.reveal') }}" class="grid gap-2">
                        @csrf
                        <label class="label" for="reveal-password">Your password, to show it</label>
                        <input class="input" id="reveal-password" name="password" type="password" required autocomplete="current-password">
                        <button type="submit" class="btn btn-secondary btn-sm w-fit"><x-icon name="eye" :size="14" /> Show the recovery key</button>
                    </form>
                @else
                    <p>Made when the bucket is first connected, and shown to you once to keep.</p>
                @endif
                <details>
                    <summary class="cursor-pointer text-brand">Use a recovery key from before (a new server)</summary>
                    <form method="POST" action="{{ route('storage.key.import') }}" class="mt-2 grid gap-2" autocomplete="off">
                        @csrf
                        <label class="label" for="identity">Recovery key</label>
                        <textarea class="input mono min-h-[70px]" id="identity" name="identity" required spellcheck="false" placeholder="AGE-SECRET-KEY-1…"></textarea>
                        @if ($storage->hasKey())<label class="check"><input type="checkbox" name="replace" value="1"> <span>Replace the current key</span></label>@endif
                        <button type="submit" class="btn btn-secondary btn-sm w-fit">Use this key</button>
                    </form>
                </details>
            </div>
        </div>

        @if ($configured)
            <div class="card card-danger">
                <div class="card-head"><h2>Disconnect</h2></div>
                <form method="POST" action="{{ route('storage.disconnect') }}" class="card-pad grid gap-3 text-[13px] soft" data-confirm="CloudOps forgets the access key and stops copying. Nothing is deleted in R2, and the recovery key stays so the copies can still be read." data-confirm-title="Disconnect R2?" data-confirm-label="Disconnect">
                    @csrf
                    @method('DELETE')
                    <p>Erases the access key and the secret from CloudOps. The backups in R2 are kept.</p>
                    <button type="submit" class="btn btn-danger btn-sm w-fit"><x-icon name="unlink" :size="14" /> Disconnect</button>
                </form>
            </div>
        @endif
    </div>
</div>
@endsection
