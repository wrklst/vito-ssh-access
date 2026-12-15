# SSH Access for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin with one place for who may log in where: the public keys of people
are kept centrally, and each key is given access to a Linux user of a server, and has it taken away again, on its
own.

It is made for the case where different people need different access: one may log in as the user of one site,
another as root on two servers, a deployment as the SSH user of a third.

## Why

Vito's own page "SSH Keys" of a server keeps one Linux user per key and server. When a key is deployed to a second
account of the same server, the list shows the user picked last on every row, and deleting the key takes it out of
that one account only while the others keep it, unseen. This plugin keeps its own books, one row per key, server
and Linux user, and does not use Vito's table for them.

## What it does

- **Keys.** A key has a name (whose it is, or what it is for), the public key and its fingerprint. Keys are the same
  for all projects of the Vito instance. Adding a key gives it no access anywhere.
- **Grants.** A grant lets one key log in as one Linux user of one server: root, the SSH user of the server, or the
  user of a site. Only accounts Vito knows for that server can be chosen. A grant is *pending* until the server
  confirmed the key, then *active*; *failed* with the reason when the key could not be put into the account;
  *removing* from the moment it is revoked until the server confirmed that the key is gone. Only "active" was
  confirmed by the server, and a grant that is being removed counts as access until it is gone from the list.
- **Granting** adds the key to `~/.ssh/authorized_keys` of exactly that account, unless it is there already, and
  creates `.ssh` (700) and the file (600) where they are missing. **Revoking** takes every line with exactly that
  key out of exactly that account and leaves all other lines as they are, byte for byte. A key is recognised by its
  key material, never by its comment.
- **One after the other.** What is asked for on a server runs strictly in the order it was asked for, one operation
  at a time, whatever the number of queue workers. Servers do not wait for each other.
- **Inspect.** Reads the `authorized_keys` of root, the SSH user and every site user of a server and tells, per
  account, what each key is:
  - *Granted*: the books have a grant for it.
  - *No grant*: the key is known here by name but has no grant for this account, for example what Vito's own page
    left behind. It can be taken over as a grant, which changes nothing on the server, or removed from the account.
  - *Unknown*: nobody gave the key a name here. It is shown by fingerprint, comment and options only. It can be
    given a name, which makes it a key without a grant; nothing unknown is ever removed directly. Where Vito's own
    SSH Keys page has a name for the key, that name is shown as a hint.
  - *Vito's own key*: the key Vito itself logs in to the server with. It is shown, and never granted, revoked,
    removed or offered for any of it: without it Vito and this plugin would be locked out.
  - *Missing*: a grant that was active whose key is no longer in the account. It can be put back.
- **Audit trail.** Who asked for what, when, and how the server answered. Entries keep the names as they were, so
  the trail stays readable after a key, a user or a server is gone.

Nothing is removed that nobody asked to remove, and reading the accounts changes nothing.

## Where it is

- **SSH Access** in Vito's main navigation (a key icon) opens the page for all servers: a table with one row per key
  and one column per server. Each cell lists the Linux users the key may log in as on that server, each with its
  status and "Revoke", and a small form to grant another one. Below the table keys are added.
- **SSH Access** in the menu of a server, next to Vito's "SSH Keys", and the name of a server in the table open the
  page of that server: its grants, "Inspect now" with what is in the accounts, and its last operations.
- **Audit trail** is a tab of the page.
- The same page is at `/ssh-access` on its own, and behind "SSH Access" on the Features page of every server.

Vito has no hook for plugins to add navigation. The entries are put in place by a small script that the plugin adds
to Vito's pages; the page then opens in a frame inside Vito's layout. Set `ssh-access.vito_navigation` to `false`
to keep Vito's pages untouched.

## Who can do what

Who can log in to a server as whom is for the people who run it.

- The page and the API show the servers of the projects one is **owner or admin** of. Members who may only look at a
  project see no server here.
