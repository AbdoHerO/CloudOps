@extends('layouts.app')
@section('title', $application->label().' workers')
@section('content')
@include('applications._header')

<section class="card">
    <h2>Queue workers</h2>
    <p class="muted">Workers run <span class="mono">artisan queue:work</span> as <span class="mono">co-{{ $application->slug }}</span> from the live release (systemd units <span class="mono">cloudops-{{ $application->slug }}-worker@N</span>), restarted after every deployment; each finishes its current job first. They need a deployed release.</p>
    @if ($application->initial_workers)
        <p class="warn">{{ $application->initial_workers }} worker(s) were chosen at creation: they start after the first successful deployment.</p>
    @endif
    @if ($workers && count($workers['workers']) > 0)
        <table>
            <tbody>
            @foreach ($workers['workers'] as $w)
                <tr><td class="mono">{{ $w['unit'] }}</td><td><span @class(['pill', 'good' => $w['active'] === 'active', 'bad' => $w['active'] !== 'active'])>{{ $w['active'] }}</span></td></tr>
            @endforeach
            </tbody>
        </table>
    @endif
    <form method="POST" action="{{ route('workers.apply', $application) }}" class="inline spaced">
        @csrf
        <label for="count">Workers</label>
        <select id="count" name="count">
            @foreach (range(0, 4) as $n)
                <option value="{{ $n }}" @selected(count($workers['workers'] ?? []) === $n)>{{ $n }}</option>
            @endforeach
        </select>
        <label for="queues">Queues</label>
        <input id="queues" name="queues" value="{{ implode(',', $queues) }}" placeholder="default" maxlength="200">
        <button type="submit" class="small">Apply</button>
    </form>
    @if ($workers && count($workers['workers']) > 0)
        <form method="POST" action="{{ route('workers.restart', $application) }}" class="inline spaced">
            @csrf
            <button type="submit" class="small secondary">Restart workers</button>
        </form>
    @endif
</section>

<section class="card">
    <h2>Scheduler</h2>
    <p class="muted"><span class="mono">artisan schedule:run</span> every minute as the application user (<span class="mono">/etc/cron.d/cloudops-{{ $application->slug }}</span>).</p>
    @if ($application->initial_scheduler)
        <p class="warn">The scheduler was chosen at creation: it is turned on after the first successful deployment.</p>
    @endif
    <form method="POST" action="{{ route('workers.scheduler', $application) }}" class="inline">
        @csrf
        <input type="hidden" name="enabled" value="{{ ($workers['scheduler'] ?? false) ? '0' : '1' }}">
        <span>Scheduler: <strong>{{ ($workers['scheduler'] ?? false) ? 'on' : 'off' }}</strong></span>
        <button type="submit" class="small secondary">{{ ($workers['scheduler'] ?? false) ? 'Turn off' : 'Turn on' }}</button>
    </form>
</section>
@endsection
