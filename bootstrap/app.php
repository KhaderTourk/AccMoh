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
        apiPrefix: 'api',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\CompressResponse::class);
        $middleware->web(append: [
            \App\Http\Middleware\NormalizeDisplayDates::class,
            \App\Http\Middleware\KeepListQueryOnRedirect::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\NormalizeDisplayDates::class,
        ]);
        // Bind the tenant before route-model binding so {client}, {payment}... resolve inside the tenant only.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\EnsureApiTenant::class,
        );
        $middleware->alias([
            'cp.auth' => \App\Http\Middleware\EnsureCpAuth::class,
            'cp.permission' => \App\Http\Middleware\CheckPermission::class,
            'cp.check' => \App\Http\Middleware\CheckCpPermission::class,
            'cp.business' => \App\Http\Middleware\EnsureBusinessModule::class,
            'api.tenant' => \App\Http\Middleware\EnsureApiTenant::class,
            'api.permission' => \App\Http\Middleware\ApiPermission::class,
            'api.journal' => \App\Http\Middleware\RecordApiOperation::class,
            'super.auth' => \App\Http\Middleware\EnsurePlatformAdmin::class,
            'locale' => \App\Http\Middleware\SetLocale::class,
            'locale.from.url' => \App\Http\Middleware\SetLocaleFromUrl::class,
            'localize' => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRoutes::class,
            'localizationRedirect' => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            'localeSessionRedirect' => \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            'localeCookieRedirect' => \Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect::class,
            'localeViewPath' => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Expired/stale CSRF token (old login tab, back button after logout, super-admin
        // logout in another tab...). Instead of the bare "419 Page Expired" page, send the
        // user back to a fresh form with a clear message so a second try just works.
        $exceptions->render(function (\Illuminate\Session\TokenMismatchException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            // Logout with an expired token: the intent is clear, finish the logout.
            if ($request->is('cp/logout', 'super/logout')) {
                \Illuminate\Support\Facades\Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route($request->is('super/*') ? 'super.login' : 'cp.login');
            }

            $request->session()->regenerateToken();
            $message = 'انتهت صلاحية الصفحة. أعد المحاولة الآن.';

            if ($request->is('cp/login', 'super/login')) {
                return redirect()->route($request->is('super/*') ? 'super.login' : 'cp.login')
                    ->withInput($request->only('email'))
                    ->withErrors(['email' => $message]);
            }

            return back()
                ->withInput($request->except('password', 'password_confirmation', '_token'))
                ->withErrors(['csrf' => $message]);
        });
    })->create();
