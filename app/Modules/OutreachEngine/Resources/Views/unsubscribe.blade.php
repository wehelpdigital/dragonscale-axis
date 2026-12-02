<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Unsubscribe</title>
    <style>
        :root { color-scheme: light dark; }
        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            box-sizing: border-box;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            background: #f4f5f7;
            color: #1f2328;
        }
        .box {
            width: 100%;
            max-width: 420px;
            background: #ffffff;
            border-radius: 12px;
            padding: 32px 28px;
            box-shadow: 0 2px 12px rgba(0, 0, 0, 0.06);
            text-align: center;
        }
        h1 { font-size: 20px; margin: 0 0 12px; }
        p { font-size: 15px; line-height: 1.5; margin: 0 0 20px; color: #4a4f57; }
        button {
            font: inherit;
            font-size: 15px;
            padding: 10px 22px;
            border: 0;
            border-radius: 8px;
            background: #1f2328;
            color: #ffffff;
            cursor: pointer;
        }
        @media (prefers-color-scheme: dark) {
            body { background: #16181c; color: #e8eaed; }
            .box { background: #202329; box-shadow: none; }
            p { color: #b4b8bf; }
            button { background: #e8eaed; color: #16181c; }
        }
    </style>
</head>
<body>
<div class="box">
    @if($done)
        <h1>You're unsubscribed</h1>
        <p>You won't get any more emails from me. Sorry for the bother.</p>
    @elseif($token)
        <h1>Unsubscribe?</h1>
        <p>Press the button and you won't get any more emails from me.</p>
        <form method="POST" action="{{ url('/outreach-unsubscribe') }}">
            <input type="hidden" name="t" value="{{ $token }}">
            <button type="submit">Unsubscribe</button>
        </form>
    @else
        <h1>Link not found</h1>
        <p>This unsubscribe link isn't valid any more. Reply to the email with "unsubscribe" and I'll take you off the list.</p>
    @endif
</div>
</body>
</html>
