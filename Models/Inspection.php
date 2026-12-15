<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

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
}
