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
 * @property ?int $vito_key_id
 * @property ?string $vito_name
 * @property ?string $vito_owner
 * @property ?Carbon $default_since Since when it is given to new servers and sites by itself.
 * @property ?int $default_by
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
     * Whether the key is on Vito's own SSH Keys page right now. Such a key comes back by itself as long as it is
     * there, so it is deleted there and not here.
     */
    public function isInVito(): bool
    {
        return $this->vito_key_id !== null;
    }

    public function isDefault(): bool
    {
        return $this->default_since !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['default_since' => 'datetime'];
    }

    /**
     * Where the key comes from, in a few words, for the list of keys. Null for a key that was only ever added here.
     */
    public function origin(): ?string
    {
        if ($this->vito_name === null) {
            return null;
        }

        $owner = $this->vito_owner === null ? '' : " of {$this->vito_owner}";

        return match (true) {
            ! $this->isInVito() => "Was \"{$this->vito_name}\"{$owner} in Vito's SSH keys and was deleted there",
            $this->vito_name === $this->name => "From Vito's SSH keys{$owner}",
            default => "In Vito's SSH keys as \"{$this->vito_name}\"{$owner}",
        };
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
