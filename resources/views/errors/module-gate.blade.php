@extends('layouts.master')

@section('title') Not part of your account @endsection

@section('content')
    <div class="row justify-content-center">
        <div class="col-xl-6 col-lg-8">
            <div class="card mt-4">
                <div class="card-body text-center p-4">
                    <i class="bx bx-lock-alt text-secondary" style="font-size: 3rem;" aria-hidden="true"></i>
                    <h4 class="text-dark mt-3 mb-2">{{ !empty($nothing) ? 'Nothing is ticked for your account yet' : 'This page is not part of your account' }}</h4>
                    <p class="text-secondary mb-4">{{ $message }}</p>
                    @if (!empty($home))
                        <a href="{{ $home }}" class="btn btn-primary"><i class="bx bx-home-alt me-1" aria-hidden="true"></i>Go to my first page</a>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
