<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>We'll be right back · Empower Marketplace</title>
    {{-- Self-contained (no Vite/CSS bundle) so it still renders while the app is being deployed. --}}
    <style>
        *{box-sizing:border-box;margin:0}
        body{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;
            font-family:Inter,ui-sans-serif,system-ui,-apple-system,'Segoe UI',sans-serif;color:#173a59;
            background:radial-gradient(900px 500px at 15% 0%,#e3f2fb 0,transparent 60%),radial-gradient(700px 500px at 100% 100%,#e8eefb 0,transparent 55%),#f2f8fd}
        .card{width:100%;max-width:520px;text-align:center;background:#fff;border:1px solid #d4e5f1;border-radius:24px;
            padding:44px 36px;box-shadow:0 24px 60px rgba(10,32,55,.10)}
        .logo{height:40px;width:auto;margin-bottom:28px}
        .icon{width:64px;height:64px;margin:0 auto 22px;border-radius:18px;background:#eaf6fc;color:#0b9ed0;display:flex;align-items:center;justify-content:center}
        .icon svg{width:30px;height:30px;animation:spin 6s linear infinite}
        h1{font-size:26px;line-height:1.25;font-weight:800;color:#0e3a61}
        p{margin-top:12px;font-size:15px;line-height:1.6;color:#5c778d}
        .bar{margin:28px auto 0;width:140px;height:4px;border-radius:99px;background:#e1edf6;overflow:hidden}
        .bar i{display:block;width:40%;height:100%;border-radius:99px;background:#0b9ed0;animation:slide 1.6s ease-in-out infinite}
        .help{margin-top:24px;font-size:13px}
        a{color:#087fa9;font-weight:600;text-decoration:none}
        @keyframes spin{to{transform:rotate(360deg)}}
        @keyframes slide{0%{margin-left:-40%}100%{margin-left:100%}}
        @media (prefers-reduced-motion:reduce){.icon svg,.bar i{animation:none}.bar i{margin-left:30%}}
    </style>
</head>
<body>
    <main class="card" role="main">
        <img class="logo" src="{{ asset('images/logo.webp') }}" alt="Empower Marketplace">
        <div class="icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.4 2.4-2.6-.6-.6-2.6z"/></svg>
        </div>
        <h1>We're making things better</h1>
        <p>Empower Marketplace is down for a short scheduled update. Your information is safe, and we'll be back shortly.</p>
        <div class="bar" aria-hidden="true"><i></i></div>
        <p class="help">Need help? <a href="mailto:support@empowerhci.com">support@empowerhci.com</a></p>
    </main>
</body>
</html>
