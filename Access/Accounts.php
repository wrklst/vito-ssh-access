<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Models\Server;

/**
 * The Linux users of a server that keys can be given access to.
 */
class Accounts
{
    /**
     * What Vito knows as the server's users, without those it only remembers: the user of a deleted site can stay in
     * Vito's books after it is gone from the server.
     *
     * @return list<string>
     */
    public static function of(Server $server): array
    {
        $needed = $server->sites()->get()->map(fn ($site): string => (string) $site->user);
        $remembered = $server->isolatedUsers()->get()
            ->reject(fn ($user): bool => $needed->contains($user->username) || $user->components()->exists())
            ->pluck('username')->all();

        return array_values(array_filter($server->getSshUsers(), fn (string $user): bool => in_array($user, ['root', $server->getSshUser()], true) || ! in_array($user, $remembered, true)));
    }
}
