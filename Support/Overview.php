<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Support;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Accounts;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Puts together what the page and the API show: which key may log in as whom on which server, and what an
 * inspection found in the accounts of a server, sorted by what the plugin's books say about each key.
 */
class Overview
{
    /** A key in an account that the books have a grant for. */
    public const string GRANTED = 'granted';

    /** A key that is known here by name but has no grant for this account. */
    public const string LEFTOVER = 'leftover';

    /** A key nobody gave a name here. */
    public const string UNKNOWN = 'unknown';

    /** The key Vito itself logs in with. */
    public const string VITO = 'vito';

    /** Never looked at. */
    public const string NEVER = 'never';

    /** A look waits for its turn. */
    public const string WAITING = 'queued';

    /** A look runs. */
    public const string INSPECTING = 'running';

    /** The last look got through. */
    public const string INSPECTED = 'inspected';

    /** The last look did not get through. */
    public const string INSPECTION_FAILED = 'failed';

    /**
     * The grants of the given servers, by key and server, the Linux users in the order of the alphabet.
     *
     * @param  list<int>  $serverIds
     * @return array<int, array<int, list<Grant>>>
     */
    public static function grants(array $serverIds): array
    {
        $grants = [];

        foreach (Grant::query()->whereIn('server_id', $serverIds)->orderBy('linux_user')->get() as $grant) {
            $grants[$grant->key_id][$grant->server_id][] = $grant;
        }

        return $grants;
    }

    /**
     * How a key stands in one account, the way the page shows it: nothing to say when it simply has access, otherwise
     * what is going on and what can be done about it.
     *
     * @param  bool  $missing  See missing().
     * @param  bool  $busy  Whether an operation on the grant waits or runs.
     * @return array{user: string, tone: string, label: ?string, error: ?string, grant: ?Grant, remove: bool, retry: ?string}
     */
    public static function access(Grant $grant, bool $missing, bool $busy): array
    {
        [$tone, $label, $error, $remove, $retry] = match (true) {
            $grant->status === Grant::REMOVING && $grant->last_error !== null => ['bad', 'could not be removed', $grant->last_error, true, null],
            $grant->status === Grant::REMOVING => ['busy', 'removing…', null, false, null],
            $grant->status === Grant::PENDING => ['busy', 'adding…', null, true, 'Try again'],
            $grant->status === Grant::FAILED => ['bad', 'could not be added', $grant->last_error, true, 'Try again'],
            $missing => ['bad', 'gone from the server', null, true, 'Put back'],
            default => ['ok', null, null, true, null],
        };

        return ['user' => $grant->linux_user, 'tone' => $tone, 'label' => $label, 'error' => $error, 'grant' => $grant, 'remove' => $remove && ! $busy, 'retry' => $busy ? null : $retry];
    }

    /**
     * The same for an account the last inspection found the key in, without a grant here. The key can log in there
     * like any other.
     *
     * @return array{user: string, tone: string, label: ?string, error: ?string, grant: ?Grant, remove: bool, retry: ?string}
     */
    public static function foundAccess(string $user, ?Operation $removal): array
    {
        $open = (bool) $removal?->isOpen();
        $failed = ! $open && $removal?->shownStatus() === Operation::FAILED;

        return ['user' => $user, 'tone' => $open ? 'busy' : ($failed ? 'bad' : 'ok'), 'label' => $open ? 'removing…' : ($failed ? 'could not be removed' : null),
            'error' => $failed ? $removal->result : null, 'grant' => null, 'remove' => ! $open, 'retry' => null];
    }

    /**
     * The last time each key without a grant was to be taken out of an account, by "key:server:user".
     *
     * @param  list<int>  $serverIds
     * @return Collection<string, Operation>
     */
    public static function removals(array $serverIds): Collection
    {
        return Operation::query()->whereIn('server_id', $serverIds)->where('type', Operation::REMOVE)->orderBy('id')->get()
            ->keyBy(fn (Operation $operation): string => "{$operation->key_id}:{$operation->server_id}:{$operation->linux_user}");
    }

