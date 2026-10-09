@extends('layouts.app')
@section('title', 'Websites')
@section('crumbs', 'Websites')
@section('content')
<x-page-head title="Websites" subtitle="Every website hosted on this server: its status, health and latest deployment.">
    <a class="btn btn-primary" href="{{ route('applications.create') }}"><x-icon name="plus" :size="16" /> New website</a>
</x-page-head>
<div class="card">
    @include('applications._list', ['applications' => $applications])
</div>
@endsection
