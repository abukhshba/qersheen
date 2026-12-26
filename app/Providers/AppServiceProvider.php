<?php

namespace App\Providers;

use App\Services\Ai\AiProvider;
use App\Services\Ai\MockAiProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Provider-agnostic AI: add a case per vendor adapter that implements AiProvider.
        $this->app->bind(AiProvider::class, fn ($app) => match (config('qershen.ai.driver')) {
            'mock' => $app->make(MockAiProvider::class),
            default => throw new InvalidArgumentException('Unsupported AI_DRIVER: '.config('qershen.ai.driver')),
        });
    }

    public function boot(): void
    {
        // Keep MySQL's session clock aligned with Africa/Cairo (incl. DST) without needing
        // MySQL's named time-zone tables, which shared hosts usually don't load.
        // Set at runtime (not in config/database.php) so the offset follows DST and survives config:cache;
        // Laravel's MySQL connector runs "SET time_zone" with it on the first real connect.
        $offset = now(config('app.timezone'))->format('P');
        foreach (['mysql', 'mariadb'] as $connection) {
            config(["database.connections.{$connection}.timezone" => $offset]);
        }

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('ai', fn (Request $request) => Limit::perHour(config('qershen.ai.rate_limit_per_hour'))->by('ai:'.$request->user()?->id));
    }
}
