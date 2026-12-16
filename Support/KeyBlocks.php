<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Support;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Accounts;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use Illuminate\Support\Collection;

/**
 * The page of all servers, key by key: for each key the servers on which it has anything, and where else it
 * could be given access.
 *
 * A server is a row of a key's card only when the key has access there, whether it was given here or an inspection
 * found the key in the account: for who can log in that makes no difference.
 */
class KeyBlocks
{
    /**
     * @param  Collection<int, AccessKey>  $keys
     * @param  Collection<int, Server>  $servers  The servers the person may see, in the order they are shown.
     * @param  array<int, bool>  $manageable  By ID of the server, whether the person may change anything on it.
     * @param  array<int, array<int, list<Grant>>>  $grants  See Overview::grants().
     * @param  array<int, array<int, list<string>>>  $found  See Overview::found().
     * @param  array<int|string, mixed>  $elsewhere  Grants on servers the person cannot see, by ID of the key.
     * @param  array<int, true>  $missing  See Overview::missing().
     * @param  array<int|string, mixed>  $busy  IDs of the grants something is being done with, as keys.
     * @param  Collection<string, Operation>  $removals  See Overview::removals().
     * @return list<array{key: AccessKey, rows: list<array{server: Server, manageable: bool, tone: string, accounts: list<array<string, mixed>>}>, targets: list<array{server: Server, users: list<string>}>, own: list<string>, grants: int, found: int, removable: int, without: int, elsewhere: int, search: string}>
     */
    public static function build(Collection $keys, Collection $servers, array $manageable, array $grants, array $found, array $elsewhere, array $missing, array $busy, Collection $removals): array
    {
        $accounts = [];
        $own = [];
        $everywhere = [];

        foreach ($servers as $server) {
            $accounts[$server->id] = Accounts::of($server);
            $own[$server->id] = VitoKeys::own($server);
            $everywhere[$server->id] = Everywhere::accounts($server);
        }

        $blocks = [];

        foreach ($keys as $key) {
            $rows = [];
            $targets = [];
            $ownOn = [];
            $counts = ['grants' => 0, 'found' => 0, 'removable' => 0, 'without' => 0];

            foreach ($servers as $server) {
                $here = $grants[$key->id][$server->id] ?? [];
                $foundHere = $found[$key->id][$server->id] ?? [];
                // A key Vito itself logs in to this server with has nothing to do with these books there,
                // whatever it is called here.
                $isOwn = in_array($key->material, $own[$server->id], true);

                if ($isOwn) {
                    $ownOn[] = (string) $server->name;
                }

                $accountsHere = [
                    ...array_map(fn (Grant $grant): array => Overview::access($grant, isset($missing[$grant->id]), isset($busy[$grant->id])), $here),
                    ...array_map(fn (string $user): array => Overview::foundAccess($user, $removals->get("{$key->id}:{$server->id}:{$user}")), $foundHere),
                ];

                if (! $isOwn && $accountsHere !== []) {
                    usort($accountsHere, fn (array $a, array $b): int => $a['user'] <=> $b['user']);
                    $tones = array_column($accountsHere, 'tone');
                    $rows[] = ['server' => $server, 'manageable' => $manageable[$server->id], 'tone' => in_array('bad', $tones, true) ? 'bad' : (in_array('busy', $tones, true) ? 'busy' : 'ok'), 'accounts' => $accountsHere];
                    $counts['grants'] += count($here);
                    $counts['found'] += count($foundHere);
                    $counts['removable'] += $manageable[$server->id] ? count(array_filter($accountsHere, fn (array $access): bool => $access['remove'])) : 0;
                }

                $counts['without'] += $isOwn || ! $manageable[$server->id] ? 0 : count(array_diff($everywhere[$server->id], array_column($accountsHere, 'user')));

                // Where it has access already, it is not offered a second time.
                $free = array_values(array_diff($accounts[$server->id], array_column($accountsHere, 'user')));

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
}
