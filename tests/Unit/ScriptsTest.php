<?php

use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Operator;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Scripts;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../fixtures.php';

beforeEach(function (): void {
    $this->homes = sshaTemporaryDirectory();
    mkdir("{$this->homes}/shop", 0700);
    $this->file = "{$this->homes}/shop/.ssh/authorized_keys";
    $this->run = fn (string $script, string $user = 'shop'): array => Operator::result(SshaLocalRunner::bash($script, $user, $this->homes));
});

afterEach(function (): void {
    sshaRemoveDirectory($this->homes);
});

function sshaSyntax(string $script): Process
{
    $process = new Process(['bash', '-n'], null, null, $script);
    $process->run();

    return $process;
}

test('every script is valid shell, also inside the wrapper Vito puts around it', function (string $name, string $script): void {
    expect(sshaSyntax($script)->getErrorOutput())->toBe('')
        ->and(sshaSyntax($script)->isSuccessful())->toBeTrue();

    // What Vito's connection sends for another account: the script as a here-document for `sudo -u … bash -s`.
    $wrapped = "sudo -u 'shop' bash -s <<'VITO_SSH_abc'\ncd ~ || { echo 'VITO_SSH_ERROR: failed to cd to home directory' >&2; exit 1; }\nset -e; {$script}\nVITO_SSH_abc";

    expect(sshaSyntax($wrapped)->isSuccessful())->toBeTrue()
        // Vito takes this word anywhere in the output for a failure.
        ->and($script)->not->toContain('VITO_SSH');
})->with([
    'grant' => fn () => ['grant', Scripts::grant('shop', PublicKey::parse(sshaKey('alice', 'alice@laptop (work)')))],
    'revoke' => fn () => ['revoke', Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice'))],
    'read' => fn () => ['read', Scripts::read('shop', str_repeat('ab', 16))],
    'exists' => fn () => ['exists', Scripts::exists('shop')],
]);

test('a name that is not the name of a linux user never reaches a script', function (string $user): void {
    $key = PublicKey::parse(sshaKey('alice'));

    expect(fn () => Scripts::grant($user, $key))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::revoke($user, $key->type, $key->material))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::read($user, str_repeat('ab', 16)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::exists($user))->toThrow(InvalidArgumentException::class);
})->with([
    [''], ['root; reboot'], ['$(reboot)'], ['`id`'], ["shop\nroot"], ["shop'"], ['shop root'], ['../root'], ['-u'], ['Shop'], ['shop/..'], [str_repeat('a', 33)], ['шоп'],
]);

