<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Ai\AiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Pre-generates the weekly summary so the app opens instantly (see routes/console.php schedule). */
class WarmWeeklySummary implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $userId) {}

    public function handle(AiService $ai): void
    {
        if ($user = User::find($this->userId)) {
            $ai->weeklySummary($user, fresh: true);
        }
    }
}
