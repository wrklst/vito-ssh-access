<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Support;

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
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
     * How a grant reads: its status, and the plain truth about whether the key can log in.
     *
     * @return array{label: string, tone: string, hint: string}
     */
    public static function status(Grant $grant): array
    {
        return match ($grant->status) {
            Grant::ACTIVE => ['label' => 'Active', 'tone' => 'ok', 'hint' => 'The server confirmed the key in this account'.($grant->confirmed_at ? ' '.$grant->confirmed_at->diffForHumans() : '').'.'],
            Grant::PENDING => ['label' => 'Pending', 'tone' => 'info', 'hint' => 'The key is on its way to the server.'],
            Grant::REMOVING => $grant->last_error === null
                ? ['label' => 'Removing', 'tone' => 'info', 'hint' => 'The key is being taken out of the account. Until that is confirmed it can still log in.']
                : ['label' => 'Removal failed', 'tone' => 'bad', 'hint' => 'The key may still be able to log in. '.$grant->last_error],
            default => ['label' => 'Failed', 'tone' => 'bad', 'hint' => 'The key could not be put into the account; whether it is there is not known. '.$grant->last_error],
        };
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
     * Whether something was done on the server since it was last looked at, so that the look may be out of date.
     */
    public static function inspectionIsStale(Server $server, ?Inspection $inspection): bool
    {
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
