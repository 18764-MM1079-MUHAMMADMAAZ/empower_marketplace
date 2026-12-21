<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · Empower Marketplace</title>
    {{-- Self-contained (no Vite/CSS bundle, no database) so it renders even when the app itself is failing. --}}
    <style>
        *{box-sizing:border-box;margin:0}
        body{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
            font-family:Inter,ui-sans-serif,system-ui,-apple-system,'Segoe UI',sans-serif;color:#173a59;
            background:radial-gradient(900px 500px at 15% 0%,#e3f2fb 0,transparent 60%),radial-gradient(700px 500px at 100% 100%,#e8eefb 0,transparent 55%),#f2f8fd}
        .card{width:100%;max-width:520px;text-align:center;background:#fff;border:1px solid #d4e5f1;border-radius:24px;
            padding:44px 36px;box-shadow:0 24px 60px rgba(10,32,55,.10)}
        .logo{height:40px;width:auto;margin-bottom:28px}
        .code{font-size:13px;font-weight:700;letter-spacing:.08em;color:#087fa9}
        h1{margin-top:8px;font-size:26px;line-height:1.25;font-weight:800;color:#0e3a61}
        p{margin-top:12px;font-size:15px;line-height:1.6;color:#5c778d}
        .btn{display:inline-block;margin-top:26px;padding:11px 22px;border-radius:12px;background:#0b9ed0;color:#fff;font-size:14px;font-weight:700;text-decoration:none}
        .help{margin-top:24px;font-size:13px}
        .help a{color:#087fa9;font-weight:600;text-decoration:none}
    </style>
</head>
<body>
    <main class="card" role="main">
        <img class="logo" src="/images/logo.webp" alt="Empower Marketplace">
        <p class="code">@yield('code')</p>
        <h1>@yield('heading')</h1>
        <p>@yield('message')</p>
        <a class="btn" href="/">@yield('action', 'Back to the home page')</a>
        <p class="help">Need help? <a href="mailto:support@empowerhci.com">support@empowerhci.com</a></p>
    </main>
</body>
</html>
