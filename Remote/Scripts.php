<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Remote;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use InvalidArgumentException;

/**
 * The shell that runs on a server: add a key to the authorized_keys of an account, take it out again, read the file.
 *
 * Every script runs as the account it is about, the way Vito itself deploys keys (`sudo -u <user> bash -s`), and
 * never as root on behalf of somebody else. What an account can do to its own `.ssh` (a link in place of the
 * file, say) can therefore never make the plugin write somewhere that account could not write itself, and the
 * files it creates belong to the right owner without a chown.
 *
 * Only two kinds of values reach these scripts, the name of a Linux user and a public key, and both are checked
 * here again, whatever the caller did, and then quoted for the shell. A script reports through its last line,
 * which starts with RESULT; it does not rely on exit codes, because Vito turns every failure into the same message.
 */
final class Scripts
{
    public const string RESULT = 'SSH_ACCESS_RESULT';

    public const string USER_PATTERN = '/^[a-z_][a-z0-9_-]{0,31}$/D';

    /**
     * Matches like Vito's own script for removing a key: a line belongs to a key when the field after its type is
     * the key's material, with quoted option text left out of the search. Lines that are comments never match.
     */
    private const string AWK_MATERIAL = <<<'AWK'
    function material(line,    n, f, i) {
        sub(/^[ \t]+/, "", line)
        if (line == "" || line ~ /^#/) return ""
        gsub(/"([^"\\]|\\.)*"/, "", line)
        n = split(line, f, /[ \t]+/)
        for (i = 1; i < n; i++) if (f[i] ~ /^(ssh-|ecdsa-|sk-)/) return f[i + 1]
        return ""
    }
    AWK;

    /**
     * Add the key to the account's authorized_keys unless it is there already.
     */
    public static function grant(string $user, PublicKey $key): string
    {
        $line = escapeshellarg($key->line());

        return self::head($user, $key->material).<<<BASH

        mkdir -p "\$DIR" 2>/dev/null || fail "The directory .ssh could not be created in \$HOME_DIR."
        [ -d "\$DIR" ] && [ -O "\$DIR" ] || fail "\$DIR is not a directory of \$WHO. sshd would not accept keys from it."
        chmod 700 "\$DIR" || fail "The mode of \$DIR could not be set."
        take_lock
        if [ ! -e "\$FILE" ]; then
            (umask 077 && : > "\$FILE") || fail "\$FILE could not be created."
        fi
        [ -f "\$FILE" ] && [ -O "\$FILE" ] || fail "\$FILE is not a file of \$WHO. sshd would not accept keys from it."
        chmod 600 "\$FILE" || fail "The mode of \$FILE could not be set."
        if [ "\$(count_key "\$FILE")" -gt 0 ]; then
            HOW=present
        else
            # A file whose last line has no line break would get the key appended to that line.
            if [ -s "\$FILE" ] && [ -n "\$(tail -c 1 "\$FILE")" ]; then
                printf '\\n' >> "\$FILE" || fail "\$FILE could not be written."
            fi
            printf '%s\\n' {$line} >> "\$FILE" || fail "\$FILE could not be written."
            HOW=added
        fi
        [ "\$(count_key "\$FILE")" -gt 0 ] || fail "The key is not in \$FILE after writing it."
        echo "\$RESULT ok \$HOW"
        BASH;
    }

