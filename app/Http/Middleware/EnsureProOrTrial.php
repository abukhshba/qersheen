<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gates Pro/AI endpoints: passes only during an active trial or Pro subscription. */
class EnsureProOrTrial
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $this->subscriptions->hasProAccess($user)) {
            return ApiResponse::error(
                'انتهت الفترة التجريبية. اشترك في قرشين برو لاستخدام مزايا الذكاء الاصطناعي.',
                403,
                code: 'subscription_required',
            );
        }

        return $next($request);
    }
}
