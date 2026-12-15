<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>System Temporarily Unavailable</title>
    <link rel="icon" href="{{ asset('logo.jpeg') }}" type="image/jpeg" />
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
</head>
<body>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const loginUrl = @json(url('/force-logout'));

            function clearClientSession() {
                try {
                    document.cookie.split(';').forEach(function (cookie) {
                        const name = cookie.split('=')[0].trim();
                        if (!name) return;
                        document.cookie = name + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/';
                    });
                    if (window.localStorage) localStorage.clear();
                    if (window.sessionStorage) sessionStorage.clear();
                } catch (e) {}
            }

            Swal.fire({
                icon: 'error',
                title: 'System Temporarily Unavailable',
                text: 'The system is temporarily unavailable. Please click OK to sign out, then try logging in again in a few minutes.',
                confirmButtonText: 'OK',
                allowOutsideClick: false,
                allowEscapeKey: false
            }).then(function () {
                clearClientSession();
                window.location.href = loginUrl;
            });
        });
    </script>
</body>
</html>
