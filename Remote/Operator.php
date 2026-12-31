<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Remote;

use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Accounts;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\AuthorizedKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use Illuminate\Support\Str;
use Throwable;

/**
 * Carries out one operation on its server and writes down how it went: on the operation, on the grant it belongs
 * to, and in the audit trail.
 *
 * What was asked for was checked when it was asked. It is checked again here, right before the script is built:
 * between the two, time has passed and rows can have changed.
 */
class Operator
{
    public function __construct(private readonly Runner $runner) {}

    public function run(Operation $operation): void
    {
        $server = Server::query()->find($operation->server_id);

        if ($server === null) {
            $this->finish($operation, false, 'The server no longer exists in Vito.');

            return;
        }

        try {
            match ($operation->type) {
                Operation::GRANT => $this->grant($operation, $server),
                Operation::REVOKE => $this->revoke($operation, $server),
                Operation::REMOVE => $this->remove($operation, $server),
                Operation::INSPECT => $this->inspect($operation, $server),
                default => $this->finish($operation, false, 'Not an operation of this plugin.'),
            };
        } catch (Throwable $exception) {
            report($exception);
            $this->lost($operation, 'It stopped with an error: '.Str::limit($exception->getMessage(), 300));
        }
    }

    /**
     * An operation that ended without a result. Nothing is assumed about the server: a grant counts as failed,
     * and a grant that was being revoked stays "removing", which the page shows as still having access.
     */
    public function lost(Operation $operation, string $why = 'It did not finish. The logs of the server in Vito may tell why.'): void
    {
        $grant = $operation->grant_id === null ? null : Grant::query()->find($operation->grant_id);
        $server = Server::query()->find($operation->server_id);
        $key = $operation->key_id === null ? null : AccessKey::query()->find($operation->key_id);

        if ($grant !== null && $operation->type === Operation::GRANT && $grant->status === Grant::PENDING) {
            $grant->update(['status' => Grant::FAILED, 'last_error' => $why]);
        }

        if ($grant !== null && $operation->type === Operation::REVOKE) {
            $grant->update(['last_error' => $why]);
        }

        if ($operation->type !== Operation::INSPECT) {
            Event::record($operation->type.'.failed', $this->asker($operation), $key, $server, $operation->linux_user, $why);
        }

        $this->finish($operation, false, $why);
    }

    private function grant(Operation $operation, Server $server): void
    {
        $grant = Grant::query()->find($operation->grant_id);
        $key = AccessKey::query()->find($operation->key_id);

        if ($grant === null) {
            $this->finish($operation, true, 'The grant was taken away before the key went to the server. Nothing was done.');

            return;
        }

        // Its revoke waits right behind this operation. Putting the key in first would be pointless, and
        // marking the grant active would hide that it is being taken away.
        if ($grant->status === Grant::REMOVING) {
            $this->finish($operation, true, 'The grant was revoked before the key went to the server. Nothing was done.');

            return;
        }

        $refusal = $this->refusal($server, $key, $grant->linux_user, true);

        if ($key === null || $refusal !== null) {
            ! in_array($grant->linux_user, Accounts::of($server), true) && $this->isGone($server, $grant->linux_user)
                ? $this->dropGrant($operation, $grant, $server, $key)
                : $this->failGrant($operation, $grant, $server, $key, (string) $refusal);

            return;
        }

        [$ok, $words] = $this->execute($server, $grant->linux_user, Scripts::grant($grant->linux_user, $key->publicKey()), 'ssh-access-grant');

        if (! $ok) {
            $this->isGone($server, $grant->linux_user)
                ? $this->dropGrant($operation, $grant, $server, $key)
                : $this->failGrant($operation, $grant, $server, $key, $words);

            return;
        }

        $how = $words === 'present' ? 'The key was in the account already.' : 'The key was added to the account.';
        $grant->update(['status' => Grant::ACTIVE, 'last_error' => null, 'confirmed_at' => now()]);
        Event::record('grant.active', $this->asker($operation), $key, $server, $grant->linux_user, $how);
        $this->finish($operation, true, $how);
    }

    /**
     * The account does not exist on the server: there is nothing to give access to, and nothing anybody could do.
     */
    private function dropGrant(Operation $operation, Grant $grant, Server $server, ?AccessKey $key): void
    {
        $grant->delete();
        Event::record('grant.dropped', $this->asker($operation), $key, $server, $grant->linux_user, 'The account does not exist on the server.');
        $this->finish($operation, true, 'The account does not exist on the server. Nothing was done.');
    }

