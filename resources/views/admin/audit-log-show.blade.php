@extends('layouts.app')

@section('title', 'Audit entry #'.$log->id)
@section('noindex', '1')

@section('content')
    <div class="page-head">
        <div>
            @include('partials.breadcrumbs', ['trail' => ['Audit Logs' => route('admin.audit-log'), 'Entry #'.$log->id => null]])
            <h1>{{ $log->actionLabel() }}</h1>
        </div>
    </div>

    <div class="card al-detail-card">
        @include('admin.audit-log-detail', ['log' => $log])
    </div>
@endsection
