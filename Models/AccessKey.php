<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Models;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The public key of a person, or of a purpose such as a deployment, that can be given access to servers.
 *
 * @property int $id
 * @property string $name
 * @property string $type
 * @property string $material
 * @property string $comment
 * @property string $fingerprint
 * @property ?int $created_by
 * @property ?Carbon $created_at
 */
class AccessKey extends Model
{
    protected $table = SchemaManager::KEYS;

    protected $guarded = [];

    /**
     * @return HasMany<Grant, covariant $this>
     */
    public function grants(): HasMany
    {
        return $this->hasMany(Grant::class, 'key_id');
    }

    /**
     * The key as it was checked when it was added. Parsed again from what is stored, so a row that was changed
     * behind the plugin's back cannot get an unchecked line onto a server.
     */
    public function publicKey(): PublicKey
    {
        return PublicKey::parse(rtrim("{$this->type} {$this->material} {$this->comment}"));
    }
}
