<?php

// Keys and a stand-in for a server, for the tests.
//
// No test talks to a server. The scripts the plugin would send over SSH are run here instead, with bash, against
// a directory per account below a temporary directory: the same text that would run on a server, with the three
// commands replaced that ask the system who and where the account is (id, getent) or that only exist on Linux
// (flock). So the tests see what the scripts really do to an authorized_keys file.

use App\Exceptions\SSHCommandError;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
use Symfony\Component\Process\Process;

/**
 * A public key line that is made up but has the shape of a real one: the same seed gives the same key.
 */
function sshaKey(string $seed, string $comment = '', string $type = 'ssh-ed25519'): string
{
    $body = $type === 'ssh-rsa'
        ? pack('N', 3)."\x01\x00\x01".pack('N', 257)."\x00".substr(str_repeat(hash('sha512', $seed, true), 4), 0, 256)
        : pack('N', 32).hash('sha256', $seed, true);

    return rtrim($type.' '.base64_encode(pack('N', strlen($type)).$type.$body).' '.$comment);
}

function sshaMaterial(string $seed, string $type = 'ssh-ed25519'): string
{
    return explode(' ', sshaKey($seed, '', $type))[1];
}

/**
 * Stands in for the SSH connection: runs each script with bash against a home directory per server and account.
 */
class SshaLocalRunner extends Runner
{
    /** @var list<array{server: int, user: string, script: string, log: string}> */
    public array $calls = [];

    /**
     * Accounts that do not exist on the "server": asking as them fails, as `sudo -u` would.
     *
     * @var list<string>
     */
    public array $gone = [];

    public bool $unreachable = false;

    public function __construct(public readonly string $root) {}

    public function home(Server $server, string $user): string
    {
        return "{$this->root}/{$server->id}/{$user}";
    }

    public function file(Server $server, string $user): string
    {
        return $this->home($server, $user).'/.ssh/authorized_keys';
    }

    /**
     * Put content into the authorized_keys of an account, as if somebody had done so on the server.
     */
    public function put(Server $server, string $user, string $content): void
    {
        @mkdir(dirname($this->file($server, $user)), 0700, true);
        file_put_contents($this->file($server, $user), $content);
    }

    public function content(Server $server, string $user): ?string
    {
        return is_file($this->file($server, $user)) ? (string) file_get_contents($this->file($server, $user)) : null;
    }

    public function run(Server $server, string $linuxUser, string $script, string $log = ''): string
    {
        $this->calls[] = ['server' => $server->id, 'user' => $linuxUser, 'script' => $script, 'log' => $log];

        if ($this->unreachable || in_array($linuxUser, $this->gone, true)) {
            throw new SSHCommandError(message: 'SSH command failed with an error');
        }

        @mkdir($this->home($server, $linuxUser), 0700, true);

        return self::bash($script, $linuxUser, "{$this->root}/{$server->id}", $this->gone);
    }

    /**
     * Run a script the way Vito's connection does (`set -e; ` in front, handed to bash on its input), as an
     * account whose home is a directory below $homes.
     *
     * @param  list<string>  $gone
     */
    public static function bash(string $script, string $user, string $homes, array $gone = []): string
    {
        $stubs = implode("\n", [
            'SSHA_USER='.escapeshellarg($user),
            'SSHA_HOMES='.escapeshellarg($homes),
            'SSHA_GONE='.escapeshellarg(' '.implode(' ', $gone).' '),
            'id() { if [ "$1" = "-un" ]; then echo "$SSHA_USER"; else case "$SSHA_GONE" in *" $2 "*) return 1 ;; *) echo 1000 ;; esac; fi; }',
            'getent() { echo "$2:x:1000:1000::$SSHA_HOMES/$2:/bin/bash"; }',
            'flock() { return 0; }',
        ]);

        $process = new Process(['bash', '-s'], null, ['HOME' => '/nonexistent'], $stubs."\nset -e; ".$script."\n");
        $process->run();

        if (! $process->isSuccessful()) {
            throw new SSHCommandError(message: 'SSH command failed with an error: '.$process->getErrorOutput());
        }

        return $process->getOutput();
    }
}

function sshaTemporaryDirectory(): string
{
    $directory = sys_get_temp_dir().'/ssh-access-test-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700, true);

    return $directory;
}

/**
 * Remove a temporary directory with what is in it. Links are removed, never followed.
 */
function sshaRemoveDirectory(string $directory): void
{
    foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
        $path = "{$directory}/{$entry}";
        is_dir($path) && ! is_link($path) ? sshaRemoveDirectory($path) : unlink($path);
    }

    rmdir($directory);
}
