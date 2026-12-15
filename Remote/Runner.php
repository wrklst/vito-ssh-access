<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Remote;

use App\Exceptions\SSHError;
use App\Models\Server;

/**
 * Runs a script on a server as one of its Linux users, through Vito's own SSH connection: Vito logs in as the
 * SSH user of the server and, for any other account, hands the script to `sudo -u <user> bash -s`.
 */
class Runner
{
    /**
     * @param  string  $log  Name of the entry in the server's logs in Vito; empty for none.
     *
     * @throws SSHError
     */
    public function run(Server $server, string $linuxUser, string $script, string $log = ''): string
    {
        return $server->ssh($linuxUser)->exec($script, $log, timeout: 120);
    }
}
