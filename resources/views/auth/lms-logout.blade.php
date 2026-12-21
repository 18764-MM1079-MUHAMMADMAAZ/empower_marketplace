@php
$next ??= route('home');
$message ??= 'Signing you out…';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $message }} Empower Marketplace</title>
    <style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:Inter,system-ui,sans-serif;color:#0a2037;background:#f5f7fa}</style>
</head>
<body>
    <p>{{ $message }}</p>
    {{-- Moodle's OpenID Connect front-channel logout URL (with the session ID) ends the LMS
    session; the iframe is never shown. Moodle refuses to render inside a frame, but the request,
    and the logout, still run. Then on to $next: home after a logout, the LMS for "Go to LMS". --}}
    <iframe src="{{ $logoutUrl }}" title="Empower LMS sign-out" hidden id="lms-logout-frame"></iframe>
    <script nonce="{{ Vite::cspNonce() }}">
        var left = false;
        function done() { if (!left) { left = true; window.location.replace(@js($next)); } }
        document.getElementById('lms-logout-frame').addEventListener('load', done);
        setTimeout(done, 3000);
    </script>
</body>
</html>
