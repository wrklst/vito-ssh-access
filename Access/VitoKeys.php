<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Access;

use App\Models\Server;
use App\Models\SshKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use Throwable;

/**
 * The keys Vito itself has to do with: the ones it logs in with, which the plugin never touches, and the ones on
 * its own SSH Keys page, which the plugin only names.
 */
class VitoKeys
{
    /**
     * The material of every key Vito may log in to the server with: the pair it made for this server, the key
     * the server was created with, and the key of the instance that custom servers are added with. Taking one of
     * them out of an account would cut Vito off from the server, and the plugin with it.
     *
     * @return list<string>
     */
    public static function own(Server $server): array
    {
        $lines = [];

        try {
            $lines[] = $server->sshKey()['public_key'];
        } catch (Throwable) {
            // No key pair on the disk; what the server row says is still looked at.
        }

        $lines[] = (string) $server->public_key;

        try {
            $lines[] = (string) @file_get_contents(storage_path((string) config('core.ssh_public_key_name')));
        } catch (Throwable) {
            // An instance without that file.
        }

        return array_values(array_unique(array_filter(array_map(self::material(...), $lines))));
    }

    /**
     * What Vito's own keys for the server are, in short. A look at the server keeps it: when Vito changes its keys
     * (from 4.4 on it rotates them), what the look found is judged by keys that are no longer the ones, and the
     * server is looked at again.
     */
    public static function signature(Server $server): string
    {
        $own = self::own($server);
        sort($own);

        return sha1(implode("\n", $own));
    }

    public static function isOwn(Server $server, string $material): bool
    {
        return in_array($material, self::own($server), true);
    }

    /**
     * The names Vito's own SSH Keys page has for keys, by fingerprint. Vito stores these keys encrypted, so they
     * are read one by one; a key that cannot be read is left out.
     *
     * @return array<string, string>
     */
    public static function named(): array
    {
        $names = [];

        try {
            foreach (SshKey::query()->get() as $key) {
                try {
                    $material = self::material((string) $key->public_key);
                } catch (Throwable) {
                    continue;
                }

                if ($material !== null) {
                    $names[PublicKey::fingerprintOf($material)] = (string) $key->name;
                }
            }
        } catch (Throwable) {
            // Naming keys is a convenience.
        }

        return $names;
    }

    /**
     * The material of a public key line that Vito wrote itself, or null when it holds no key.
     */
    private static function material(string $line): ?string
    {
        $fields = preg_split('/\s+/', trim($line)) ?: [];

        foreach ($fields as $index => $field) {
            if (preg_match('/^(ssh-|ecdsa-|sk-)/', $field) === 1 && PublicKey::isMaterialOf($fields[$index + 1] ?? '', $field)) {
                return $fields[$index + 1];
            }
        }

        return null;
    }
}