    /**
     * One card per Linux user of a server, with the keys that may log in as that user.
     *
     * @param  array<int|string, mixed>  $busy  IDs of the grants something is being done with, as keys.
     * @return list<array{user: string, error: ?string, access: list<array<string, mixed>>, vito: bool, unknown: list<array<string, mixed>>, free: list<AccessKey>}>
     */
    public static function accounts(Server $server, ?Inspection $inspection, array $busy): array
    {
        $found = collect(self::inspection($server, $inspection))->keyBy('user');
        $grants = Grant::query()->where('server_id', $server->id)->with('key')->get()->groupBy('linux_user');
        $missing = self::missing(collect([$server]));
        $removals = self::removals([$server->id]);
        $keys = AccessKey::query()->orderBy('name')->get()->reject(fn (AccessKey $key): bool => VitoKeys::isOwn($server, $key->material));
        $cards = [];

        foreach (collect(Accounts::of($server))->merge($found->keys())->merge($grants->keys())->map(strval(...))->unique() as $user) {
            $account = $found->get($user);
            $lines = collect($account['keys'] ?? []);
            $options = $lines->filter(fn (array $line): bool => $line['key'] !== null)->mapWithKeys(fn (array $line): array => [$line['key']->id => $line['options']]);

            $access = collect($grants->get($user) ?? [])
                ->map(fn (Grant $grant): array => [...self::access($grant, isset($missing[$grant->id]), isset($busy[$grant->id])), 'key' => $grant->key])
                ->concat($lines->where('kind', self::LEFTOVER)->unique(fn (array $line): int => $line['key']->id)
                    ->map(fn (array $line): array => [...self::foundAccess($user, $removals->get("{$line['key']->id}:{$server->id}:{$user}")), 'key' => $line['key']]))
                ->map(fn (array $row): array => [...$row, 'options' => $options[$row['key']?->id] ?? ''])
                ->sortBy(fn (array $row): string => mb_strtolower((string) $row['key']?->name))->values();

            $cards[] = [
                'user' => $user,
                'error' => $account['error'] ?? null,
                'access' => $access->all(),
                'vito' => $lines->contains('kind', self::VITO),
                'unknown' => $lines->where('kind', self::UNKNOWN)->unique('fingerprint')->values()->all(),
                'free' => in_array($user, Accounts::of($server), true) ? $keys->reject(fn (AccessKey $key): bool => $access->contains(fn (array $row): bool => $row['key']?->id === $key->id))->values()->all() : [],
            ];
        }

        return $cards;
    }

    /**
     * What the last inspection found, account by account, with every key sorted into what it is.
     *
     * @return list<array{user: string, state: string, error: ?string, keys: list<array<string, mixed>>, missing: list<Grant>}>
     */
    public static function inspection(Server $server, ?Inspection $inspection): array
    {
        if ($inspection === null) {
            return [];
        }

        $keys = AccessKey::query()->get()->keyBy('material');
        $grants = Grant::query()->where('server_id', $server->id)->get()->groupBy('linux_user');
        $own = VitoKeys::own($server);
        $named = null;
        $accounts = [];

        foreach ($inspection->accounts ?? [] as $user => $account) {
            $user = (string) $user;
            $rows = [];
            $present = [];

            foreach ($account['keys'] as $line) {
                $key = $keys->get($line['material']);
                $grant = $key === null ? null : $grants->get($user)?->firstWhere('key_id', $key->id);
                $present[$line['material']] = true;

                $kind = match (true) {
                    // Decided first and by the material alone: whatever else the books say about this key, it
                    // is Vito's way into the server and nothing is offered for it.
                    in_array($line['material'], $own, true) => self::VITO,
                    $grant !== null => self::GRANTED,
                    $key !== null => self::LEFTOVER,
                    default => self::UNKNOWN,
                };

                if ($kind === self::UNKNOWN) {
                    $named ??= VitoKeys::named();
                }

                $rows[] = [
                    'kind' => $kind,
                    'type' => $line['type'],
                    'fingerprint' => $line['fingerprint'],
                    'comment' => $line['comment'],
                    'options' => $line['options'],
                    'key' => $kind === self::VITO ? null : $key,
                    'grant' => $kind === self::GRANTED ? $grant : null,
                    // What Vito's own SSH Keys page calls a key that has no name here.
                    'vito_name' => $kind === self::UNKNOWN ? ($named[$line['fingerprint']] ?? null) : null,
                ];
            }

            // Grants the server had confirmed before this look, whose key the look did not find: somebody took
            // it out on the server, or the file was replaced.
            $missing = $account['state'] === Inspection::FAILED ? [] : ($grants->get($user) ?? collect())
                ->filter(fn (Grant $grant): bool => $grant->status === Grant::ACTIVE
                    && ($grant->confirmed_at === null || $inspection->inspected_at === null || $grant->confirmed_at->lt($inspection->inspected_at))
                    && $grant->key !== null && ! isset($present[$grant->key->material]))
                ->values()->all();

            $accounts[] = ['user' => $user, 'state' => $account['state'], 'error' => $account['error'] ?? null, 'keys' => $rows, 'missing' => $missing];
        }

        return $accounts;
    }

