<?php

namespace App\Jobs;

use App\Services\Insights\Run;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** The weekly run and the Refresh button. Unique whatever its kind: a second one is dropped while one waits or runs. */
class RunInsights implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** A failed run is recorded and waits for Refresh or next week. */
    public int $tries = 1;

    /** Below the queue's retry_after (90 s), or a slow run would be handed out twice. */
    public int $timeout = 80;

    /** The lock frees itself after this long if a worker dies with it. */
    public int $uniqueFor = 600;

    public function __construct(public string $kind = 'weekly') {}

    public function handle(): void
    {
        // Jobs queued while the worker was down all run when it returns: one good weekly run a week is enough.
        if ($this->kind === 'weekly' && Run::doneThisWeek()) {
            return;
        }
        Run::execute($this->kind);
    }

    public function failed(?Throwable $e): void
    {
        Run::fail($e?->getMessage());
    }
}
