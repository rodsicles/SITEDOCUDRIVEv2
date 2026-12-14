<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Reset Password - Employee Dashboard - SITE</title>
    <link rel="icon" type="image/png" href="{{ asset('images/SPUP-final-logo.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="login-portal-page" data-font-size="medium">

    <header class="login-portal-header">
        <div class="login-portal-header-inner">
            <div class="login-portal-brand">
                <img src="{{ asset('images/site-logo.png') }}" alt="SITE Logo" class="login-portal-brand-logo">
                <div class="login-portal-brand-text">
                    <h1 class="login-portal-brand-title">School of Information Technology and Engineering</h1>
                    <p class="login-portal-brand-subtitle">St. Paul University Philippines</p>
                </div>
            </div>
        </div>
    </header>

    <main class="login-portal-main">
        <div class="login-portal-card">
            <div class="login-portal-card-header">
                <h2 class="login-portal-card-title">Reset Password</h2>
                <p class="login-portal-card-subtitle">Choose a new password for your account</p>
            </div>

            <div class="login-portal-card-body">
                @if($errors->any())
                <div class="login-portal-error">
                    {{ $errors->first() }}
                </div>
                @endif

                <form action="{{ route('password.email-reset.update', $token) }}" method="POST">
                    @csrf

                    <div class="login-portal-field">
                        <label class="login-portal-label" for="password">New password</label>
                        <div class="login-portal-input-wrapper">
                            <i class="fas fa-lock login-portal-input-icon" aria-hidden="true"></i>
                            <input type="password" id="password" name="password" class="login-portal-input"
                                   placeholder="At least 8 characters" required minlength="8" maxlength="40" autocomplete="new-password" autofocus>
                        </div>
                    </div>

                    <div class="login-portal-field">
                        <label class="login-portal-label" for="password_confirmation">Confirm new password</label>
                        <div class="login-portal-input-wrapper">
                            <i class="fas fa-lock login-portal-input-icon" aria-hidden="true"></i>
                            <input type="password" id="password_confirmation" name="password_confirmation" class="login-portal-input"
                                   placeholder="Type it again" required minlength="8" maxlength="40" autocomplete="new-password">
                        </div>
                    </div>

                    <div class="login-portal-submit-wrap">
                        <button type="submit" class="login-portal-submit">
                            SAVE NEW PASSWORD <i class="fas fa-check"></i>
                        </button>
                    </div>

                    <div class="login-portal-row forgot-password-back">
                        <a href="{{ route('login') }}" class="login-portal-forgot">
                            <i class="fas fa-arrow-left"></i> Back to login
                        </a>
                    </div>
                </form>

                <div class="forgot-password-note">
                    <i class="fas fa-shield-alt"></i>
                    This link works once. After saving, sign in with your new password.
                </div>
            </div>
        </div>
    </main>

    <footer class="login-portal-footer">
        &copy; {{ date('Y') }} St. Paul University Philippines. All rights reserved.
    </footer>

    <script>
        (function () {
            const theme = localStorage.getItem('theme') || 'light';
            document.documentElement.setAttribute('data-theme', theme);
            if (theme === 'dark') {
                document.documentElement.classList.add('dark');
                document.body.classList.add('dark');
            }
        })();
    </script>
</body>
</html>
