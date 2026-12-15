<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Keys;

/**
 * Reads the content of an authorized_keys file the way sshd does: one key per line, optionally with options in
 * front of it, blank lines and lines starting with # ignored.
 *
 * What is in such a file was written by whoever had the account, so nothing in it is trusted: a line is only a key
 * when its material is a real key of the type it names, and comments and options are cut to a length that can be shown.
 */
final class AuthorizedKeys
{
    private const int SHOWN = 200;

    /**
     * @return list<array{line: int, type: string, material: string, fingerprint: string, comment: string, options: string}>
     */
    public static function parse(string $content): array
    {
        $keys = [];

        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $index => $line) {
            $line = trim($line, " \t");

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            $key = self::parseLine($line);

            if ($key !== null) {
                $keys[] = ['line' => $index + 1, ...$key, 'fingerprint' => PublicKey::fingerprintOf($key['material'])];
            }
        }

        return $keys;
    }

    /**
     * @return ?array{type: string, material: string, comment: string, options: string}
     */
    private static function parseLine(string $line): ?array
    {
        $fields = self::fields($line);

        foreach ($fields as $index => $field) {
            if (preg_match('/^(ssh-|ecdsa-|sk-)/', $field['text']) !== 1) {
                continue;
            }

            $material = $fields[$index + 1]['text'] ?? '';

            // The first field that looks like a type decides, as it does for sshd. Material that is no key of that
            // type makes the line one sshd does not accept either.
            if (! PublicKey::isMaterialOf($material, $field['text'])) {
                return null;
            }

            $after = $fields[$index + 1]['end'];

            return [
                'type' => $field['text'],
                'material' => $material,
                'comment' => self::shown(trim(substr($line, $after))),
                'options' => self::shown(trim(substr($line, 0, $field['start']))),
            ];
        }

        return null;
    }

    /**
     * The line cut at blanks and tabs, except inside double quotes: the options in front of a key can hold quoted
     * text with blanks, such as command="/usr/bin/rrsync -ro /srv".
     *
     * @return list<array{text: string, start: int, end: int}>
     */
    private static function fields(string $line): array
    {
        $fields = [];
        $start = null;
        $quoted = false;
        $length = strlen($line);

        for ($i = 0; $i <= $length; $i++) {
            $char = $i < $length ? $line[$i] : ' ';

            if ($quoted && $char === '\\' && $i + 1 < $length) {
                $i++;

                continue;
            }

            if ($char === '"' && $i < $length) {
                $quoted = ! $quoted;
                $start ??= $i;

                continue;
            }

            if (($char === ' ' || $char === "\t") && (! $quoted || $i === $length)) {
                if ($start !== null) {
                    $fields[] = ['text' => substr($line, $start, $i - $start), 'start' => $start, 'end' => $i];
                    $start = null;
                }

                continue;
            }

            $start ??= $i;
        }

        return $fields;
    }

    /**
     * Free text from the server, made safe to store and show: printable characters only, and not endless.
     */
    private static function shown(string $text): string
    {
        $text = (string) preg_replace('/[^\x20-\x7E]/', '?', $text);

        return strlen($text) > self::SHOWN ? substr($text, 0, self::SHOWN).'…' : $text;
    }
}
