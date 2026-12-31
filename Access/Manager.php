<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Jobs\RunOperationJob;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Scripts;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Everything the page and the API can ask for. Nothing in here talks to a server: it checks what was asked,
 * writes it down, and queues the work, which then runs one operation at a time per server (see RunOperationJob).
 *
 * Who may ask is decided by the callers, with Vito's own rules; what may be asked is decided here.
 */
class Manager
{
    /**
     * @throws Refused
     */
    public function addKey(?User $user, string $name, string $publicKey): AccessKey
    {
        $name = trim($name);

        // The name is shown and written to the trail, never to a server.
        if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new Refused('Give the key a name of up to 100 characters: whose it is or what it is for.');
        }

        try {
            $parsed = PublicKey::parse($publicKey);
        } catch (InvalidArgumentException $exception) {
            throw new Refused($exception->getMessage());
        }

        $existing = AccessKey::query()->where('fingerprint', $parsed->fingerprint())->first();

        if ($existing !== null) {
            throw new Refused("This key is already here as \"{$existing->name}\".", 409);
        }

        try {
            $key = AccessKey::query()->create([
                'name' => $name,
                'type' => $parsed->type,
                'material' => $parsed->material,
                'comment' => $parsed->comment,
                'fingerprint' => $parsed->fingerprint(),
                'created_by' => $user?->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new Refused('This key is already here.', 409);
        }

        Event::record('key.added', $user, $key);

        return $key;
    }

    /**
     * A key can only go when it has no access left anywhere, also on servers the person asking cannot see:
     * deleting it otherwise would leave keys on servers that nothing lists any more.
     *
     * @throws Refused
     */
    public function deleteKey(?User $user, AccessKey $key): void
    {
        if ($key->grants()->exists()) {
            throw new Refused("\"{$key->name}\" still has access to servers. Revoke it everywhere first.", 409);
        }

        // It would be back with the next look at Vito's list.
        if ($key->isInVito()) {
            throw new Refused("\"{$key->name}\" comes from Vito's own SSH keys. Delete it there; here it then stays only as long as it has grants or until it is deleted.", 409);
        }

        Event::record('key.deleted', $user, $key);
        $key->delete();
    }

    /**
     * Let a key log in as a Linux user of a server. A grant that failed before is tried again.
     *
     * @param  bool  $adopt  The key was found in the account by an inspection and is taken over.
     *
     * @throws Refused
     */
    public function grant(?User $user, AccessKey $key, Server $server, string $linuxUser, bool $adopt = false): Operation
    {
        $this->assertAccount($server, $linuxUser);

        // Vito's key is in the accounts already and has to stay out of these books: what is granted here can be
        // revoked here.
        if (VitoKeys::isOwn($server, $key->material)) {
            throw new Refused('This is the key Vito itself logs in to the server with. It is not managed here.');
        }

        return DB::transaction(function () use ($user, $key, $server, $linuxUser, $adopt): Operation {
            $grant = Grant::query()->where(['key_id' => $key->id, 'server_id' => $server->id, 'linux_user' => $linuxUser])->lockForUpdate()->first();

            if ($grant !== null && $grant->status === Grant::REMOVING) {
                throw new Refused("The access of \"{$key->name}\" as {$linuxUser} is being revoked. Grant it again when that is done.", 409);
            }

            if ($grant !== null && $this->openOperation($grant) !== null) {
                throw new Refused("\"{$key->name}\" is already on its way to {$linuxUser}.", 409);
            }

            // Asking again for what is there has the server confirm it again: the script changes nothing when
            // the key is in the account.
            if ($grant === null) {
                $grant = Grant::query()->create(['key_id' => $key->id, 'server_id' => $server->id, 'linux_user' => $linuxUser, 'status' => Grant::PENDING, 'granted_by' => $user?->id]);
                Event::record($adopt ? 'grant.adopted' : 'grant.requested', $user, $key, $server, $linuxUser);
            } else {
                $grant->update(['status' => $grant->status === Grant::ACTIVE ? Grant::ACTIVE : Grant::PENDING, 'last_error' => null]);
                Event::record('grant.requested', $user, $key, $server, $linuxUser, 'Asked for again.');
            }

            return $this->queue($server, Operation::GRANT, $user, $grant, $key, $linuxUser);
        });
    }

    /**
     * Take a grant away. The row stays until the server confirmed that the key is out of the account.
     *
     * @throws Refused
     */
    public function revoke(?User $user, Grant $grant): Operation
    {
        $server = $grant->server;
        $key = $grant->key;

        if ($server === null || $key === null) {
            throw new Refused('The server or the key of this grant no longer exists.', 404);
        }

        // Cannot happen through grant(); it is checked again where a key would be taken out.
        if (VitoKeys::isOwn($server, $key->material)) {
            throw new Refused('This is the key Vito itself logs in to the server with. It is never removed.');
        }

        return DB::transaction(function () use ($user, $grant, $server, $key): Operation {
            $open = $this->openOperation($grant);

            if ($open !== null && $open->type === Operation::REVOKE) {
                throw new Refused("The access of \"{$key->name}\" as {$grant->linux_user} is already being revoked.", 409);
            }

            $grant->update(['status' => Grant::REMOVING, 'last_error' => null]);
            Event::record('revoke.requested', $user, $key, $server, $grant->linux_user);

            return $this->queue($server, Operation::REVOKE, $user, $grant, $key, $grant->linux_user);
        });
    }

    /**
     * Take a key out of an account where the plugin's books have no grant for it, which only an inspection can
     * have brought up. It has to be a key that is known here by name: nobody removes a key they cannot tell.
     *
     * @throws Refused
     */
    public function remove(?User $user, AccessKey $key, Server $server, string $linuxUser): Operation
    {
        $this->assertAccount($server, $linuxUser);

        if (VitoKeys::isOwn($server, $key->material)) {
            throw new Refused('This is the key Vito itself logs in to the server with. It is never removed.');
        }

        if (Grant::query()->where(['key_id' => $key->id, 'server_id' => $server->id, 'linux_user' => $linuxUser])->exists()) {
            throw new Refused("\"{$key->name}\" has a grant for {$linuxUser}. Revoke the grant instead.", 409);
        }

        // Only what the last look at the server really found there is offered and taken.
        $found = collect(Inspection::query()->where('server_id', $server->id)->first()?->accounts[$linuxUser]['keys'] ?? [])
            ->contains(fn (array $line): bool => $line['material'] === $key->material);

        if (! $found) {
            throw new Refused("The last inspection of the server did not find \"{$key->name}\" in the account {$linuxUser}. Inspect the server again.", 409);
        }

        $busy = Operation::query()->where(['server_id' => $server->id, 'type' => Operation::REMOVE, 'key_id' => $key->id, 'linux_user' => $linuxUser])
            ->whereIn('status', [Operation::QUEUED, Operation::RUNNING])->get()->contains(fn (Operation $operation): bool => $operation->isOpen());

        if ($busy) {
            throw new Refused("\"{$key->name}\" is already being taken out of {$linuxUser}.", 409);
        }

        Event::record('remove.requested', $user, $key, $server, $linuxUser);

        return $this->queue($server, Operation::REMOVE, $user, null, $key, $linuxUser);
    }

    /**
     * Give a key a name that an inspection found in an account and that nobody had named here. From then on it is
     * a known key without a grant, which can be taken over as a grant or removed. The key is taken from what the
     * inspection read, never from the request; its comment on the server is free text and is not taken along.
     *
     * @throws Refused
     */
    public function nameFound(?User $user, Server $server, string $linuxUser, string $fingerprint, string $name): AccessKey
    {
        $line = collect(Inspection::query()->where('server_id', $server->id)->first()?->accounts[$linuxUser]['keys'] ?? [])
            ->first(fn (array $line): bool => hash_equals($line['fingerprint'], $fingerprint));

        if ($line === null) {
            throw new Refused('The last inspection of the server did not find such a key in that account. Inspect the server again.', 404);
        }

        if (VitoKeys::isOwn($server, $line['material'])) {
            throw new Refused('This is the key Vito itself logs in to the server with. It is not managed here.');
        }

        return $this->addKey($user, $name, "{$line['type']} {$line['material']}");
    }

    /**
     * Read the authorized_keys of every account of the server Vito knows. One that is waiting already is enough.
     *
     * @param  ?AccessKey  $thenGive  A key that gets access to all accounts that are found, see Everywhere.
     */
    public function inspect(?User $user, Server $server, ?AccessKey $thenGive = null): Operation
    {
        $waiting = Operation::query()->where(['server_id' => $server->id, 'type' => Operation::INSPECT, 'status' => Operation::QUEUED])->orderByDesc('id')->get()
            ->first(fn (Operation $operation): bool => $operation->isOpen() && ($thenGive === null || $operation->key_id === $thenGive->id));

        return $waiting ?? $this->queue($server, Operation::INSPECT, $user, null, $thenGive);
    }

    /**
     * Have a server looked at that never was, so what is in its accounts shows without anybody asking. At most
     * once per server, whatever became of that first look: a server that cannot be reached is not asked again
     * with every opening of the page. Nobody's name is on it; it is the plugin's own doing.
     *
     * @param  iterable<Server>  $servers  Servers the person looking may manage.
     * @return int How many inspections were queued.
     */
    public function inspectNew(iterable $servers): int
    {
        $servers = collect($servers)->keyBy('id');
        $known = Operation::query()->whereIn('server_id', $servers->keys()->all())->where('type', Operation::INSPECT)->distinct()->pluck('server_id')
            ->merge(Inspection::query()->whereIn('server_id', $servers->keys()->all())->pluck('server_id'))->flip();
        $queued = 0;

        foreach ($servers as $server) {
            if (! $known->has($server->id)) {
                $this->queue($server, Operation::INSPECT, null);
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Have the servers looked at again whose look is from before Vito changed its own keys for them, such as after
     * the key rotation of Vito 4.4: the look would show Vito's former key as one without a name. A server that was
     * looked at, or asked to be, in the last six hours waits, so one that cannot be reached is not asked again every
     * few minutes. Nobody's name is on it; it is the plugin's own doing.
     *
     * @return int How many inspections were queued.
     */
    public function inspectWhereVitoKeysChanged(): int
    {
        $inspections = Inspection::query()->whereNotNull('inspected_at')->get()->keyBy('server_id');
        $recent = Operation::query()->whereIn('server_id', $inspections->keys()->all())->where('type', Operation::INSPECT)
            ->where('created_at', '>=', now()->subHours(6))->distinct()->pluck('server_id')->flip();
        $queued = 0;

        foreach (Server::query()->whereIn('id', $inspections->keys()->all())->get() as $server) {
            if (! $recent->has($server->id) && $inspections[$server->id]->vitoKeysChanged($server)) {
                $this->queue($server, Operation::INSPECT, null);
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Take every key over as a grant that the last inspection found in an account of the server without one.
     * Each is an operation of its own: the server confirms each key before its grant is active.
     *
     * @param  ?AccessKey  $only  Take only this key over.
     * @return int How many were taken over.
     */
    public function adoptFound(?User $user, Server $server, ?AccessKey $only = null): int
    {
        $adopted = 0;
        $keys = AccessKey::query()->get()->keyBy('id');

        foreach (Overview::found(collect([$server]))['found'] as $keyId => $servers) {
            if ($only !== null && $only->id !== $keyId) {
                continue;
            }

            foreach ($servers[$server->id] ?? [] as $linuxUser) {
                try {
                    $this->grant($user, $keys[$keyId], $server, $linuxUser, adopt: true);
                    $adopted++;
                } catch (Refused) {
                    // Granted or on its way since the page was made, or an account Vito no longer lists.
                }
            }
        }

        return $adopted;
    }

    /**
     * Drop the grants of servers that were deleted in Vito, and note it in the trail. The server is gone and the
     * access with it; a grant nobody can see or revoke would keep its key from ever being deleted.
     */
    public function forgetDeletedServers(): void
    {
        $grants = Grant::query()->whereNotIn('server_id', Server::query()->select('id'))->with('key')->get();

        foreach ($grants as $grant) {
            Event::query()->create([
                'action' => 'grant.forgotten',
                'key_id' => $grant->key_id,
                'key_name' => $grant->key?->name,
                'fingerprint' => $grant->key?->fingerprint,
                'server_id' => $grant->server_id,
                'linux_user' => $grant->linux_user,
                'detail' => 'The server was deleted in Vito.',
            ]);
            $grant->delete();
        }

        if ($grants->isNotEmpty()) {
            Inspection::query()->whereNotIn('server_id', Server::query()->select('id'))->delete();
        }
    }

    /**
     * The operation that is still to run or running for a grant, if any.
     */
    public function openOperation(Grant $grant): ?Operation
    {
        return Operation::query()->where('grant_id', $grant->id)->whereIn('status', [Operation::QUEUED, Operation::RUNNING])->orderByDesc('id')->get()
            ->first(fn (Operation $operation): bool => $operation->isOpen());
    }

    /**
     * The name has to be one of the accounts Vito knows on that server, and has to look like the name of a
     * Linux user whatever Vito's tables say: it ends up after `sudo -u`.
     *
     * @throws Refused
     */
    private function assertAccount(Server $server, string $linuxUser): void
    {
        if (preg_match(Scripts::USER_PATTERN, $linuxUser) !== 1 || ! in_array($linuxUser, Accounts::of($server), true)) {
            throw new Refused("\"{$server->name}\" has no account of that name that Vito knows: root, the SSH user and the users of its sites can be chosen.");
        }
    }

    private function queue(Server $server, string $type, ?User $user, ?Grant $grant = null, ?AccessKey $key = null, ?string $linuxUser = null): Operation
    {
        $operation = Operation::query()->create([
            'server_id' => $server->id,
            'type' => $type,
            'grant_id' => $grant?->id,
            'key_id' => $key?->id,
            'linux_user' => $linuxUser,
            'user_id' => $user?->id,
            'status' => Operation::QUEUED,
        ]);

        // After the transaction it was asked in: a worker must not look for a row that is not there yet.
        DB::afterCommit(fn () => RunOperationJob::dispatch($operation->id));

        return $operation;
    }
}
