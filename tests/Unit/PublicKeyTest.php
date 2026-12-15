<?php

use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;

require_once __DIR__.'/../fixtures.php';

test('a public key is taken apart into type, material and comment', function (): void {
    $key = PublicKey::parse('  '.sshaKey('alice', 'alice@laptop')."\n");

    expect($key->type)->toBe('ssh-ed25519')
        ->and($key->material)->toBe(sshaMaterial('alice'))
        ->and($key->comment)->toBe('alice@laptop')
        ->and($key->line())->toBe(sshaKey('alice', 'alice@laptop'))
        ->and(PublicKey::parse(sshaKey('alice'))->line())->toBe(sshaKey('alice'))
        ->and(PublicKey::parse(sshaKey('deploy', 'CI (shop.example)', 'ssh-rsa'))->type)->toBe('ssh-rsa');
});

test('the fingerprint is the one ssh-keygen prints', function (): void {
    // Two keys made with ssh-keygen for this test, whose private halves were thrown away at once. The fingerprints
    // are what `ssh-keygen -lf` printed for them.
    $ed25519 = PublicKey::parse('ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBxtCUoUtzWkdRePLmBNz+wfpndp75Bl79R8nBSh5Zxk example');
    $ecdsa = PublicKey::parse('ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEhsqhVdPb2XB10ek/6GurnIriGIuHvHpjqw1WGeNMhEFR1TUino+lE8q2Ck7A7Dbh58WBjLnxq+JcNieZ5cDeU= example');

    expect($ed25519->fingerprint())->toBe('SHA256:CbMMOPfH8w65J3CH8793Du1w/1XTRfXD20vQ4k3/Ihg')
        ->and($ecdsa->fingerprint())->toBe('SHA256:KUoD3xS5pfGSTADI0WzfXU59OamXHDpE76H5hzarRIE')
        // The comment is not part of what a key is.
        ->and(PublicKey::parse(sshaKey('alice', 'one'))->fingerprint())->toBe(PublicKey::parse(sshaKey('alice', 'two'))->fingerprint())
        ->and(PublicKey::parse(sshaKey('alice'))->fingerprint())->not->toBe(PublicKey::parse(sshaKey('bob'))->fingerprint());
});

test('what is not exactly one plain public key is refused', function (string $input): void {
    expect(fn () => PublicKey::parse($input))->toThrow(InvalidArgumentException::class);
})->with([
    'nothing' => [''],
    'only a type' => ['ssh-ed25519'],
    'a second line' => [sshaKey('alice')."\n".sshaKey('mallory')],
    'a second line with a carriage return' => [sshaKey('alice')."\r".sshaKey('mallory')],
    'a line break in the comment' => [sshaKey('alice')." alice\nssh-ed25519 AAAA"],
    'a null byte' => [sshaKey('alice')."\0"],
    'options in front' => ['from="198.51.100.7" '.sshaKey('alice')],
    'a command in front' => ['command="/bin/sh" '.sshaKey('alice')],
    'an unknown type' => [str_replace('ssh-ed25519 ', 'ssh-dss ', sshaKey('alice'))],
    'material of another type' => ['ssh-rsa '.sshaMaterial('alice')],
    'material that is no base64' => ['ssh-ed25519 AAAA$(reboot)'],
    'material that is cut off' => ['ssh-ed25519 '.substr(sshaMaterial('alice'), 0, 20)],
    'material without a key in it' => ['ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519')],
    'shell in the comment' => [sshaKey('alice').' $(reboot)'],
    'a backtick in the comment' => [sshaKey('alice').' `reboot`'],
    'a quote in the comment' => [sshaKey('alice')." it's"],
    'a semicolon in the comment' => [sshaKey('alice').' a; rm -rf /'],
    'letters outside ASCII in the comment' => [sshaKey('alice').' jörg'],
    'a comment without end' => [sshaKey('alice').' '.str_repeat('a', 201)],
    'a private key' => ['-----BEGIN OPENSSH PRIVATE KEY-----'],
    'too long to be a key' => ['ssh-rsa '.str_repeat('A', 9000)],
]);
