<?php

namespace MahmoudMhamed\DbLens\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use MahmoudMhamed\DbLens\Services\Transfers;

/** Runs one background export or import. Never retried: an import isn't safe to repeat. */
class RunTransfer implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public string $dbConnection, public string $transferId)
    {
        $this->timeout = (int) config('dblens.background.timeout', 3600);
    }

    public function handle(Transfers $transfers): void
    {
        // Matters when there is no worker and this runs at the end of a request.
        @set_time_limit($this->timeout);
        ignore_user_abort(true);

        $transfers->run($this->dbConnection, $this->transferId);
    }

    public function failed(?\Throwable $e): void
    {
        app(Transfers::class)->fail($this->dbConnection, $this->transferId, $e?->getMessage());
    }
}
