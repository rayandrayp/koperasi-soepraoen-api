<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Exceptions\BusinessException;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\Bridging\AuthenticateIntegrationClient;
use App\Http\Middleware\Bridging\EnsureBridgingEnabled;
use App\Http\Middleware\Bridging\EnsureBridgingScope;
use App\Http\Middleware\Bridging\LimitRejectedCalls;
use App\Http\Middleware\Bridging\LogBridgingAccess;
use App\Http\Middleware\Bridging\RestrictIntegrationIp;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
        then: function () {
            Route::middleware('bridging')->prefix('api/bridging/v1')->name('bridging.')->group(base_path('routes/bridging.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->api(prepend: [AssignRequestId::class], append: [SecurityHeaders::class]);

        // API bridging PUSKOPAD: tanpa sesi/cookie. Log akses di luar pemeriksaan token agar penolakan pun tercatat.
        $middleware->group('bridging', [
            AssignRequestId::class,
            SecurityHeaders::class,
            LimitRejectedCalls::class,
            LogBridgingAccess::class,
            EnsureBridgingEnabled::class,
            AuthenticateIntegrationClient::class,
            RestrictIntegrationIp::class,
            ThrottleRequests::class.':bridging',
            SubstituteBindings::class,
        ]);

        $middleware->alias([
            'bridging.scope' => EnsureBridgingScope::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'password.changed' => EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Penolakan aturan bisnis adalah jawaban normal; hanya gangguan (5xx) yang masuk log.
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof BusinessException && $e->status < 500);

        $exceptions->render(new ApiExceptionRenderer);
    })->create();
