<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
                ->withMiddleware(function (Middleware $middleware): void {
                $middleware->alias([
                    'company.scope' => \App\Http\Middleware\CompanyScopeMiddleware::class,
                    'role' => \App\Http\Middleware\CheckRole::class,
                    'permission' => \App\Http\Middleware\CheckPermission::class,
                    'apply.settings' => \App\Http\Middleware\ApplySystemSettings::class,
                    'set.locale' => \App\Http\Middleware\SetLocale::class,
                    'check.inventory.cost.method' => \App\Http\Middleware\CheckInventoryCostMethod::class,
                    'require.branch' => \App\Http\Middleware\RequireBranchSelection::class,
                    'throttle.login' => \App\Http\Middleware\ThrottleLoginAttempts::class,
                    'throttle.api' => \App\Http\Middleware\ThrottleApiRequests::class,
                    'throttle.global' => \App\Http\Middleware\ThrottleGlobalRequests::class,
                    'throttle' => \App\Http\Middleware\ThrottleByConfig::class,
                    'check.menu.access' => \App\Http\Middleware\CheckMenuAccess::class,
                ]);
                
                // Trust proxies first (needed for correct HTTPS detection behind load balancers)
                // This uses Laravel's built-in trustProxies method
                $middleware->trustProxies(
                    at: '*',
                    headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR |
                             \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST |
                             \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT |
                             \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO |
                             \Illuminate\Http\Request::HEADER_X_FORWARDED_AWS_ELB
                );
                
                // Force HTTPS redirect (must be early in the stack, after TrustProxies)
                $middleware->prepend(\App\Http\Middleware\ForceHttps::class);
                // CSP nonce (must run before views so inline scripts can use it)
                $middleware->prepend(\App\Http\Middleware\CspNonce::class);
                
                // Apply security headers (HSTS, CSP, etc.)
                $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
                
                // Apply global rate limiting to all requests (DDoS protection)
                $middleware->append(\App\Http\Middleware\ThrottleGlobalRequests::class);
                
                // Apply system settings globally
                $middleware->append(\App\Http\Middleware\ApplySystemSettings::class);
                
                // Auth/session-dependent middleware must run in the web group (after StartSession),
                // not on the global stack — otherwise Auth::check() is always false and checks are skipped.
                $middleware->appendToGroup('web', [
                    \App\Http\Middleware\SetLocale::class,
                    \App\Http\Middleware\SetDefaultLocation::class,
                    \App\Http\Middleware\CheckSubscriptionStatus::class,
                    \App\Http\Middleware\CheckPasswordExpiration::class,
                    \App\Http\Middleware\CheckMenuAccess::class,
                ]);
            })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isDatabaseUnavailable = static function (Throwable $e): bool {
            $haystack = strtolower($e->getMessage() . ' ' . ($e->getPrevious()?->getMessage() ?? ''));
            $signals = [
                'connection refused',
                'sqlstate[hy000] [2002]',
                'sqlstate[hy000] [1040]',
                'sqlstate[hy000] [1045]',
                'sqlstate[hy000] [1049]',
                'sqlstate[08006]',
                'server has gone away',
                'no connection could be made',
                'could not find driver',
                'too many connections',
                'access denied for user',
                'unknown database',
            ];

            foreach ($signals as $signal) {
                if (str_contains($haystack, $signal)) {
                    return true;
                }
            }

            return $e instanceof \PDOException
                || $e instanceof \Illuminate\Database\QueryException
                || ($e->getPrevious() instanceof \PDOException);
        };

        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, $request) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your session has expired. Please log in again.',
                    'session_expired' => true,
                ], 419);
            }

            return null;
        });

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, $request) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your session has expired. Please log in again.',
                    'session_expired' => true,
                ], 401);
            }

            return null;
        });

        // Database down / unreachable: force logout flow after user clicks OK
        $exceptions->render(function (Throwable $e, $request) use ($isDatabaseUnavailable) {
            if (!$isDatabaseUnavailable($e)) {
                return null;
            }

            // Only treat as "DB unavailable" when the connection itself failed,
            // not every QueryException (e.g. missing column / SQL syntax).
            $haystack = strtolower($e->getMessage() . ' ' . ($e->getPrevious()?->getMessage() ?? ''));
            $connectionSignals = [
                'connection refused',
                'sqlstate[hy000] [2002]',
                'sqlstate[hy000] [1040]',
                'sqlstate[08006]',
                'server has gone away',
                'no connection could be made',
                'could not find driver',
                'too many connections',
            ];
            $isConnectionFailure = false;
            foreach ($connectionSignals as $signal) {
                if (str_contains($haystack, $signal)) {
                    $isConnectionFailure = true;
                    break;
                }
            }
            if (!$isConnectionFailure) {
                return null;
            }

            try {
                \Log::error('Database unavailable', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            } catch (\Throwable $ignored) {
            }

            $payload = [
                'success' => false,
                'message' => 'The system is temporarily unavailable. Please click OK to sign out, then try logging in again in a few minutes.',
                'force_logout' => true,
                'database_unavailable' => true,
            ];

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json($payload, 503);
            }

            return response()->view('errors.database-unavailable', [], 503);
        });

        // Handle exceptions gracefully
        $exceptions->render(function (Throwable $e, $request) {
            if ($e instanceof \Illuminate\Session\TokenMismatchException
                || $e instanceof \Illuminate\Auth\AuthenticationException) {
                return null;
            }

            // Log the exception
            \Log::error('Exception occurred', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            // For AJAX requests, return JSON response
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'error' => config('app.debug') ? [
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ] : null,
                ], 500);
            }

            // For web requests, let Laravel handle it normally
            return null;
        });
    })->create();
