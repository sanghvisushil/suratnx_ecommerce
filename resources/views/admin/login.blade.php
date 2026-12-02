<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex">
    <link rel="icon" href="{{ asset(\App\Models\Setting::get('site_favicon')) }}">
    <title>Admin Login – Surat NX</title>
    <link rel="stylesheet" href="{{ asset('css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
</head>
<body class="adm-body">
    <main class="login-w">
        <section class="login-c">
            <a class="logo" href="{{ route('home') }}">
                <img class="site-brand-image site-brand-image-admin" src="{{ asset(\App\Models\Setting::get('site_logo')) }}" alt="{{ \App\Models\Setting::get('name') }}">
                <span class="logo-t"><b>ADMIN PANEL</b></span>
            </a>
            <h1>Admin sign in</h1>
            <p>Manage fabrics, orders and customers.</p>
            @if(session('success'))
                <div class="alert ok" role="status">{{ session('success') }}</div>
            @endif
            <form method="post" action="{{ route('admin.login.post') }}" novalidate>
                @csrf
                <div class="field">
                    <label for="admin-email">Email</label>
                    <input id="admin-email" type="email" name="email" value="{{ old('email', 'admin@suratnx.com') }}" autocomplete="username" required>
                </div>
                <div class="field">
                    <label for="admin-password">Password</label>
                    <div class="pw">
                        <input id="admin-password" type="password" name="password" autocomplete="current-password" required>
                        <button type="button" class="password-toggle" data-password-toggle aria-label="Show password" aria-pressed="false">
                            <svg class="icon-eye" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg class="icon-eye-off" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none">
                                <path d="M3 3l18 18"/>
                                <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                                <path d="M9.9 5.2A11 11 0 0 1 12 5c6.4 0 10 7 10 7a15 15 0 0 1-3.1 3.9"/>
                                <path d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1 0 1.9-.2 2.8-.5"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <button class="btn btn-dark btn-block">Sign In</button>
            </form>
            <p class="login-back-link"><a class="link" href="{{ route('home') }}">← Back to storefront</a></p>
        </section>
    </main>
    <script>window.laravelValidationErrors = @json($errors->messages());</script>
    <script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}" defer></script>
</body>
</html>