- Granting, revoking, inspecting and removing take what Vito asks for managing the server: owner or admin of its
  project, and the server ready.
- Keys can be added by anyone who is owner or admin of at least one project. A key can only be deleted when it has no
  grant left anywhere, also on servers the person cannot see; the page says how many those are.
- Over the API, changes additionally take a token with the ability `write`, and a token that is limited to projects
  only reaches those.

## API

With an API key of Vito. Changes answer at once with `202` and the operation that was queued; the operation and the
grant tell how it went.

Keys and the audit trail, below `/api/projects/{project}/ssh-access`:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/keys` | The keys, each with its grants on the servers of this project and the number of grants elsewhere |
| `POST` | `/keys` | Add a key. `name`, `public_key` (the line of a `.pub` file) |
| `DELETE` | `/keys/{key}` | Delete a key. `409` while it has a grant anywhere |
| `GET` | `/events` | The audit trail of the project's servers and of the keys, newest first |

One server, below `/api/projects/{project}/servers/{server}/ssh-access`:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/` | The Linux users Vito knows on the server, and the grants |
| `POST` | `/grants` | Grant. `key_id`, `user` (a Linux user from the list above) |
| `DELETE` | `/grants/{grant}` | Revoke |
| `GET` | `/operations/{operation}` | How an operation is doing: `queued`, `running`, `done` or `failed`, with its result |
| `POST` | `/inspect` | Have the accounts read |
| `GET` | `/inspection` | What the last inspection found, per account; `stale` when keys were granted or revoked since |
| `POST` | `/inspection/adopt` | Take a key without a grant over as a grant. `key_id`, `user` |
| `POST` | `/inspection/remove` | Take a key without a grant out of the account. `key_id`, `user` |
| `POST` | `/inspection/name` | Give an unknown key a name. `user`, `fingerprint`, `name` |

`GET` needs the ability `read`, everything else `write`. An inspection lists keys by fingerprint; key material of
keys that are not known here is not part of any answer.

```sh
# Add alice's key, let her log in as the user of a site, and see how it went.
curl -X POST https://vito.example.com/api/projects/1/ssh-access/keys \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json" \
  --data-urlencode "name=alice" --data-urlencode "public_key=$(cat alice.pub)"

curl -X POST https://vito.example.com/api/projects/1/servers/2/ssh-access/grants \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json" \
  -d key_id=1 -d user=shop

curl https://vito.example.com/api/projects/1/servers/2/ssh-access \
  -H "Authorization: Bearer $VITO_TOKEN" -H "Accept: application/json"
```

## Installation

In Vito: **Admin → Plugins**, install the plugin from this repository's URL, then enable it.

The plugin creates five tables of its own (`ssh_access_keys`, `ssh_access_grants`, `ssh_access_operations`,
`ssh_access_inspections`, `ssh_access_events`) and changes none of Vito's. Uninstalling keeps them, and with them
the record of which keys the plugin put where; set `ssh-access.drop_tables_on_uninstall` to `true` to have them
dropped. The keys on the servers stay where they are either way.

The work on the servers runs in Vito's `ssh` queue, like Vito's own.

## Security

- **What runs as whom.** Every script runs as the account it is about, the way Vito itself deploys keys: Vito logs
  in as the SSH user of the server and hands the script to `sudo -u <user> bash -s`. So a script runs **as root only
  when the account is root**, and the files it creates belong to the account without a `chown`. Whatever the owner
  of an account does to their own `.ssh`, a link in the place of the file for example, can therefore not make the
  plugin write anywhere that account could not write itself. A script refuses to run when it finds itself in
  another account than the one it was made for, asks the system for the home directory instead of trusting the
  environment, and takes the same lock as Vito's own scripts, so the two never write a file at the same time.
