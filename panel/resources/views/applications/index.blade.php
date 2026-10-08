@extends('layouts.app')
@section('title', 'Applications')
@section('content')
<h1>Applications <a class="button small" href="{{ route('applications.create') }}">New application</a></h1>
<section class="card">
    @include('applications._table', ['applications' => $applications])
</section>
@endsection