    /**
     * Whether the server says that it has no such account. Asked as the user Vito works with, when something failed:
     * nobody can be asked as an account that does not exist. A server that does not answer leaves it open.
     */
    private function isGone(Server $server, string $linuxUser): bool
    {
        return preg_match(Scripts::USER_PATTERN, $linuxUser) === 1
            && $this->execute($server, $server->getSshUser(), Scripts::exists($linuxUser), '') === [true, 'gone'];
    }

    private function failGrant(Operation $operation, Grant $grant, Server $server, ?AccessKey $key, string $why): void
    {
        $grant->update(['status' => Grant::FAILED, 'last_error' => $why]);
        Event::record('grant.failed', $this->asker($operation), $key, $server, $grant->linux_user, $why);
        $this->finish($operation, false, $why);
    }

    private function revoke(Operation $operation, Server $server): void
    {
        $grant = Grant::query()->find($operation->grant_id);
        $key = AccessKey::query()->find($operation->key_id);

        if ($grant === null) {
            $this->finish($operation, true, 'The grant is gone already.');

            return;
        }

        [$ok, $words] = $this->takeOut($server, $key, $grant->linux_user);

        if (! $ok) {
            // The row stays, as "removing" with the reason: the key may still be in the account.
            $grant->update(['status' => Grant::REMOVING, 'last_error' => $words]);
            Event::record('revoke.failed', $this->asker($operation), $key, $server, $grant->linux_user, $words);
            $this->finish($operation, false, $words);

            return;
        }

        $grant->delete();

        // What an earlier inspection read would show the key as if it still had access.
        if ($key !== null) {
            $this->forgetInInspection($server, $grant->linux_user, $key->material);
        }

        Event::record('revoke.done', $this->asker($operation), $key, $server, $grant->linux_user, $words);
        $this->finish($operation, true, $words);
    }

    private function remove(Operation $operation, Server $server): void
    {
        $key = AccessKey::query()->find($operation->key_id);
        $linuxUser = (string) $operation->linux_user;

        // A grant that was made since it was asked for wins: the key is wanted there now.
        if ($key !== null && Grant::query()->where(['key_id' => $key->id, 'server_id' => $server->id, 'linux_user' => $linuxUser])->exists()) {
            $this->finish($operation, false, 'The key has a grant for this account by now. Nothing was removed.');

            return;
        }

        [$ok, $words] = $this->takeOut($server, $key, $linuxUser);

        if ($ok && $key !== null) {
            $this->forgetInInspection($server, $linuxUser, $key->material);
        }

        Event::record($ok ? 'remove.done' : 'remove.failed', $this->asker($operation), $key, $server, $linuxUser, $words);
        $this->finish($operation, $ok, $words);
    }

    /**
     * Take a key out of an account, for a revoke or for a leftover.
     *
     * @return array{0: bool, 1: string} Whether the key is out of the account for certain, and what to tell.
     */
    private function takeOut(Server $server, ?AccessKey $key, string $linuxUser): array
    {
        $refusal = $this->refusal($server, $key, $linuxUser, false);

        if ($key === null || $refusal !== null) {
            return [false, (string) $refusal];
        }

        [$ok, $words] = $this->execute($server, $linuxUser, Scripts::revoke($linuxUser, $key->type, $key->material), 'ssh-access-revoke');

        if (! $ok) {
            return $this->isGone($server, $linuxUser)
                ? [true, 'The account no longer exists on the server, and the key went with it.']
                : [false, $words];
        }

        return [true, $words === 'absent' ? 'The key was not in the account.' : 'The key was taken out of the account.'];
    }

