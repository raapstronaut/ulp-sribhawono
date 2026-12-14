<?php

use App\Http\Middleware\EnsureActiveAdmin;
use App\Http\Middleware\EnsureFieldAccount;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Services\Pasila\FieldP0AccessDenied;
use App\Services\Work\WorkflowConflictException;
use App\Support\FeatureAccessDenied;
use App\Support\FeatureSchemaUnavailable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxy tepercaya dibaca per request dari config('app.trusted_proxies'); bawaan '*' = perilaku lama.
        $middleware->replace(TrustProxies::class, TrustConfiguredProxies::class);

        $middleware->redirectGuestsTo(fn (Request $request) => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => route('admin.dashboard'));
        $middleware->alias([
            'admin' => EnsureActiveAdmin::class,
            'field' => EnsureFieldAccount::class,
        ]);
        // Tolak non-admin sebelum route model binding agar keberadaan data tidak bocor (403, bukan 404).
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureActiveAdmin::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureFieldAccount::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Konflik workflow: kesalahan pengguna (bukan galat server); API 409, Web Admin kembali dengan pesan.
        $exceptions->dontReport(WorkflowConflictException::class);
        $exceptions->render(function (WorkflowConflictException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $errors = ['workflow' => [$e->getMessage()]];
                if ($e->errorCode !== null) {
                    $errors['code'] = [$e->errorCode];
                }

                return response()->json(array_filter([
                    'message' => $e->getMessage(),
                    'errors' => $errors,
                    // WP-04: keadaan WO terbaru agar klien offline dapat memuat ulang dengan benar.
                    'current' => $e->context === [] ? null : $e->context,
                ], fn ($value) => $value !== null), 409);
            }

            return back()->withInput()->withErrors(['workflow' => $e->getMessage()]);
        });

        // Skema fitur belum dipasang tetapi klien mengirim datanya → 503 yang dapat dipulihkan (bukan dibuang).
        $exceptions->dontReport(FeatureSchemaUnavailable::class);
        $exceptions->render(function (FeatureSchemaUnavailable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['code' => [$e->errorCode]],
                ], 503, ['Retry-After' => '3600']);
            }

            return back()->withInput()->withErrors(['workflow' => $e->getMessage()]);
        });

        // Fitur belum aktif / akun tidak berwenang (WP-06+) → 403 dengan kode mesin.
        $exceptions->dontReport(FeatureAccessDenied::class);
        $exceptions->render(function (FeatureAccessDenied $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['code' => [$e->errorCode]],
                ], 403);
            }

            return back()->withInput()->withErrors(['workflow' => $e->getMessage()]);
        });

        // P0 lapangan (WP-03): kewenangan atau flag rollout belum aktif → 403 dengan kode mesin.
        $exceptions->dontReport(FieldP0AccessDenied::class);
        $exceptions->render(function (FieldP0AccessDenied $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['code' => [$e->errorCode]],
                ], 403);
            }

            return back()->withInput()->withErrors(['workflow' => $e->getMessage()]);
        });
    })->create();
