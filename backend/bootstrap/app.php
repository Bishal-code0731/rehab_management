<?php

use App\Http\Middleware\EnsureAccountSecured;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\RejectInvalidUtf8;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCurrentRehab;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->statefulApi();
        // The API never redirects to a login page: signed-out requests get a JSON 401 (see the exception handler).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : rtrim(config('app.frontend_url'), '/').'/login');
        $middleware->append(SecurityHeaders::class);
        $middleware->appendToGroup('api', RejectInvalidUtf8::class);
        $middleware->throttleApi('api');
        // Load balancer / reverse proxy: set TRUSTED_PROXIES (read by config/trustedproxy.php) so rate limits, lockout
        // and audit logs see each visitor's real IP instead of the balancer's.
        $middleware->alias([
            'rehab' => SetCurrentRehab::class,
            'platform' => EnsurePlatformAdmin::class,
            'secured' => EnsureAccountSecured::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
        ]);
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            EnsureFrontendRequestsAreStateful::class,
            AuthenticatesRequests::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            AuthenticatesSessions::class,
            SetCurrentRehab::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $json = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        $exceptions->render(function (ValidationException $e, Request $request) use ($json) {
            if ($json($request)) {
                return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?? 'The given data was invalid.', 'errors' => $e->errors()], 422);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($json) {
            if ($json($request)) {
                return response()->json(['success' => false, 'message' => 'Please sign in to continue.'], 401);
            }
        });
        $exceptions->render(function (UnauthorizedException $e, Request $request) use ($json) {
            if ($json($request)) {
                return response()->json(['success' => false, 'message' => 'You do not have permission for this action.'], 403);
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($json) {
            if ($json($request)) {
                return response()->json(['success' => false, 'message' => $e->getPrevious() instanceof ModelNotFoundException ? 'Record not found.' : 'Not found.'], 404);
            }
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($json) {
            if ($json($request)) {
                $status = $e->getStatusCode();
                $message = match ($status) {
                    419 => 'Your session expired. Please refresh and try again.',
                    429 => 'Too many tries in a short time. Please wait a minute and try again.',
                    default => $e->getMessage() ?: 'Request could not be completed.',
                };

                return response()->json(['success' => false, 'message' => $message], $status, $e->getHeaders());
            }
        });
        $exceptions->render(function (DomainException $e, Request $request) use ($json) {
            if ($json($request)) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }
        });
        $exceptions->render(function (Throwable $e, Request $request) use ($json) {
            if ($json($request) && ! config('app.debug')) {
                return response()->json(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
            }
        });
    })->create();