    /**
     * What the last inspections found that the books do not have, for the table of all servers: the accounts in
     * which a known key is without a grant, and how many keys per server nobody has a name for.
     *
     * Vito's own keys for a server are neither: they are in the accounts and belong there.
     *
     * @param  Collection<int, Server>  $servers
     * @return array{found: array<int, array<int, list<string>>>, unknown: array<int, int>}
     */
    public static function found(Collection $servers): array
    {
        $ids = $servers->pluck('id')->all();
        $inspections = Inspection::query()->whereIn('server_id', $ids)->get()->keyBy('server_id');
        $found = [];
        $unknown = [];

        if ($inspections->isEmpty()) {
            return ['found' => [], 'unknown' => []];
        }

        $keys = AccessKey::query()->pluck('id', 'material');
        $granted = [];

        foreach (Grant::query()->whereIn('server_id', $ids)->get() as $grant) {
            $granted["{$grant->key_id}:{$grant->server_id}:{$grant->linux_user}"] = true;
        }

        foreach ($servers as $server) {
            $inspection = $inspections->get($server->id);

            if ($inspection === null) {
                continue;
            }

            $own = VitoKeys::own($server);
            $unknownHere = [];

            foreach ($inspection->accounts ?? [] as $user => $account) {
                foreach ($account['keys'] as $line) {
                    if (in_array($line['material'], $own, true)) {
                        continue;
                    }

                    $keyId = $keys[$line['material']] ?? null;

                    if ($keyId === null) {
                        $unknownHere[$line['material']] = true;
                    } elseif (! isset($granted["{$keyId}:{$server->id}:{$user}"]) && ! in_array((string) $user, $found[$keyId][$server->id] ?? [], true)) {
                        $found[$keyId][$server->id][] = (string) $user;
                    }
                }
            }

            // One key in three accounts is one key nobody knows.
            $unknown[$server->id] = count($unknownHere);
        }

        return ['found' => $found, 'unknown' => $unknown];
    }

    /**
     * The grants the server had confirmed whose key the last inspection, made after that, did not find in the
     * account: somebody took it out on the server, or the file was replaced. By ID of the grant.
     *
     * @param  Collection<int, Server>  $servers
     * @return array<int, true>
     */
    public static function missing(Collection $servers): array
    {
        $ids = $servers->pluck('id')->all();
        $inspections = Inspection::query()->whereIn('server_id', $ids)->get()->keyBy('server_id');

        if ($inspections->isEmpty()) {
            return [];
        }

        $materials = AccessKey::query()->pluck('material', 'id');
        $missing = [];

        foreach (Grant::query()->whereIn('server_id', $ids)->where('status', Grant::ACTIVE)->get() as $grant) {
            $inspection = $inspections->get($grant->server_id);
            $account = $inspection?->accounts[$grant->linux_user] ?? null;

            // An account that was not read says nothing about what is in it.
            if ($inspection === null || $account === null || $account['state'] === Inspection::FAILED) {
                continue;
            }

            if ($grant->confirmed_at !== null && $inspection->inspected_at !== null && ! $grant->confirmed_at->lt($inspection->inspected_at)) {
                continue;
            }

            if (! in_array($materials[$grant->key_id] ?? null, array_column($account['keys'], 'material'), true)) {
                $missing[$grant->id] = true;
            }
        }

        return $missing;
    }

    /**
     * How the looking at each server stands: when it was last read, and whether a look waits, runs or failed.
     *
     * @param  Collection<int, Server>  $servers
     * @return array<int, array{inspected_at: ?Carbon, state: string, error: ?string}>
     */
    public static function inspectionStates(Collection $servers): array
    {
        $ids = $servers->pluck('id')->all();
        $inspected = Inspection::query()->whereIn('server_id', $ids)->pluck('inspected_at', 'server_id');
        $last = Operation::query()->whereIn('server_id', $ids)->where('type', Operation::INSPECT)->orderBy('id')->get()->keyBy('server_id');
        $states = [];

        foreach ($ids as $id) {
            $operation = $last->get($id);
            $at = $inspected[$id] ?? null;

            $states[$id] = [
                'inspected_at' => $at,
                'state' => match (true) {
                    $operation !== null && $operation->isOpen() => $operation->status === Operation::RUNNING ? self::INSPECTING : self::WAITING,
                    // The last look did not get through. What an earlier one found is still shown, with its age.
                    $operation !== null && $operation->shownStatus() === Operation::FAILED => self::INSPECTION_FAILED,
                    $at !== null => self::INSPECTED,
                    default => self::NEVER,
                },
                'error' => $operation !== null && $operation->shownStatus() === Operation::FAILED
                    ? ($operation->result ?? 'The inspection did not finish. The logs of the server in Vito may tell why.')
                    : null,
            ];
        }

        return $states;
    }

    /**
     * Whether something was done on the server since it was last looked at, so that the look may be out of date: an
     * access given or ended by the plugin, or Vito's own keys changed.
     */
    public static function inspectionIsStale(Server $server, ?Inspection $inspection): bool
    {
        if ($inspection !== null && $inspection->inspected_at !== null && $inspection->vitoKeysChanged($server)) {
            return true;
        }

        // Times are kept to the second. Within the same second the look counts as out of date: a warning too many
        // does less harm than one too few.
        return $inspection !== null && $inspection->inspected_at !== null && Operation::query()->where('server_id', $server->id)
            ->whereIn('type', [Operation::GRANT, Operation::REVOKE])->where('status', Operation::DONE)->where('finished_at', '>=', $inspection->inspected_at)->exists();
    }

    /**
     * The operations of the given servers that still wait or run.
     *
     * @param  list<int>  $serverIds
     * @return Collection<int, Operation>
     */
    public static function openOperations(array $serverIds): Collection
    {
        return Operation::query()->whereIn('server_id', $serverIds)->whereIn('status', [Operation::QUEUED, Operation::RUNNING])->orderBy('id')->get()
            ->filter(fn (Operation $operation): bool => $operation->isOpen())->values();
    }
}
