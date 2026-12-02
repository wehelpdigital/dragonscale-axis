{{-- /meet-join with a code that is not (or no longer) a meeting: a small page of its own, no admin menu. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Meeting not found</title>
    <link rel="shortcut icon" href="{{ URL::asset('build/images/favicon.ico') }}">
    <link href="{{ URL::asset('build/css/bootstrap.min.css') }}" rel="stylesheet" type="text/css">
    <link href="{{ URL::asset('build/css/icons.min.css') }}" rel="stylesheet" type="text/css">
    <style>
        body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f3f4f8; padding: 16px; }
        .mt-missing { max-width: 440px; width: 100%; border: 0; border-radius: 16px; box-shadow: 0 10px 30px rgba(20, 22, 41, .08); }
        .mt-missing .ic { width: 72px; height: 72px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: #eef0fc; color: #556ee6; font-size: 34px; }
    </style>
</head>
<body>
    <div class="card mt-missing">
        <div class="card-body text-center p-4 p-sm-5">
            <span class="ic mb-3"><i class="bx bx-video-off"></i></span>
            <h4 class="text-dark mb-2">This meeting link does not work</h4>
            <p class="text-secondary mb-4">The host may have made a new link for this meeting, or removed it. Ask them for the current link and open it again.</p>
            <button type="button" class="btn btn-primary" onclick="location.reload()"><i class="bx bx-refresh me-1"></i>Try again</button>
        </div>
    </div>
</body>
</html>
