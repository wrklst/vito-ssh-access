<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of the audit trail: who asked for what, and how it ended. Lines are only ever added.
 *
 * @property int $id
 * @property ?int $user_id
 * @property ?string $user_name
 * @property string $action
 * @property ?int $key_id
 * @property ?string $key_name
 * @property ?string $fingerprint
 * @property ?int $server_id
 * @property ?string $server_name
 * @property ?int $project_id
 * @property ?string $linux_user
 * @property ?string $detail
 * @property ?Carbon $created_at
 */
class Event extends Model
{
    public const null UPDATED_AT = null;

    /** What the actions are called where people read them. */
    public const array LABELS = [
        'key.added' => 'Key added',
        'key.deleted' => 'Key deleted',
        'key.synced' => 'Key taken over from Vito',
        'key.unlinked' => 'Key deleted in Vito, kept here',
        'grant.requested' => 'Access granted',
        'grant.adopted' => 'Existing key taken over as a grant',
        'grant.active' => 'Key is in the account',
        'grant.failed' => 'Key could not be put into the account',
        'revoke.requested' => 'Access revoked',
        'revoke.done' => 'Key is out of the account',
        'revoke.failed' => 'Key could not be taken out of the account',
        'key.default' => 'Made a default key',
        'key.not_default' => 'No longer a default key',
        'grant.dropped' => 'Access dropped, the account does not exist',
        'grant.forgotten' => 'Grant dropped with its server',
        'remove.requested' => 'Removal of a key without a grant asked for',
        'remove.done' => 'Key without a grant is out of the account',
        'remove.failed' => 'Key without a grant could not be taken out',
    ];

    protected $table = SchemaManager::EVENTS;

    protected $guarded = [];

    public static function record(string $action, ?User $user = null, ?AccessKey $key = null, ?Server $server = null, ?string $linuxUser = null, ?string $detail = null): self
    {
        return self::query()->create([
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'action' => $action,
            'key_id' => $key?->id,
            'key_name' => $key?->name,
            'fingerprint' => $key?->fingerprint,
            'server_id' => $server?->id,
            'server_name' => $server?->name,
            'project_id' => $server?->project_id,
            'linux_user' => $linuxUser,
            'detail' => $detail,
        ]);
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }
}
