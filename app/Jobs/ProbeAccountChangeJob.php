<?php

namespace App\Jobs;

use App\Services\NodeAutomation\ProbeAccountChange;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProbeAccountChangeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 120;
    public $timeout = 480;
    public $maxExceptions = 2;

    public function __construct(public int $permissionGroupId, public string $token)
    {
        $this->onConnection('node_automation')->onQueue('node_automation');
    }

    public function handle(ProbeAccountChange $change): void
    {
        if (!$change->advance($this->permissionGroupId, $this->token)) $this->release(10);
    }

    public function failed(?\Throwable $exception): void
    {
        app(ProbeAccountChange::class)->fail($this->permissionGroupId, $this->token, '验证未完成，请稍后重试');
    }
}
