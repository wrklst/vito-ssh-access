<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Enums\SiteStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;

/**
 * Gives a key access to every server: to the user Vito works with and to the users of all sites, never to root.
 *
 * A default key also gets the servers and sites that come later, see keepUp(). It is given on behalf of the person who
 * made it one, so it only reaches servers that person may manage, at that moment.
 */
class Everywhere
{
    public function __construct(private readonly Manager $manager) {}

    /**
     * The accounts of a server such a key belongs to: the user Vito works with and the users of the sites that are
     * there. The user of a site that is still being installed, or is being deleted, may not exist on the server.
     *
     * @return list<string>
     */
    public static function accounts(Server $server): array
    {
        $sites = $server->sites()->where('status', SiteStatus::READY)->get()->toBase()->map(fn (Site $site): string => (string) $site->user);

        return array_values($sites->prepend($server->getSshUser())->filter(fn (string $user): bool => $user !== '' && $user !== 'root')->unique()->all());
    }

    /**
     * Give a key access to all the servers. Each is looked at first, so that only accounts are given that are there at
     * that moment; the rest follows by itself, see follow().
     *
     * @param  iterable<Server>  $servers  Servers the person may manage.
     * @return int How many servers are being looked at.
     */
    public function give(?User $user, AccessKey $key, iterable $servers): int
    {
        $asked = 0;

        foreach ($servers as $server) {
            if (! VitoKeys::isOwn($server, $key->material)) {
                $this->manager->inspect($user, $server, $key);
                $asked++;
            }
        }

        return $asked;
    }

    /**
     * The second half: a server was looked at to give a key access, and now it is known which accounts are there.
     */
    public function follow(Operation $operation): int
    {
        $key = $operation->type === Operation::INSPECT && $operation->status === Operation::DONE && $operation->key_id !== null ? AccessKey::query()->find($operation->key_id) : null;
        $server = Server::query()->find($operation->server_id);

        if ($key === null || $server === null) {
            return 0;
        }

        $user = $operation->user_id === null ? null : User::query()->find($operation->user_id);
        $present = array_map(strval(...), array_keys(Inspection::query()->where('server_id', $server->id)->first()->accounts ?? []));
        $has = Grant::query()->where(['key_id' => $key->id, 'server_id' => $server->id])->where('status', '!=', Grant::FAILED)->pluck('linux_user')->all();
        $given = 0;

        foreach (array_diff(array_intersect(self::accounts($server), $present), $has) as $account) {
            $given += $this->grant($user, $key, $server, $account);
        }

        return $given;
    }

    public function makeDefault(User $user, AccessKey $key): void
    {
        $key->update(['default_since' => now(), 'default_by' => $user->id]);
        Event::record('key.default', $user, $key);
    }

    public function dropDefault(?User $user, AccessKey $key): void
    {
        if ($key->isDefault()) {
            $key->update(['default_since' => null, 'default_by' => null]);
            Event::record('key.not_default', $user, $key);
        }
    }

    /**
     * Give the default keys to the servers and sites that were added since. An account somebody took the key out of
     * does not get it again, and one where it could not be added waits for somebody to look.
     */
    public function keepUp(): int
    {
        $given = 0;

        foreach (AccessKey::query()->whereNotNull('default_since')->get() as $key) {
            $user = User::query()->find($key->default_by);

            if ($user === null) {
                continue;
            }

            $removed = Event::query()->where('key_id', $key->id)->whereIn('action', ['revoke.requested', 'remove.requested'])->whereNotNull('user_id')->where('created_at', '>=', $key->default_since)
                ->get()->map(fn (Event $event): string => "{$event->server_id}:{$event->linux_user}")->flip();
            $known = Grant::query()->where('key_id', $key->id)->get()->map(fn (Grant $grant): string => "{$grant->server_id}:{$grant->linux_user}")->flip();

            foreach ($user->allServers()->with('project')->get()->filter(fn (Server $server): bool => $user->can('manage', $server)) as $server) {
                foreach (self::accounts($server) as $account) {
                    if (! $known->has("{$server->id}:{$account}") && ! $removed->has("{$server->id}:{$account}")) {
                        $given += $this->grant($user, $key, $server, $account);
                    }
                }
            }
        }

        return $given;
    }

    /**
     * End the access to accounts Vito no longer has on a server, such as the user of a site that was deleted. The
     * server is asked: where the account is gone too there is nothing to take out, and the access leaves the list.
     */
    public function forgetGone(): int
    {
        $ended = 0;

        foreach (Grant::query()->where('status', '!=', Grant::REMOVING)->with('key', 'server')->get()->groupBy('server_id') as $grants) {
            $server = $grants->first()->server;

            if ($server === null || ! $server->isReady()) {
                continue;
            }

            $accounts = Accounts::of($server);

            foreach ($grants->reject(fn (Grant $grant): bool => in_array($grant->linux_user, $accounts, true)) as $grant) {
                try {
                    $this->manager->revoke(null, $grant);
                    $ended++;
                } catch (Refused) {
                    // Being done already.
                }
            }
        }

        return $ended;
    }

    private function grant(?User $user, AccessKey $key, Server $server, string $account): int
    {
        try {
            $this->manager->grant($user, $key, $server, $account);

            return 1;
        } catch (Refused) {
            // Vito's own key for this server, or something is being done with this access right now.
            return 0;
        }
    }
}
