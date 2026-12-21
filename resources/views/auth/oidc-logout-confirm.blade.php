{{-- Shown when the LMS sends a client here to sign out without proving who is leaving (no ID
token). Signing out then needs this button: a link alone cannot end a Marketplace session. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Sign out · Empower Marketplace</title>
    <style>
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:Inter,system-ui,sans-serif;color:#0a2037;background:#f5f7fa}
        main{background:#fff;border:1px solid #e3e8ef;border-radius:14px;padding:32px;max-width:420px;margin:16px;text-align:center}
        h1{font-size:20px;margin:0 0 8px}
        p{margin:0 0 24px;color:#51607a;font-size:15px;line-height:1.5}
        .row{display:flex;gap:12px;justify-content:center;flex-wrap:wrap}
        button,a.btn{font:inherit;font-weight:600;border-radius:10px;padding:10px 18px;cursor:pointer;text-decoration:none}
        button{background:#1c3557;color:#fff;border:1px solid #1c3557}
        a.btn{background:#fff;color:#1c3557;border:1px solid #c9d3e0}
    </style>
</head>
<body>
    <main>
        <h1>Sign out of Empower Marketplace?</h1>
        <p>You have signed out of Empower LMS. Do you also want to sign out of Empower Marketplace?</p>
        <form method="POST" action="{{ route('oidc.logout.confirm') }}" class="row">
            @csrf
            <input type="hidden" name="post_logout_redirect_uri" value="{{ $target }}">
            <a class="btn" href="{{ route('portal') }}">Stay signed in</a>
            <button type="submit">Sign out</button>
        </form>
    </main>
</body>
</html>
