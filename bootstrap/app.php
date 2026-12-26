<?php

use App\Http\Middleware\EnsureProOrTrial;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['pro' => EnsureProOrTrial::class]);
        // Token-based API: never redirect unauthenticated API calls to a login page.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($isApi);

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return match (true) {
                $e instanceof ValidationException => ApiResponse::error('البيانات المدخلة غير صحيحة', 422, $e->errors(), 'validation_failed'),
                $e instanceof AuthenticationException => ApiResponse::error('يجب تسجيل الدخول أولاً', 401, code: 'unauthenticated'),
                $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => ApiResponse::error($e->getMessage() && $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : 'غير مسموح لك بهذا الإجراء', 403, code: 'forbidden'),
                $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => ApiResponse::error('العنصر المطلوب غير موجود', 404, code: 'not_found'),
                $e instanceof MethodNotAllowedHttpException => ApiResponse::error('طريقة الطلب غير مدعومة', 405, code: 'method_not_allowed'),
                $e instanceof ThrottleRequestsException => ApiResponse::error('طلبات كثيرة. حاول تاني بعد شوية.', 429, code: 'too_many_requests'),
                $e instanceof HttpExceptionInterface => ApiResponse::error($e->getMessage() ?: 'حدث خطأ', $e->getStatusCode(), code: 'http_error'),
                default => config('app.debug') ? null : ApiResponse::error('حدث خطأ غير متوقع. حاول مرة أخرى.', 500, code: 'server_error'),
            };
        });
    })->create();
