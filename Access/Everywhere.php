<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Enums\SiteStatus;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;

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
     * The accounts of a server such a key belongs to. The user of a site that is still being installed, or is being
     * deleted, may not exist on the server and is left out.
     *
     * @return list<string>
     */
    public static function accounts(Server $server): array
    {
        $sites = $server->sites()->get()->filter(fn (Site $site): bool => filled($site->user))->groupBy(fn (Site $site): string => (string) $site->user);

        return array_values(array_filter($server->getSshUsers(), fn (string $user): bool => $user !== 'root'
            && ($user === $server->getSshUser() || ! $sites->has($user) || $sites[$user]->contains(fn (Site $site): bool => $site->status === SiteStatus::READY))));
    }

    /**
     * @param  iterable<Server>  $servers  Servers the person may manage.
     * @return int How many accounts the key is on its way to.
     */
    public function give(?User $user, AccessKey $key, iterable $servers): int
    {
        $given = 0;

        foreach ($servers as $server) {
            $has = Grant::query()->where(['key_id' => $key->id, 'server_id' => $server->id])->where('status', '!=', Grant::FAILED)->pluck('linux_user')->all();

            foreach (array_diff(self::accounts($server), $has) as $account) {
                $given += $this->grant($user, $key, $server, $account);
            }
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

            $removed = Event::query()->where('key_id', $key->id)->whereIn('action', ['revoke.requested', 'remove.requested'])->where('created_at', '>=', $key->default_since)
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
