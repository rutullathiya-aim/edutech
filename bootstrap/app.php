<?php

use App\Http\Middleware\EnsureContactIsVerified;
use App\Http\Middleware\EnsureSessionVersionIsCurrent;
use App\Http\Middleware\RefreshSignedInMarker;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCurrentSchool;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('web')->group(base_path('routes/marketing.php'));
        },
    )
    // Listeners are registered explicitly via Event::subscribe() in AppServiceProvider; discovery would register them a second time.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->authenticateSessions();
        $middleware->trustHosts(at: fn (): array => array_values(array_map(
            static fn (string $host): string => '^'.preg_quote($host).'$',
            array_filter([config('app.app_domain'), config('app.marketing_domain')]),
        )), subdomains: false);
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [RefreshSignedInMarker::class, EnsureSessionVersionIsCurrent::class]);
        $middleware->redirectUsersTo(fn (): string => route('schools.index'));
        $middleware->alias([
            'tenant' => SetCurrentSchool::class,
            'verified.contact' => EnsureContactIsVerified::class,
        ]);
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: SetCurrentSchool::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
