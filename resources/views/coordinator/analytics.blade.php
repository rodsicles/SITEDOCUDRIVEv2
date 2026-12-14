@extends('layouts.dashboard')

@section('title', 'Analytics - Coordinator')

@section('page-title', 'Data Analytics')
@section('page-subtitle', 'Program engagement and submission insights')

@section('sidebar')
    @include('partials.coordinator-sidebar')
@endsection

@section('content')
<div class="analytics-page">
    @include('partials.compliance-analytics')

    @include('partials.engagement-analytics')

    @include('partials.submission-analytics')
</div>
@endsection
