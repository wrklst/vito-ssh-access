<?php

use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\AuthorizedKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;

require_once __DIR__.'/../fixtures.php';

test('an authorized_keys file is read the way sshd reads it', function (): void {
    $keys = AuthorizedKeys::parse(implode("\n", [
        '# Keys of the shop, do not edit by hand',
        '',
        sshaKey('alice', 'alice@laptop'),
        "   \t ",
        'from="198.51.100.7,*.example.com" '.sshaKey('bob', 'bob from the office'),
        'command="/usr/bin/rrsync -ro /srv/shop",no-pty,no-port-forwarding '.sshaKey('backup', '', 'ssh-rsa'),
        '# '.sshaKey('commented-out', 'was removed'),
        "\t".sshaKey('indented').'   ',
        'no-agent-forwarding,environment="NOTE=say \"hi\" ssh-ed25519 AAAA" '.sshaKey('quoted', 'with a quote in an option'),
        'this line is not a key',
        'ssh-ed25519 AAAAnotakey broken',
        'ssh-rsa '.sshaMaterial('alice').' type and material do not fit',
        sshaKey('last', 'no line break at the end'),
    ]));

    expect(array_column($keys, 'material'))->toBe([
        sshaMaterial('alice'), sshaMaterial('bob'), sshaMaterial('backup', 'ssh-rsa'), sshaMaterial('indented'), sshaMaterial('quoted'), sshaMaterial('last'),
    ])
        ->and(array_column($keys, 'line'))->toBe([3, 5, 6, 8, 9, 13])
        ->and(array_column($keys, 'type'))->toBe(['ssh-ed25519', 'ssh-ed25519', 'ssh-rsa', 'ssh-ed25519', 'ssh-ed25519', 'ssh-ed25519'])
        ->and(array_column($keys, 'comment'))->toBe(['alice@laptop', 'bob from the office', '', '', 'with a quote in an option', 'no line break at the end'])
        ->and(array_column($keys, 'options'))->toBe([
            '',
            'from="198.51.100.7,*.example.com"',
            'command="/usr/bin/rrsync -ro /srv/shop",no-pty,no-port-forwarding',
            '',
            'no-agent-forwarding,environment="NOTE=say \"hi\" ssh-ed25519 AAAA"',
            '',
        ])
        ->and($keys[0]['fingerprint'])->toBe(PublicKey::parse(sshaKey('alice'))->fingerprint());
});

test('windows line ends, an empty file and unprintable text do no harm', function (): void {
    expect(AuthorizedKeys::parse(''))->toBe([])
        ->and(AuthorizedKeys::parse("\n\n# nothing\n"))->toBe([])
        ->and(array_column(AuthorizedKeys::parse(sshaKey('alice', 'a')."\r\n".sshaKey('bob', 'b')."\r\n"), 'comment'))->toBe(['a', 'b'])
        // Free text from a server is cut and cleaned before it is stored or shown.
        ->and(AuthorizedKeys::parse(sshaKey('alice')." caf\xC3\xA9 \x1B[31m<script>")[0]['comment'])->toBe('caf?? ?[31m<script>')
        ->and(strlen(AuthorizedKeys::parse(sshaKey('alice').' '.str_repeat('x', 5000))[0]['comment']))->toBeLessThan(210);
});

test('the same key twice in a file is two lines', function (): void {
    $keys = AuthorizedKeys::parse(sshaKey('alice', 'one')."\n".'from="203.0.113.9" '.sshaKey('alice', 'two')."\n");

    expect($keys)->toHaveCount(2)
        ->and($keys[0]['fingerprint'])->toBe($keys[1]['fingerprint']);
});
