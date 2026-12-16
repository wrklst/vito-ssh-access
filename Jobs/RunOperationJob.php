<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Jobs;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Operator;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class RunOperationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Waiting for its turn puts the job back in the queue; that is not a failed attempt. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $operationId)
    {
        $this->onQueue('ssh');
    }

    public function handle(Operator $operator): void
    {
        $operation = Operation::query()->find($this->operationId);

        if ($operation === null || $operation->status !== Operation::QUEUED) {
            return;
        }

        // One operation at a time on a server, in the order they were asked for, whatever the number of queue
        // workers: a grant and a revoke of the same key must not overtake each other, and two scripts must not
        // rewrite the same authorized_keys at once.
        $first = Operation::query()->where('server_id', $operation->server_id)->whereIn('status', [Operation::QUEUED, Operation::RUNNING])->orderBy('id')->get()
            ->first(fn (Operation $other): bool => $other->isOpen());
        $lock = Cache::lock("ssh-access:server:{$operation->server_id}", 1200);

        if ($first !== null && $first->id !== $operation->id) {
            $this->release(5);

            return;
        }

        if (! $lock->get()) {
            $this->release(5);

            return;
        }

        try {
            $operation->update(['status' => Operation::RUNNING, 'started_at' => now()]);
            $operator->run($operation);
        } finally {
            $lock->release();
        }

        app(Everywhere::class)->follow($operation->refresh());
    }

    /**
     * How long an operation may wait for its turn.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function failed(): void
    {
        $operation = Operation::query()->find($this->operationId);

        if ($operation !== null && in_array($operation->status, [Operation::QUEUED, Operation::RUNNING], true)) {
            app(Operator::class)->lost($operation);
        }
    }
}
