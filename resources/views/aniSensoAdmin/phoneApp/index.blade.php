@extends('layouts.master')

@section('title') Phone app keys @endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') anee.io @endslot
        @slot('title') Phone app keys @endslot
    @endcomponent

    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
    @endif
    @unless ($ready)
        <div class="alert alert-warning">The settings cannot be reached right now, so nothing can be saved.</div>
    @endunless

    @php $maps = (string) ($keys['mapsAndroid'] ?? ''); @endphp

    <div class="row">
        <div class="col-lg-6"><div class="card"><div class="card-body">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <h4 class="card-title text-dark mb-0">Google Maps for Android</h4>
                <span class="badge {{ $maps !== '' ? 'bg-success' : 'bg-secondary' }}">{{ $maps !== '' ? 'Key saved' : 'No key yet' }}</span>
            </div>
            <p class="text-secondary">With a key, Maps in the phone app shows Google's own map. Without one, it shows still satellite pictures.</p>

            <form method="POST" action="{{ route('anisenso-phone-app.save') }}">
                @csrf
                <label class="form-label" for="mapsAndroid">Key</label>
                <input type="text" class="form-control font-monospace @error('mapsAndroid') is-invalid @enderror" id="mapsAndroid" name="mapsAndroid" value="{{ old('mapsAndroid', $maps) }}" placeholder="AIza..." autocomplete="off" spellcheck="false" {{ $ready ? '' : 'disabled' }}>
                @error('mapsAndroid')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">A new key reaches farmers with the next version of the app. Phones that already have the app keep the old key until they update, so do not delete the old one in Google right away. To remove the key here, empty the box and save.</div>
                <button class="btn btn-primary mt-3" type="submit" {{ $ready ? '' : 'disabled' }}><i class="bx bx-save"></i> Save</button>
            </form>
        </div></div></div>

        <div class="col-lg-6"><div class="card"><div class="card-body">
            <h4 class="card-title text-dark">How to make the key</h4>
            <ol class="text-secondary ps-3 mb-3">
                <li class="mb-1">Open <a href="https://console.cloud.google.com/apis/library/maps-android-backend.googleapis.com" target="_blank" rel="noopener">Maps SDK for Android</a> in Google Cloud, choose the anee.io project, and press Enable. The project needs billing turned on.</li>
                <li class="mb-1">Open <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Credentials</a>, press Create credentials, then API key. Make a new key and leave the website's key as it is.</li>
                <li class="mb-1">Under Application restrictions choose Android apps, and add the package name with each fingerprint below.</li>
                <li class="mb-1">Under API restrictions choose Restrict key, and pick only Maps SDK for Android.</li>
                <li>Save in Google, then paste the key here.</li>
            </ol>
            <dl class="mb-0">
                <dt class="text-dark">Package name</dt>
                <dd><code class="user-select-all">{{ $package }}</code></dd>
                @foreach ($signatures as $for => $print)
                    <dt class="text-dark">SHA-1 fingerprint: {{ $for }}</dt>
                    <dd class="text-break"><code class="user-select-all">{{ $print }}</code></dd>
                @endforeach
            </dl>
            <p class="text-secondary small mb-0">The Play Store version will have its own fingerprint. It will be added here when that version is made, and must be added to the key in Google too.</p>
        </div></div></div>
    </div>
@endsection
