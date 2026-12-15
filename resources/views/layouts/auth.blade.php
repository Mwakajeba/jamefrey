<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="{{ asset('logo.jpeg') }}" type="image/jpeg" />

    <!-- Plugins -->
    <link href="{{ asset('assets/plugins/simplebar/css/simplebar.css') }}" rel="stylesheet" />
    <link href="{{ asset('assets/plugins/perfect-scrollbar/css/perfect-scrollbar.css') }}" rel="stylesheet" />
    <link href="{{ asset('assets/plugins/metismenu/css/metisMenu.min.css') }}" rel="stylesheet" />

    <!-- Loader -->
    <link href="{{ asset('assets/css/pace.min.css') }}" rel="stylesheet" />
    <script src="{{ asset('assets/js/pace.min.js') }}"></script>

    <!-- Bootstrap -->
    <link href="{{ asset('assets/css/bootstrap.min.css') }}" rel="stylesheet" />
    <link href="{{ asset('assets/css/bootstrap-extended.css') }}" rel="stylesheet" />

    <!-- App CSS -->
    <link href="{{ asset('assets/css/app.css') }}" rel="stylesheet" />
    <link href="{{ asset('assets/css/icons.css') }}" rel="stylesheet" />

    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500&amp;display=swap" rel="stylesheet" />

    <title>@yield('title', 'Login')</title>
    <style>
        :root {
            --jf-navy: #183060;
            --jf-navy-dark: #102448;
            --jf-gold: #a07830;
        }

        body {
            background: #f6f4ef;
        }

        .authentication-header {
            background: var(--jf-navy);
            border-bottom: 6px solid var(--jf-gold);
        }

        .section-authentication-signin {
            position: relative;
            z-index: 2;
        }

        .btn-primary {
            background-color: var(--jf-navy);
            border-color: var(--jf-navy);
        }

        .btn-primary:hover,
        .btn-primary:focus,
        .btn-primary:active {
            background-color: var(--jf-navy-dark);
            border-color: var(--jf-navy-dark);
        }

        .bg-primary {
            background-color: var(--jf-navy) !important;
        }

        .border-primary {
            border-color: var(--jf-navy) !important;
        }

        .text-primary {
            color: var(--jf-navy) !important;
        }

        a {
            color: var(--jf-navy);
        }

        a:hover {
            color: var(--jf-gold);
        }

        .card {
            border-top: 4px solid var(--jf-gold);
        }

        .form-control:focus {
            border-color: var(--jf-gold);
            box-shadow: 0 0 0 0.2rem rgba(160, 120, 48, 0.25);
        }
    </style>
</head>

<body>
    <div class="wrapper">
        @yield('content')
    </div>

    <!-- Scripts: jQuery MUST load first -->
    <script src="{{ asset('assets/js/jquery.min.js') }}"></script>
    <script src="{{ asset('assets/js/bootstrap.bundle.min.js') }}"></script>
    <script src="{{ asset('assets/plugins/simplebar/js/simplebar.min.js') }}"></script>
    <script src="{{ asset('assets/plugins/metismenu/js/metisMenu.min.js') }}"></script>
    <script src="{{ asset('assets/plugins/perfect-scrollbar/js/perfect-scrollbar.js') }}"></script>
    <script src="{{ asset('assets/js/app.js') }}"></script>

    <script nonce="{{ $cspNonce ?? '' }}">
        $(document).ready(function () {
            $("#show_hide_password a").on('click', function (event) {
                event.preventDefault();
                let input = $('#show_hide_password input');
                let icon = $('#show_hide_password i');
                if (input.attr("type") == "text") {
                    input.attr('type', 'password');
                    icon.addClass("bx-hide").removeClass("bx-show");
                } else {
                    input.attr('type', 'text');
                    icon.removeClass("bx-hide").addClass("bx-show");
                }
            });
        });
    </script>
    @if(session('success'))
    <script nonce="{{ $cspNonce ?? '' }}">
        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'success',
            title: '{{ session('success') }}',
            showConfirmButton: false,
            timer: 2000
        });
    </script>
@endif
    @stack('scripts')
</body>
</html>
