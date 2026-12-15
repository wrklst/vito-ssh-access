<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One key may log in as one Linux user on one server. There is one row for each of these, which is the whole
 * point: Vito's own table has one user per key and server and overwrites it.
 *
 * @property int $id
 * @property int $key_id
 * @property int $server_id
 * @property string $linux_user
 * @property string $status
 * @property ?string $last_error
 * @property ?int $granted_by
 * @property ?Carbon $confirmed_at
 * @property ?Carbon $created_at
 * @property ?AccessKey $key
 * @property ?Server $server
 */
class Grant extends Model
{
    /** Asked for; the key is on its way to the server. */
    public const string PENDING = 'pending';

    /** The server confirmed that the key is in the account. */
    public const string ACTIVE = 'active';

    /** The key could not be put into the account. Whether it is there is not known. */
    public const string FAILED = 'failed';

    /** Asked to be taken away. Until the server confirms it the key has to be taken for active. */
    public const string REMOVING = 'removing';

    protected $table = SchemaManager::GRANTS;

    protected $guarded = [];

    /**
     * @return BelongsTo<AccessKey, covariant $this>
     */
    public function key(): BelongsTo
    {
        return $this->belongsTo(AccessKey::class, 'key_id');
    }

    /**
     * @return BelongsTo<Server, covariant $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime'];
    }
}
