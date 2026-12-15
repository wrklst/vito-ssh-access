<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Models\SshKey;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Brings the keys of Vito's own SSH Keys page into the plugin's list, so nobody has to type again what Vito knows.
 *
 * It runs whenever the list is shown. It reads Vito's table and writes only what changed, so running it again
 * changes nothing. A key is the same key by its material: one that is here already is linked, not added twice.
 * Vito's table is only read. Which key may log in where is never taken from Vito: see hints().
 */
class VitoSync
{
    /**
     * Vito's keys that cannot be used here, with the reason. They are told, not stored.
     *
     * @var list<array{vito_key_id: int, name: string, owner: ?string, reason: string}>
     */
    private array $unusable = [];

    /**
     * Which of Vito's keys are which key here. Several of Vito's rows can hold the same key.
     *
     * @var array<int, int> ID in Vito's table => ID of the key here
     */
    private array $linked = [];

    private bool $ran = false;

    public function run(): self
    {
        if ($this->ran) {
            return $this;
        }

        $this->ran = true;

        try {
            $this->sync();
        } catch (Throwable $exception) {
            // The list of keys is still worth showing without what Vito has.
            report($exception);
        }

        return $this;
    }

    /**
     * @return list<array{vito_key_id: int, name: string, owner: ?string, reason: string}>
     */
    public function unusable(): array
    {
        return $this->run()->unusable;
    }

    /**
     * Where Vito's own records say a key was deployed: IDs of servers by ID of the key here. A hint and nothing
     * more. Vito's table has one row per key and server and overwrites its Linux user, so the account is not
     * read from it at all, and no grant is ever made from it. What is in the accounts, an inspection tells.
     *
     * @return array<int, list<int>>
     */
    public function hints(): array
    {
        $this->run();

        if ($this->linked === []) {
            return [];
        }

        $hints = [];

        try {
            foreach (DB::table('server_ssh_keys')->whereIn('ssh_key_id', array_keys($this->linked))->get(['server_id', 'ssh_key_id']) as $row) {
                $hints[$this->linked[(int) $row->ssh_key_id]][] = (int) $row->server_id;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return array_map(fn (array $servers): array => array_values(array_unique($servers)), $hints);
    }

    private function sync(): void
    {
        $keys = AccessKey::query()->get()->keyBy('fingerprint');
        $seen = [];

        // Keys that were deleted in Vito are not in this list: Vito only marks them as deleted.
        $vitoKeys = SshKey::query()->orderBy('id')->get();
        // Looked up by ID: the user a key belonged to can be gone.
        $owners = User::query()->whereIn('id', $vitoKeys->pluck('user_id')->unique()->all())->pluck('name', 'id');

        foreach ($vitoKeys as $theirs) {
            $name = trim((string) $theirs->name) === '' ? "Key {$theirs->id}" : mb_substr(trim((string) $theirs->name), 0, 100);
            $owner = $owners[$theirs->user_id] ?? null;

            try {
                // Vito stores the key encrypted; a row that cannot be read with this installation's key throws.
                $parsed = PublicKey::parse((string) $theirs->public_key);
            } catch (InvalidArgumentException $exception) {
                $this->unusable[] = ['vito_key_id' => (int) $theirs->id, 'name' => $name, 'owner' => $owner, 'reason' => $exception->getMessage()];

                continue;
            } catch (Throwable) {
                $this->unusable[] = ['vito_key_id' => (int) $theirs->id, 'name' => $name, 'owner' => $owner, 'reason' => 'Vito cannot read the key it stored.'];

                continue;
            }

            $fingerprint = $parsed->fingerprint();
            $ours = $keys->get($fingerprint);

            if ($ours === null) {
                $ours = $this->create($theirs, $parsed, $name, $owner);
                $keys->put($fingerprint, $ours);
            }

            $this->linked[(int) $theirs->id] = $ours->id;

            // The first of Vito's rows with this key is the one the entry is linked to and named after.
            if (isset($seen[$ours->id])) {
                continue;
            }

            $seen[$ours->id] = true;
            $this->link($ours, (int) $theirs->id, $name, $owner);
        }

        // Deleted in Vito: the entry stays, with its grants, as a key of the plugin alone. The keys on the servers
        // are not Vito's to take away by deleting a row, and a grant is only ever ended by revoking it.
        foreach ($keys as $ours) {
            if ($ours->isInVito() && ! isset($seen[$ours->id])) {
                $ours->update(['vito_key_id' => null]);
                Event::record('key.unlinked', null, $ours, detail: 'It keeps its grants and can be deleted here once it has none.');
            }
        }
    }

    private function create(SshKey $theirs, PublicKey $parsed, string $name, ?string $owner): AccessKey
    {
        try {
            $key = AccessKey::query()->create([
                'name' => $name,
                'type' => $parsed->type,
                'material' => $parsed->material,
                'comment' => $parsed->comment,
                'fingerprint' => $parsed->fingerprint(),
                'created_by' => $theirs->user_id,
                'vito_key_id' => $theirs->id,
                'vito_name' => $name,
                'vito_owner' => $owner,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request took the same key over a moment ago.
            return AccessKey::query()->where('fingerprint', $parsed->fingerprint())->firstOrFail();
        }

        Event::record('key.synced', null, $key, detail: "From Vito's SSH keys".($owner === null ? '' : ", where it belongs to {$owner}").'.');

        return $key;
    }

    /**
     * Keep the link and what Vito calls the key up to date. A key that was taken over from Vito follows its name
     * there; a key that was added here under a name of its own keeps that name.
     */
    private function link(AccessKey $ours, int $vitoKeyId, string $name, ?string $owner): void
    {
        $changes = array_filter([
            'vito_key_id' => $ours->vito_key_id === $vitoKeyId ? null : $vitoKeyId,
            'vito_name' => $ours->vito_name === $name ? null : $name,
            'name' => $ours->vito_name !== null && $ours->name === $ours->vito_name && $ours->name !== $name ? $name : null,
        ], fn (mixed $value): bool => $value !== null);

        if ($ours->vito_owner !== $owner) {
            $changes['vito_owner'] = $owner;
        }

        if ($changes !== []) {
            $ours->update($changes);
        }
    }
}
