<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Keys;

use InvalidArgumentException;

/**
 * A public key as OpenSSH writes it: type, key material in base64, and an optional comment.
 *
 * Everything a person pastes into the plugin passes through here before it is stored or goes near a shell. Only
 * what is needed is let through: a known type, material that really is a key of that type, a comment of harmless
 * characters. A key is recognised by its material everywhere, never by its comment: the comment is free text.
 */
final class PublicKey
{
    /** The types sshd of a current Ubuntu accepts. ssh-dss is left out: OpenSSH no longer accepts it. */
    public const array TYPES = [
        'ssh-ed25519',
        'ssh-rsa',
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
        'sk-ssh-ed25519@openssh.com',
        'sk-ecdsa-sha2-nistp256@openssh.com',
    ];

    /** A 16384 bit RSA key has less than 3000 characters; nothing sensible is longer than this. */
    private const int MAX_LENGTH = 8192;

    private const int MAX_COMMENT = 200;

    private function __construct(
        public readonly string $type,
        public readonly string $material,
        public readonly string $comment,
    ) {}

    /**
     * @throws InvalidArgumentException with a sentence that can be shown to the person who pasted the key
     */
    public static function parse(string $input): self
    {
        $input = trim($input, " \t\r\n");

        if ($input === '') {
            throw new InvalidArgumentException('The public key is empty.');
        }

        if (strlen($input) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('The public key is too long to be one.');
        }

        // One line of printable ASCII. A line break would be a second line in authorized_keys, written by whoever
        // pasted the key; anything outside ASCII has no place in a key and is refused in the comment as well.
        if (preg_match('/^[\x20-\x7E]+$/D', $input) !== 1) {
            throw new InvalidArgumentException('The public key has to be one line of plain characters. Paste the single line of the .pub file; if its comment has special characters, leave the comment out.');
        }

        if (str_contains($input, 'PRIVATE KEY')) {
            throw new InvalidArgumentException('This is a private key. Never paste it anywhere; the public key is in the file ending in .pub.');
        }

        if (preg_match('/^(\S+) +(\S+)(?: +(.*))?$/D', $input, $match) !== 1) {
            throw new InvalidArgumentException('The public key has to start with its type, such as ssh-ed25519, followed by the key.');
        }

        [$type, $material, $comment] = [$match[1], $match[2], trim($match[3] ?? '')];

        // Options in front of a key (from="…", command="…") change what the key may do on a server. The plugin
        // grants plain access and does not take them over from pasted text.
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('The public key has to start with one of: '.implode(', ', self::TYPES).'. Options in front of the key are not accepted.');
        }

        if (! self::isMaterialOf($material, $type)) {
            throw new InvalidArgumentException("This is not a complete {$type} key. Paste the whole line of the .pub file.");
        }

        if (strlen($comment) > self::MAX_COMMENT || preg_match('/^[A-Za-z0-9 @._+:=,\/()\[\]-]*$/D', $comment) !== 1) {
            throw new InvalidArgumentException('The comment at the end of the key has characters that are not accepted. Leave the comment out; the name you give the key says whose it is.');
        }

        return new self($type, $material, $comment);
    }

    /**
     * Whether the text is base64 the way OpenSSH writes it, and holds a key of the given type: the material
     * starts with the name of its own type.
     */
    public static function isMaterialOf(string $material, string $type): bool
    {
        if (preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $material) !== 1 || strlen($material) % 4 !== 0) {
            return false;
        }

        $blob = base64_decode($material, true);

        if ($blob === false || base64_encode($blob) !== $material || strlen($blob) < 4) {
            return false;
        }

        $length = unpack('N', substr($blob, 0, 4))[1] ?? 0;

        // After the name of the type the key itself has to follow.
        return $length === strlen($type) && substr($blob, 4, $length) === $type && strlen($blob) > 4 + $length + 4;
    }

    /**
     * The fingerprint as `ssh-keygen -lf` and the log of sshd print it.
     */
    public static function fingerprintOf(string $material): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode($material, true), true)), '=');
    }

    public function fingerprint(): string
    {
        return self::fingerprintOf($this->material);
    }

    /**
     * The line that goes into authorized_keys.
     */
    public function line(): string
    {
        return rtrim("{$this->type} {$this->material} {$this->comment}");
    }
}