    private function inspect(Operation $operation, Server $server): void
    {
        $accounts = [];
        $keys = 0;
        $failed = 0;
        $gone = [];
        // Every account fails on a server that cannot be reached. It is asked once whether it answers at all.
        $answers = null;

        foreach (Accounts::of($server) as $linuxUser) {
            if (preg_match(Scripts::USER_PATTERN, $linuxUser) !== 1) {
                continue;
            }

            $mark = bin2hex(random_bytes(16));

            try {
                // Not written to the server's logs in Vito: the files list who can log in, and every member of
                // the project can read those logs.
                $output = $this->runner->run($server, $linuxUser, Scripts::read($linuxUser, $mark), '');
            } catch (Throwable $exception) {
                $answers ??= $this->execute($server, $server->getSshUser(), Scripts::exists($server->getSshUser()), '')[0];

                if ($answers && $this->isGone($server, $linuxUser)) {
                    $gone[] = $linuxUser;

                    continue;
                }

                $accounts[$linuxUser] = ['state' => Inspection::FAILED, 'error' => 'The account could not be asked: '.Str::limit($exception->getMessage(), 200), 'keys' => []];
                $failed++;

                continue;
            }

            // What the file holds is cut out before the result is looked for, so no line of it can pass for one.
            $content = null;

            if (preg_match('/^BEGIN-'.$mark.'\R(.*?)\R?END-'.$mark.'$/ms', $output, $match) === 1) {
                $content = $match[1];
                $output = str_replace($match[0], '', $output);
            }

            [$ok, $words] = self::result($output);

            if (! $ok || ($words !== 'missing' && $content === null)) {
                $accounts[$linuxUser] = ['state' => Inspection::FAILED, 'error' => $ok ? 'The server did not answer with the file.' : $words, 'keys' => []];
                $failed++;

                continue;
            }

            $accounts[$linuxUser] = $words === 'missing'
                ? ['state' => Inspection::MISSING, 'error' => null, 'keys' => []]
                : ['state' => Inspection::READ, 'error' => null, 'keys' => AuthorizedKeys::parse((string) $content)];
            $keys += count($accounts[$linuxUser]['keys']);
        }

        $count = count($accounts);

        // Where no account answered, nothing was learned: what an earlier look found stays, with its date.
        if ($failed >= max(1, $count)) {
            $this->finish($operation, false, 'None of the '.$count.' '.Str::plural('account', $count).' could be read. '.(collect($accounts)->first()['error'] ?? ''));

            return;
        }

        Inspection::query()->updateOrCreate(['server_id' => $server->id], ['accounts' => $accounts, 'inspected_at' => now(), 'vito_keys' => VitoKeys::signature($server)]);

        // Access to an account that is not there any more is none.
        foreach (Grant::query()->where('server_id', $server->id)->whereIn('linux_user', $gone)->with('key')->get() as $grant) {
            $grant->delete();
            Event::record('grant.dropped', $this->asker($operation), $grant->key, $server, $grant->linux_user, 'The account does not exist on the server.');
        }

        $this->finish($operation, true, "{$keys} ".Str::plural('key', $keys)." in {$count} ".Str::plural('account', $count).($failed > 0 ? ", {$failed} of them could not be read" : '').'.');
    }

    /**
     * Why nothing may be done with this key in this account, or null. The same checks as when it was asked for.
     */
    private function refusal(Server $server, ?AccessKey $key, string $linuxUser, bool $accountHasToBeKnown): ?string
    {
        return match (true) {
            $key === null => 'The key no longer exists.',
            preg_match(Scripts::USER_PATTERN, $linuxUser) !== 1 => 'Not the name of a Linux user.',
            $accountHasToBeKnown && ! in_array($linuxUser, Accounts::of($server), true) => 'Vito no longer knows an account of that name on the server.',
            VitoKeys::isOwn($server, $key->material) => 'This is the key Vito itself logs in to the server with. It is not touched.',
            default => null,
        };
    }

    /**
     * @return array{0: bool, 1: string} Whether the script reported success, and what it said.
     */
    private function execute(Server $server, string $linuxUser, string $script, string $log): array
    {
        try {
            return self::result($this->runner->run($server, $linuxUser, $script, $log));
        } catch (Throwable $exception) {
            return [false, 'The server could not be reached or refused the script: '.Str::limit($exception->getMessage(), 200)];
        }
    }

    /**
     * The last line a script reports with decides. Without one nothing is known, which is not a success.
     *
     * @return array{0: bool, 1: string}
     */
    public static function result(string $output): array
    {
        $result = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^'.Scripts::RESULT.' (ok|failed)(?: (.*))?$/', trim($line), $match) === 1) {
                $result = [$match[1] === 'ok', Str::limit((string) preg_replace('/[^\x20-\x7E]/', '?', $match[2] ?? ''), 300)];
            }
        }

        return $result ?? [false, 'The script did not report a result.'];
    }

    private function forgetInInspection(Server $server, string $linuxUser, string $material): void
    {
        $inspection = Inspection::query()->where('server_id', $server->id)->first();
        $accounts = $inspection->accounts ?? [];

        if ($inspection === null || ! isset($accounts[$linuxUser])) {
            return;
        }

        $accounts[$linuxUser]['keys'] = array_values(array_filter($accounts[$linuxUser]['keys'], fn (array $line): bool => $line['material'] !== $material));
        $inspection->update(['accounts' => $accounts]);
    }

    private function finish(Operation $operation, bool $ok, string $result): void
    {
        $operation->update(['status' => $ok ? Operation::DONE : Operation::FAILED, 'result' => $result, 'finished_at' => now()]);
    }

    private function asker(Operation $operation): ?User
    {
        return $operation->user_id === null ? null : User::query()->find($operation->user_id);
    }
}
