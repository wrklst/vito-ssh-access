<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something that is to be done on a server, or was: put a key into an account, take it out, read the accounts.
 * The operations of one server run strictly one after the other, in the order they were asked for.
 *
 * @property int $id
 * @property int $server_id
 * @property string $type
 * @property ?int $grant_id
 * @property ?int $key_id
 * @property ?string $linux_user
 * @property ?int $user_id
 * @property string $status
 * @property ?string $result
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $created_at
 */
class Operation extends Model
{
    public const string GRANT = 'grant';

    public const string REVOKE = 'revoke';

    /** Take a key out of an account that has no grant for it: a leftover found by an inspection. */
    public const string REMOVE = 'remove';

    public const string INSPECT = 'inspect';

    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    protected $table = SchemaManager::OPERATIONS;

    protected $guarded = [];

    /**
     * Whether the operation still waits for its turn or runs. One that has waited or run for longer than it can
     * take counts as lost, so a worker that died cannot hold up a server for good: every script here is done in
     * seconds, and an inspection of many accounts in a few minutes.
     */
    public function isOpen(): bool
    {
        return match ($this->status) {
            self::QUEUED => $this->created_at === null || $this->created_at->gt(now()->subHours(6)),
            self::RUNNING => $this->started_at === null || $this->started_at->gt(now()->subMinutes(20)),
            default => false,
        };
    }

    /**
     * What the outside is told: an operation that was lost did not succeed.
     */
    public function shownStatus(): string
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true) && ! $this->isOpen() ? self::FAILED : $this->status;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }
}