- **What goes into a script.** Two kinds of values: the name of a Linux user, and a public key. The name has to be
  one of the accounts Vito knows for that server *and* look like the name of a Linux user, whatever Vito's tables
  say. The key is checked when it is added and again, from what is stored, right before a script is built. Both are
  quoted for the shell. Names of keys, comments from servers and everything else is only ever stored and shown.
- **What a key may be.** One line of plain ASCII: a type OpenSSH accepts today (ed25519, RSA, ECDSA, and the two
  security key types), key material that decodes to a key of that type, and a comment of letters, digits and
  ``@ . _ + : = , / ( ) [ ] -``. Options in front of a key (`from=`, `command=`) are refused: the plugin grants
  plain access and does not take restrictions over from pasted text. Private keys are refused by name.
- **What is trusted.** Vito's list of the accounts of a server, Vito's rules for who may manage a server, and the
  server itself: whoever is root on a server can put keys into any account, and the plugin only sees them at the
  next inspection.
- **What is not trusted.** The content of `authorized_keys`. A line only counts as a key when its material is a key
  of the type it names; comments and options are cut and cleaned before they are stored and are escaped where they
  are shown. What a script reports is read from a marked line, and the file an inspection prints stands between
  marks with a random word, so no line of the file can pass for a result.
- **Vito's own key** for a server (the key pair Vito made for it, the key the server was created with, and the
  key of the instance for custom servers) is recognised by its material. It is refused where a grant, a revoke or
  a removal is asked for, and again right before a script would be built.
- **Removing** takes out only lines whose key is exactly the one asked for. The new file is written beside the old
  one and put in place in one step, and only when exactly the lines of that key are missing from it. Lines that are
  comments are never touched, and a link in the place of the file is left alone and reported.
- **Keys are instance-wide.** Everyone who is owner or admin of some project can add keys and sees the names and
  fingerprints of all keys. A name is what somebody typed; the fingerprint is what identifies a key. Check it
  before giving a key access. Who added a key and who granted what is in the audit trail.
- **Logs.** Granting and revoking appear in the logs of the server in Vito, with what the script printed.
  Inspections do not: they list who can log in, and every member of the project can read those logs.
- **Revoking is not logging out.** Taking a key out of `authorized_keys` stops new logins. Sessions that are open
  stay open, and so does everything the person set up while they had access.

## Limitations

- Only `~/.ssh/authorized_keys` of the accounts Vito knows is read and written. A server whose sshd looks elsewhere
  (`AuthorizedKeysFile`, `AuthorizedKeysCommand`, `authorized_keys2`), keys in other accounts, passwords and
  certificates are not seen.
- Whether a key *can* log in also depends on sshd: with root login switched off, a key in root's file is shown as
  active and still cannot log in.
- A grant is plain access. Restrictions (`from=`, `command=`) cannot be set here; where a key stands in a file with
  options, the inspection shows them and a grant that takes the key over leaves the line as it is.
- A person is one key. Somebody with two keys is two entries, "alice laptop" and "alice desktop". A key cannot be
  renamed; delete it and add it again while it has no grants.
- Nothing expires by itself, and nothing is inspected on a schedule: what somebody changes on a server by hand is
  seen when "Inspect now" is pressed.
- Vito's own "SSH Keys" page keeps working beside the plugin and knows nothing of it. Keys deployed there show up
  in an inspection as unknown, with Vito's name for them, or as keys without a grant.
- The grants of a server that is deleted in Vito are dropped with a note in the audit trail.
- The audit trail has no export and is never shortened.
- Tested against Vito 4.3.0 and the 4.x branch. The plugin uses Vito's SSH connection and its list of accounts,
  which are not a public interface.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.3.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

The tests talk to no server. The scripts the plugin would send over SSH are run with bash against a directory per
account, with `id`, `getent` and `flock` replaced by stand-ins, so the tests see what the scripts really do to an
`authorized_keys` file. That is not the same as a server: this version has **not been run against a real server**,
through Vito's SSH connection and `sudo`, or in a browser inside Vito.

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