test('material that is not a key and a mark that is not one never reach a script', function (): void {
    expect(fn () => Scripts::revoke('shop', 'ssh-ed25519', "AAAA' ; reboot ; '"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::revoke('shop', 'ssh-ed25519', '.*'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::revoke('shop', 'ssh-rsa', sshaMaterial('alice')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Scripts::read('shop', "x\nEND"))->toThrow(InvalidArgumentException::class);
});

test('the comment of a key is quoted, whatever the checks let through', function (): void {
    // Everything PublicKey lets through in a comment that means something to a shell.
    $key = PublicKey::parse(sshaKey('alice', 'a (b) [c] = d, e: f/g + h'));

    expect(($this->run)(Scripts::grant('shop', $key)))->toBe([true, 'added'])
        ->and(file_get_contents($this->file))->toBe($key->line()."\n")
        // Nothing but .ssh came into being: no word of the comment was taken for a command or a path.
        ->and(array_values(array_diff(scandir("{$this->homes}/shop"), ['.', '..'])))->toBe(['.ssh']);
});

test('granting creates .ssh and authorized_keys with the modes sshd asks for and adds the key once', function (): void {
    $alice = PublicKey::parse(sshaKey('alice', 'alice@laptop'));

    expect(($this->run)(Scripts::grant('shop', $alice)))->toBe([true, 'added'])
        ->and(substr(sprintf('%o', fileperms(dirname($this->file))), -3))->toBe('700')
        ->and(substr(sprintf('%o', fileperms($this->file)), -3))->toBe('600')
        ->and(file_get_contents($this->file))->toBe($alice->line()."\n")
        // Again: nothing changes.
        ->and(($this->run)(Scripts::grant('shop', $alice)))->toBe([true, 'present'])
        ->and(file_get_contents($this->file))->toBe($alice->line()."\n")
        // The same key under another comment is the same key.
        ->and(($this->run)(Scripts::grant('shop', PublicKey::parse(sshaKey('alice', 'another comment')))))->toBe([true, 'present'])
        ->and(file_get_contents($this->file))->toBe($alice->line()."\n");
});

test('granting keeps what is in the file, repairs its modes and a missing line break at the end', function (): void {
    mkdir(dirname($this->file), 0755);
    file_put_contents($this->file, "# keys of the shop\n".sshaKey('bob', 'bob'));
    chmod($this->file, 0644);

    expect(($this->run)(Scripts::grant('shop', PublicKey::parse(sshaKey('alice', 'alice')))))->toBe([true, 'added'])
        ->and(file_get_contents($this->file))->toBe("# keys of the shop\n".sshaKey('bob', 'bob')."\n".sshaKey('alice', 'alice')."\n")
        ->and(substr(sprintf('%o', fileperms(dirname($this->file))), -3))->toBe('700')
        ->and(substr(sprintf('%o', fileperms($this->file)), -3))->toBe('600');
});

test('a key that is in the file with options counts as there and is not added a second time', function (): void {
    mkdir(dirname($this->file), 0700);
    file_put_contents($this->file, 'from="198.51.100.7" '.sshaKey('alice', 'restricted')."\n");

    expect(($this->run)(Scripts::grant('shop', PublicKey::parse(sshaKey('alice')))))->toBe([true, 'present'])
        ->and(file_get_contents($this->file))->toBe('from="198.51.100.7" '.sshaKey('alice', 'restricted')."\n");
});

test('revoking takes out every line of exactly that key and leaves the rest byte for byte', function (): void {
    mkdir(dirname($this->file), 0700);
    $rest = [
        '# keys of the shop',
        '',
        sshaKey('bob', 'bob@desk'),
        // Alice's key as text inside an option of another key, and commented out: neither is her key.
        'command="echo '.sshaKey('alice').'" '.sshaKey('backup', 'backup', 'ssh-rsa'),
        '# '.sshaKey('alice', 'kept as a note'),
        sshaKey('carol', sshaMaterial('alice')),
    ];
    file_put_contents($this->file, implode("\n", [
        $rest[0], $rest[1], sshaKey('alice', 'alice@laptop'), $rest[2], 'from="203.0.113.9",no-pty '.sshaKey('alice', 'second line'), $rest[3], $rest[4], "\t".sshaKey('alice'), $rest[5],
    ])."\n");

    expect(($this->run)(Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice'))))->toBe([true, 'removed 3'])
        ->and(file_get_contents($this->file))->toBe(implode("\n", $rest)."\n")
        ->and(substr(sprintf('%o', fileperms($this->file)), -3))->toBe('600')
        ->and(glob(dirname($this->file).'/authorized_keys.*'))->toBe([])
        // Again: nothing to do, nothing changes.
        ->and(($this->run)(Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice'))))->toBe([true, 'absent'])
        ->and(file_get_contents($this->file))->toBe(implode("\n", $rest)."\n");
});

test('revoking where there is no file, or no such key, changes nothing', function (): void {
    expect(($this->run)(Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice'))))->toBe([true, 'absent'])
        ->and(file_exists(dirname($this->file)))->toBeFalse();

    mkdir(dirname($this->file), 0700);
    file_put_contents($this->file, sshaKey('bob'));

    expect(($this->run)(Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice'))))->toBe([true, 'absent'])
        ->and(file_get_contents($this->file))->toBe(sshaKey('bob'));
});

test('a link in the place of authorized_keys is not replaced when a key is revoked', function (): void {
    mkdir(dirname($this->file), 0700);
    file_put_contents("{$this->homes}/shop/elsewhere", sshaKey('alice')."\n");
    symlink("{$this->homes}/shop/elsewhere", $this->file);

    [$ok, $words] = ($this->run)(Scripts::revoke('shop', 'ssh-ed25519', sshaMaterial('alice')));

    expect($ok)->toBeFalse()
        ->and($words)->toContain('not a plain file')
        ->and(is_link($this->file))->toBeTrue()
        ->and(file_get_contents("{$this->homes}/shop/elsewhere"))->toBe(sshaKey('alice')."\n");
});

test('a script refuses to run as another account than the one it was made for', function (): void {
    mkdir("{$this->homes}/root", 0700);

    [$ok, $words] = Operator::result(SshaLocalRunner::bash(Scripts::grant('shop', PublicKey::parse(sshaKey('alice'))), 'root', $this->homes));

    expect($ok)->toBeFalse()
        ->and($words)->toContain('runs as root and not as shop')
        ->and(file_exists("{$this->homes}/root/.ssh"))->toBeFalse()
        ->and(file_exists(dirname($this->file)))->toBeFalse();
});

test('an account without a home directory is reported, not guessed at', function (): void {
    [$ok, $words] = ($this->run)(Scripts::grant('nohome', PublicKey::parse(sshaKey('alice'))), 'nohome');

    expect($ok)->toBeFalse()->and($words)->toContain('no home directory');
});

test('reading prints the file between marks and tells a missing file apart', function (): void {
    $mark = bin2hex(random_bytes(16));

    expect(Operator::result(SshaLocalRunner::bash(Scripts::read('shop', $mark), 'shop', $this->homes)))->toBe([true, 'missing']);

    mkdir(dirname($this->file), 0700);
    file_put_contents($this->file, sshaKey('alice', 'alice'));

    $output = SshaLocalRunner::bash(Scripts::read('shop', $mark), 'shop', $this->homes);

    expect($output)->toContain("BEGIN-{$mark}\n".sshaKey('alice', 'alice')."\nEND-{$mark}")
        ->and(Operator::result($output))->toBe([true, 'read']);
});

test('only the last line a script reports with counts, and none is a failure', function (): void {
    expect(Operator::result("noise\nSSH_ACCESS_RESULT ok added\n"))->toBe([true, 'added'])
        ->and(Operator::result("SSH_ACCESS_RESULT ok added\nSSH_ACCESS_RESULT failed The key is not in the file."))->toBe([false, 'The key is not in the file.'])
        ->and(Operator::result('fake output'))->toBe([false, 'The script did not report a result.'])
        ->and(Operator::result(''))->toBe([false, 'The script did not report a result.'])
        ->and(Operator::result(' text SSH_ACCESS_RESULT ok added'))->toBe([false, 'The script did not report a result.']);
});
