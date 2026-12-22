<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Unsubscribe · {{ $name }}</title>
    <style>
        body { margin: 0; background: #f4f5f7; font-family: -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif; color: #1f2937; }
        .box { max-width: 460px; margin: 12vh auto 0; background: #fff; border-radius: 10px; padding: 32px 28px; box-shadow: 0 6px 24px rgba(0,0,0,.06); text-align: center; }
        h1 { font-size: 22px; margin: 0 0 12px; }
        p { line-height: 1.55; margin: 0 0 18px; color: #374151; }
        button { background: #1f2937; color: #fff; border: 0; border-radius: 6px; padding: 12px 22px; font-size: 15px; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <div class="box">
        @if (! $found)
            <h1>This link has expired</h1>
            <p>We could not find the email this link came from. Reply to any of our emails and we will take you off the list.</p>
        @elseif ($done)
            <h1>You are unsubscribed</h1>
            <p>{{ $email }} will not get emails from {{ $name }} anymore.</p>
        @else
            <h1>Unsubscribe?</h1>
            <p>Stop the emails from {{ $name }} to <strong>{{ $email }}</strong>.</p>
            <form method="POST" action="{{ route('mailflow.unsubscribe', ['t' => $token]) }}">
                <button type="submit">Unsubscribe</button>
            </form>
        @endif
    </div>
</body>
</html>