    /**
     * Take every line with this key out of the account's authorized_keys, and nothing else.
     */
    public static function revoke(string $user, string $type, string $material): string
    {
        if (! PublicKey::isMaterialOf($material, $type)) {
            throw new InvalidArgumentException('Not a public key.');
        }

        return self::head($user, $material).<<<'BASH'

        if [ ! -e "$FILE" ]; then
            echo "$RESULT ok absent"
            exit 0
        fi
        # Replacing a link by a file would change what the account set up; nothing is done to it.
        [ -f "$FILE" ] && [ ! -L "$FILE" ] || fail "$FILE is not a plain file. It was not changed."
        take_lock
        FOUND=$(count_key "$FILE")
        if [ "$FOUND" -eq 0 ]; then
            echo "$RESULT ok absent"
            exit 0
        fi
        TMP=$(mktemp "$DIR/authorized_keys.XXXXXX") || fail "No temporary file could be created in $DIR."
        trap 'rm -f "$TMP"' EXIT
        chmod 600 "$TMP"
        KEY_MATERIAL="$MATERIAL" awk "$AWK_MATERIAL"' material($0) != ENVIRON["KEY_MATERIAL"] { print }' "$FILE" > "$TMP" || fail "$FILE could not be read."
        [ "$(count_key "$TMP")" -eq 0 ] || fail "The key could not be taken out of $FILE. It was not changed."
        # Exactly the lines of this key may be missing. Anything else and the file stays as it is.
        BEFORE=$(awk 'END { print NR }' "$FILE")
        AFTER=$(awk 'END { print NR }' "$TMP")
        [ "$((BEFORE - AFTER))" -eq "$FOUND" ] || fail "Taking the key out would have changed other lines of $FILE. It was not changed."
        # In one step: a file that is half written would lock everybody out of the account.
        mv -f "$TMP" "$FILE" || fail "$FILE could not be replaced."
        trap - EXIT
        echo "$RESULT ok removed $FOUND"
        BASH;
    }

    /**
     * Print the account's authorized_keys between two marks. The marks carry a random word, so nothing in the
     * file can pass for one of them.
     */
    public static function read(string $user, string $mark): string
    {
        if (preg_match('/^[a-f0-9]{16,64}$/D', $mark) !== 1) {
            throw new InvalidArgumentException('Not a mark.');
        }

        return self::head($user, null).<<<BASH

        if [ ! -e "\$FILE" ]; then
            echo "\$RESULT ok missing"
        elif [ ! -r "\$FILE" ]; then
            fail "\$FILE cannot be read."
        else
            echo "BEGIN-{$mark}"
            # More than this is no list of keys.
            head -c 524288 "\$FILE"
            echo
            echo "END-{$mark}"
            echo "\$RESULT ok read"
        fi
        BASH;
    }

    /**
     * Whether an account exists on the server at all. Runs as the SSH user: nobody can be asked as themselves
     * whether they exist.
     */
    public static function exists(string $user): string
    {
        $who = escapeshellarg(self::user($user));
        $result = self::RESULT;

        return <<<BASH
        if id -u {$who} > /dev/null 2>&1; then echo "{$result} ok exists"; else echo "{$result} ok gone"; fi
        BASH;
    }

    /**
     * What every script starts with: who it runs as, where that account's files are, and how it reports.
     */
    private static function head(string $user, ?string $material): string
    {
        $who = escapeshellarg(self::user($user));
        $material = escapeshellarg((string) $material);
        $result = self::RESULT;
        $awk = self::AWK_MATERIAL;

        // The awk program is plain text without a single quote, so it can stand in single quotes.
        return <<<BASH
        set -u
        RESULT={$result}
        fail() { echo "\$RESULT failed \$*"; exit 0; }
        WHO={$who}
        MATERIAL={$material}
        AWK_MATERIAL='{$awk}'
        [ "\$(id -un)" = "\$WHO" ] || fail "This runs as \$(id -un) and not as \$WHO."
        # Asked from the system, not taken from the environment the script was started in.
        HOME_DIR=\$(getent passwd "\$WHO" | cut -d: -f6)
        [ -n "\$HOME_DIR" ] && [ -d "\$HOME_DIR" ] || fail "\$WHO has no home directory on this server."
        DIR="\$HOME_DIR/.ssh"
        FILE="\$DIR/authorized_keys"
        count_key() { KEY_MATERIAL="\$MATERIAL" awk "\$AWK_MATERIAL"' material(\$0) == ENVIRON["KEY_MATERIAL"] { n++ } END { print n + 0 }' "\$1"; }
        # The lock Vito's own scripts for keys take, so the two never write the file at the same time.
        take_lock() {
            exec 9> "\$DIR/.vito-authorized-keys.lock" || fail "The lock in \$DIR could not be opened."
            flock -w 60 9 || fail "Something else is changing the keys of \$WHO. Try again."
        }
        BASH;
    }

    private static function user(string $user): string
    {
        if (preg_match(self::USER_PATTERN, $user) !== 1) {
            throw new InvalidArgumentException('Not the name of a Linux user.');
        }

        return $user;
    }
}
