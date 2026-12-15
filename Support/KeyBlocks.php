<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Support;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The page of all servers, key by key: for each key the servers on which it has anything, and where else it
 * could be given access.
 *
 * A server is a row of a key's block only when the key has something there: a grant, an account the last
 * inspection found it in, or a word from Vito's own records. With many servers a key that is on three of them
 * shows three rows, not a line of empty cells.
 */
class KeyBlocks
{
    /**
     * @param  Collection<int, AccessKey>  $keys
     * @param  Collection<int, Server>  $servers  The servers the person may see, in the order they are shown.
     * @param  array<int, bool>  $manageable  By ID of the server, whether the person may change anything on it.
     * @param  array<int, array<int, list<Grant>>>  $grants  See Overview::grants().
     * @param  array<int, array<int, list<string>>>  $found  See Overview::found().
     * @param  array<int, list<int>>  $hints  See VitoSync::hints().
     * @param  array<int|string, mixed>  $elsewhere  Grants on servers the person cannot see, by ID of the key.
     * @return list<array{key: AccessKey, rows: list<array{server: Server, manageable: bool, grants: list<Grant>, found: list<string>, hint: bool}>, targets: list<array{server: Server, users: list<string>}>, own: list<string>, grants: int, servers: int, found: int, adoptable: int, elsewhere: int, summary: string, search: string}>
     */
    public static function build(Collection $keys, Collection $servers, array $manageable, array $grants, array $found, array $hints, array $elsewhere): array
    {
        $accounts = [];
        $own = [];

        foreach ($servers as $server) {
            $accounts[$server->id] = $server->getSshUsers();
            $own[$server->id] = VitoKeys::own($server);
        }

        $blocks = [];

        foreach ($keys as $key) {
            $rows = [];
            $targets = [];
            $ownOn = [];
            $counts = ['grants' => 0, 'servers' => 0, 'found' => 0, 'adoptable' => 0];

            foreach ($servers as $server) {
                $here = $grants[$key->id][$server->id] ?? [];
                $foundHere = $found[$key->id][$server->id] ?? [];
                $hint = in_array($server->id, $hints[$key->id] ?? [], true);
                // A key Vito itself logs in to this server with has nothing to do with these books there,
                // whatever it is called here.
                $isOwn = in_array($key->material, $own[$server->id], true);

                if ($isOwn) {
                    $ownOn[] = (string) $server->name;
                }

                if (! $isOwn && ($here !== [] || $foundHere !== [] || $hint)) {
                    $rows[] = ['server' => $server, 'manageable' => $manageable[$server->id], 'grants' => $here, 'found' => $foundHere, 'hint' => $hint && $here === [] && $foundHere === []];
                    $counts['grants'] += count($here);
                    $counts['servers'] += $here === [] ? 0 : 1;
                    $counts['found'] += count($foundHere);
                    $counts['adoptable'] += $manageable[$server->id] ? count($foundHere) : 0;
                }

                $free = array_values(array_diff($accounts[$server->id], array_map(fn (Grant $grant): string => $grant->linux_user, $here)));

                if (! $isOwn && $manageable[$server->id] && $free !== []) {
                    $targets[] = ['server' => $server, 'users' => $free];
                }
            }

            $hidden = (int) ($elsewhere[$key->id] ?? 0);

            $blocks[] = [
                'key' => $key,
                'rows' => $rows,
                'targets' => $targets,
                'own' => $ownOn,
                ...$counts,
                'elsewhere' => $hidden,
                'summary' => self::summary($counts['grants'], $counts['servers'], $counts['found'], $hidden),
                // What the filter looks through: the key by its names, owner and fingerprint, and its servers.
                'search' => mb_strtolower(implode(' ', array_filter([
                    $key->name, $key->vito_name, $key->vito_owner, $key->comment, $key->type, $key->fingerprint,
                    ...array_map(fn (array $row): string => (string) $row['server']->name, $rows),
                ]))),
            ];
        }

        return $blocks;
    }

    /**
     * Keep the blocks whose key or servers have every word of what was typed.
     *
     * @template T of array{search: string}
     *
     * @param  list<T>  $blocks
     * @return list<T>
     */
    public static function filter(array $blocks, string $query): array
    {
        $words = array_filter(preg_split('/\s+/', mb_strtolower(trim($query))) ?: [], fn (string $word): bool => $word !== '');

        if ($words === []) {
            return $blocks;
        }

        return array_values(array_filter($blocks, function (array $block) use ($words): bool {
            foreach ($words as $word) {
                if (! str_contains($block['search'], $word)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * One line on a key, such as "Access to 4 accounts on 3 servers, found without a grant in 2 accounts."
     */
    public static function summary(int $grants, int $servers, int $found, int $elsewhere = 0): string
    {
        $parts = [];

        if ($grants > 0) {
            $parts[] = "access to {$grants} ".Str::plural('account', $grants)." on {$servers} ".Str::plural('server', $servers);
        }

        if ($found > 0) {
            $parts[] = "found without a grant in {$found} ".Str::plural('account', $found);
        }

        if ($elsewhere > 0) {
            $parts[] = "{$elsewhere} ".Str::plural('grant', $elsewhere).' on servers you cannot see here';
        }

        return $parts === [] ? 'No access anywhere.' : ucfirst(implode(', ', $parts)).'.';
    }
}
