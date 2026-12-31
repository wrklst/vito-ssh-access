<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the last look at a server found in the authorized_keys of its accounts.
 *
 * @property int $id
 * @property int $server_id
 * @property ?array<string, array{state: string, error: ?string, keys: list<array{line: int, type: string, material: string, fingerprint: string, comment: string, options: string}>}> $accounts
 * @property ?Carbon $inspected_at
 * @property ?string $vito_keys What Vito's own keys for the server were at the look (VitoKeys::signature).
 */
class Inspection extends Model
{
    /** The file was read. */
    public const string READ = 'read';

    /** The account has no authorized_keys. */
    public const string MISSING = 'missing';

    /** The account could not be asked. */
    public const string FAILED = 'failed';

    protected $table = SchemaManager::INSPECTIONS;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['accounts' => 'array', 'inspected_at' => 'datetime'];
    }

    /**
     * Whether Vito's own keys for the server changed since the look, so that a key it found may be judged wrongly:
     * Vito's former key as unknown, its new one as missing. A look from before this was kept counts as changed.
     */
    public function vitoKeysChanged(Server $server): bool
    {
        return $this->vito_keys !== VitoKeys::signature($server);
    }
}
