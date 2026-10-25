<?php $message = flash(); ?>
<!doctype html>
<html lang="es" data-theme="legacy">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($config['app_name']) ?> | Access</title>
    <link rel="icon" href="<?= e(app_url('icon.svg?v=4')) ?>" type="image/svg+xml">
    <link rel="shortcut icon" href="<?= e(app_url('icon.svg?v=4')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(app_url('styles.css?v=sv4_11')) ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@9"></script>
</head>
<body class="auth-page">
    <!-- Pantalla de acceso con Telegram y fallback manual. -->
    <main class="auth-shell">
        <section class="panel auth-card telegram-auth-card">
            <h1><?= e($config['app_name']) ?></h1>
            <?php if ($message): ?>
                <p class="alert"><?= e($message) ?></p>
            <?php endif; ?>
            <input type="hidden" id="telegram-csrf" value="<?= e(csrf_token()) ?>">
            <button type="button" class="telegram-login-btn" onclick="loginWithTelegram()">
                <i class="fa fa-telegram"></i> Login with Telegram
            </button>
            <div class="ip-info">Your IP: <?= e(client_ip()) ?></div>
            <details class="password-fallback">
                <summary>Manual access</summary>
                <form method="post" action="<?= e(app_url('?route=login')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <label>
                        User
                        <input name="username" autocomplete="username" required>
                    </label>
                    <label>
                        Password
                        <input name="password" type="password" autocomplete="current-password" required>
                    </label>
                    <button type="submit">Enter</button>
                </form>
            </details>
        </section>
    </main>
    <script>
    // URLs usadas para abrir login Telegram y verificar el resultado en backend.
    const TELEGRAM_LOGIN_URL = <?= json_encode((string) ($config['telegram_login_url'] ?? 'https://vip.byw.workers.dev/tg-login'), JSON_UNESCAPED_SLASHES) ?>;
    const TELEGRAM_LOGIN_ORIGIN = <?= json_encode((string) ($config['telegram_login_origin'] ?? 'https://vip.byw.workers.dev'), JSON_UNESCAPED_SLASHES) ?>;
    const TELEGRAM_VERIFY_URL = <?= json_encode(app_url('?route=telegram-login'), JSON_UNESCAPED_SLASHES) ?>;
    const DASHBOARD_URL = <?= json_encode(app_url('/'), JSON_UNESCAPED_SLASHES) ?>;

    // Muestra estado de espera durante la autenticacion externa.
    function showLoginLoading() {
        if (window.Swal) {
            Swal.fire({
                title: 'Verifying...',
                text: 'Checking your access',
                allowOutsideClick: false,
                didOpen: function () {
                    Swal.showLoading();
                }
            });
        }
    }

    function showLoginError() {
        if (window.Swal) {
            Swal.fire({
                icon: 'error',
                title: 'Access Denied',
                text: 'Your ID is not authorized'
            });
            return;
        }
        alert('Access Denied');
    }

    function showLoginSuccess(firstName) {
        if (window.Swal) {
            return Swal.fire({
                icon: 'success',
                title: 'Welcome',
                text: firstName || 'User',
                timer: 1500,
                showConfirmButton: false
            });
        }
        return Promise.resolve();
    }

    function loginWithTelegram() {
        const width = 500;
        const height = 600;
        const left = (screen.width / 2) - (width / 2);
        const top = (screen.height / 2) - (height / 2);
        const popup = window.open(
            TELEGRAM_LOGIN_URL,
            'Login Telegram',
            'width=' + width + ',height=' + height + ',left=' + left + ',top=' + top + ',resizable=yes,scrollbars=yes'
        );

        function onTelegramMessage(event) {
            if (event.origin !== TELEGRAM_LOGIN_ORIGIN) {
                return;
            }

            const data = event.data || {};
            if (data.type !== 'TELEGRAM_LOGIN_SUCCESS') {
                return;
            }

            window.removeEventListener('message', onTelegramMessage);
            if (popup && !popup.closed) {
                popup.close();
            }

            const firstName = (data.userData && data.userData.firstName) ? data.userData.firstName : 'User';
            const username = (data.userData && data.userData.username) ? data.userData.username : '';
            const displayName = username ? firstName + ' (@' + username + ')' : firstName;
            const formData = new URLSearchParams();
            formData.set('csrf_token', document.getElementById('telegram-csrf').value);
            formData.set('tg_id', data.userId || '');
            formData.set('tg_name', displayName);

            showLoginLoading();
            fetch(TELEGRAM_VERIFY_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
                .then(function (response) {
                    return response.text();
                })
                .then(function (result) {
                    if (result.trim() !== 'AUTORIZADO') {
                        throw new Error('Not authorized');
                    }
                    return showLoginSuccess(firstName);
                })
                .then(function () {
                    window.location.href = DASHBOARD_URL;
                })
                .catch(showLoginError);
        }

        window.addEventListener('message', onTelegramMessage);
    }
    </script>
</body>
</html>
