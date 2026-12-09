<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use App\Console\Commands\LoginIdentityPreflightCommand;
use App\Console\Commands\SchoolProfileBackfillCommand;
use App\Console\Commands\MySqlSchemaIntegrityPreflightCommand;
use App\Console\Commands\LocalDataIntegrityPreflightCommand;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

if (! class_exists(NiskalaEnsureFrontendRequestsAreStateful::class, false)) {
    class NiskalaEnsureFrontendRequestsAreStateful extends \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful
    {
        public function handle($request, $next)
        {
            $routeMiddleware = $request->route()?->gatherMiddleware() ?? [];
    
            // Routes that explicitly include the web group already decrypt cookies
            // and start the session. Do not run Sanctum's stateful cookie/session
            // pipeline a second time for those routes.
            if (in_array('web', $routeMiddleware, true)) {
                return $next($request);
            }
    
            return parent::handle($request, $next);
        }
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([
        LoginIdentityPreflightCommand::class,
        SchoolProfileBackfillCommand::class,
        MySqlSchemaIntegrityPreflightCommand::class,
        LocalDataIntegrityPreflightCommand::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Cloudflare -> Nginx -> PHP-FPM: honor the forwarded HTTPS scheme so
        // Livewire assets and /livewire/update use the public HTTPS origin.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
        $middleware->statefulApi();
        $middleware->api(replace: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class => \NiskalaEnsureFrontendRequestsAreStateful::class,
        ]);
        $middleware->alias([
            'tenant' => \App\Http\Middleware\IdentifyTenant::class,
            'prevent_reinstall' => \App\Http\Middleware\PreventReinstallation::class,
            'installer_bootstrap' => \App\Http\Middleware\AuthorizeInstallerBootstrap::class,
            'license' => \App\Http\Middleware\EnsureLicenseActive::class,
            'active.user' => \App\Http\Middleware\EnsureActiveUser::class,
        ]);
        $middleware->priority([
            \Illuminate\Auth\Middleware\Authenticate::class,
            \App\Http\Middleware\IdentifyTenant::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
