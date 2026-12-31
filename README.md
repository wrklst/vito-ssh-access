# SSH Access for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin with one place for who may log in where: the public keys of people
are kept centrally, and each key is given access to a Linux user of a server, and has it taken away again, on its
own.

![SSH Access inside Vito: one card per key with the servers and Linux users it may log in as](docs/screenshot.png)

It is made for the case where different people need different access: one may log in as the user of one site,
another as root on two servers, a deployment as the SSH user of a third.

## Why

Vito's own page "SSH Keys" of a server keeps one Linux user per key and server. When a key is deployed to a second
account of the same server, the list shows the user picked last on every row, and deleting the key takes it out of
that one account only while the others keep it, unseen. This plugin keeps its own books, one row per key, server
and Linux user, and does not use Vito's table for them.

## What it does

- **Keys.** A key has a name (whose it is, or what it is for), the public key and its fingerprint. Keys are the same
  for all projects of the Vito instance. Adding a key gives it no access anywhere, unless access to all
  servers and sites is chosen along with it.
- **The keys Vito already knows are there by themselves.** Every key of Vito's own SSH Keys page that can be used
  here is in the list, under Vito's name for it and with its owner, without anybody typing it again; a key added in
  Vito later follows the next time the list is shown. See [Vito's own keys](#vitos-own-keys).
- **Access everywhere, and default keys.** "All servers and sites" looks at every server and then gives a key access in one click: to the
  user Vito works with and to the users of all sites, never to root. "All servers and sites, also new ones" makes it a
  **default key** as well, for the machines one works from: within five minutes it is added to every server and site
  that is created later. An account somebody took it out of does not get it again. It is given on behalf of the person
  who made it a default key and only reaches servers that person may manage. Several keys can be default keys.
- **What is already on the servers shows by itself.** A server that was never inspected is inspected once when the
  page of all keys is opened, in the queue, and "Check servers" reads them all again. When Vito changes the key it logs
  in with (Vito 4.4 rotates them), the server is read again by itself within five minutes. A key with a name here that is
  found in an account is shown as the access it is, whoever put it there, and is taken away with the same click.
- **Grants.** A grant lets one key log in as one Linux user of one server: root, the SSH user of the server, or the
  user of a site or an application. Only accounts Vito knows for that server can be chosen. A grant is *pending* until
  the server confirmed the key, then *active*; *failed* with the reason when the key could not be put into the account;
  *removing* from the moment it is revoked until the server confirmed that the key is gone. Only "active" was
  confirmed by the server, and a grant that is being removed counts as access until it is gone from the list.
- **Granting** adds the key to `~/.ssh/authorized_keys` of exactly that account, unless it is there already, and
  creates `.ssh` and the file where they are missing; their modes are set to 700 and 600 each time. **Revoking** takes
  every line with exactly that key out of exactly that account and leaves all other lines as they are, byte for byte.
  A key is recognised by its key material, never by its comment.
- **One after the other.** What is asked for on a server runs strictly in the order it was asked for, one operation
  at a time, whatever the number of queue workers. Servers do not wait for each other.
- **Inspect.** Reads the `authorized_keys` of root, the SSH user and the users of the sites and applications of a
  server and tells, per account, what each key is:
  - *Granted*: the books have a grant for it.
  - *No grant*: the key is known here by name but has no grant for this account, for example what Vito's own page
    left behind. The page shows it like any other access. The API tells the two apart and can take it over as a grant,
    which leaves its line as it is, or adds the key again when it is gone by then; from then on it is noticed when the
    key disappears.
  - *Unknown*: nobody gave the key a name here. It is shown by fingerprint, comment and options only. It can be
    given a name, which makes it a key without a grant; nothing unknown is ever removed directly. Where Vito's own
    SSH Keys page has a name for the key, that name is shown as a hint.
  - *Vito's own key*: the key Vito itself logs in to the server with. It is shown, and never granted, revoked,
    removed or offered for any of it: without it Vito and this plugin would be locked out.
  - *Missing*: a grant that was active whose key is no longer in the account. It can be put back.
- **History.** Who asked for what, when, and how the server answered. Entries keep the names as they were, so
  the trail stays readable after a key, a user or a server is gone. Once a project has no server left, only the API
  still shows what happened on its servers.

Reading the accounts changes nothing, and nothing is removed that nobody asked to remove, with one exception: when no
site or application in Vito uses an account any more, the keys granted for it are taken out of it within five minutes,
also when the account itself stays on the server. Root and the SSH user of the server keep theirs.

## Vito's own keys

Each time the list of keys is shown, the plugin reads Vito's `ssh_keys` table and writes only what changed; doing
it again changes nothing, and Vito's table is never written to.

- A key is the same key by its **key material**. One that is in the plugin already is linked to Vito's entry and
  keeps its own name; it is not listed twice, and two entries in Vito with the same key are one key here.
- A key that came from Vito carries Vito's name and follows it when it is renamed there. While Vito has the key it
  cannot be deleted here, because it would come back; delete it in Vito.
- **Deleting a key in Vito ends no grant.** The entry stays here with all its grants, History notes the deletion,
  and it is from then on a key of the plugin alone: its access is taken away by revoking it, and it can be deleted
  here once it has no grant left. No key is taken off a server because its entry in Vito is gone.
- A key of Vito that does not pass the plugin's checks, because it has options in front, a type OpenSSH no longer
  accepts, or a comment with other characters, cannot be used here. The API lists it with the reason
  (`unusable_vito_keys`); the page leaves it out.
- A key Vito itself logs in to a server with stays out of everything on that server, also when somebody put it on
  Vito's SSH Keys page.
- **Vito's record of where a key was deployed is a hint, nothing more.** Vito adds a row with every deployment and
  writes the last Linux user into all its rows for that key and server, so the account is not read from it at all and
  the page does not show it. What is in the accounts, only an inspection tells.

## Where it is

- **SSH Access** in Vito's main navigation (a key icon) opens all keys.
- **SSH Access** in the menu of a server, next to Vito's "SSH Keys", and the name of a server on a card open that
  server.
- The same page is at `/ssh-access` on its own, and behind "SSH Access" on the Features page of every server.

**All keys.** One card per key, with one line per server it has access to and the Linux users there, each with a × that
takes that access away. "Give access" at the end of a card asks for a server and one of its Linux users. The menu (⋯)
has the fingerprint and "Take all access away", or "Delete key" for a key without access. "Add key" is at the top.

What works says nothing more. Only when something is going on or went wrong, it is said at the account: "adding…",
"could not be added" with the reason and "Try again", "gone from the server" with "Put back". A server is listed for
itself only when it could not be checked or when there are keys on it nobody has a name for. With more than eight keys
there is a search box for keys, owners, fingerprints and servers.

**One server.** One card per Linux user with the keys that may log in as that user. An unknown key can be given a name
there; after that it is a key like the others and can be taken away.

**History** lists what was done, by whom, and how the server answered.

Every action on the page is a plain form and works without the page's script.

From Vito 4.4 on, both entries are Vito's own: the plugin registers them, leading to `/ssh-access` and
`/ssh-access?server=<id>`. A small script that the plugin adds to Vito's pages gives them the key icon and the number,
and the page then opens in a frame inside Vito's layout. Up to Vito 4.3, which has no place for plugins in the
navigation, the script puts the entries in place itself. Set `ssh-access.vito_navigation` to `false` for neither.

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

With an API key of Vito. What is done on a server answers at once with `202` and the operation that was queued; the
operation and the grant tell how it went. `/everywhere`, `/adopt` and `/inspection/adopt-all` answer with the number
of servers or grants instead. Adding or naming a key answers with `201` and the key, deleting one with `204`.

Keys and the audit trail, below `/api/projects/{project}/ssh-access`:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/keys` | The keys, Vito's own included, each with its grants on the servers of this project, the accounts it was `found` in without a grant, the servers Vito's records list it on (`vito_lists_on_servers`, a hint) and the number of grants elsewhere. `unusable_vito_keys` lists what Vito has that cannot be used here, with the reason |
| `POST` | `/keys` | Add a key. `name`, `public_key` (the line of a `.pub` file) |
| `POST` | `/keys/{key}/everywhere` | Give the key access to all servers of the project: Vito's user and the users of all sites |
| `DELETE` | `/keys/{key}` | Delete a key. `409` while it has a grant anywhere, or while it is on Vito's SSH Keys page |
| `GET` | `/servers` | The servers of the project: `inspected_at`, `inspection` (`never`, `queued`, `running`, `inspected`, `failed`) with `inspection_error`, what was `found` without a grant, and the number of `unknown_keys`. Queues the first inspection of a server that never had one, once |
| `POST` | `/inspect` | Have all servers of the project inspected that the token may manage. `skipped_servers` are not ready |
| `POST` | `/adopt` | Take everything over as grants that the last inspections found without one on these servers |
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
| `POST` | `/inspection/adopt` | Take a key without a grant over as a grant; one that is not in the account is added. `key_id`, `user` |
| `POST` | `/inspection/adopt-all` | Take every key over that the last inspection found on this server without a grant |
| `POST` | `/inspection/remove` | Take a key without a grant out of the account. `key_id`, `user` |
| `POST` | `/inspection/name` | Give an unknown key a name. `user`, `fingerprint`, `name` |

`GET` needs the ability `read`, everything else `write`. An inspection lists keys by fingerprint; key material of
keys that are not known here is not part of any answer. `GET /servers` starts first inspections only for servers
the owner of the token may manage, also with a token that may only read.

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
`ssh_access_inspections`, `ssh_access_events`) and changes none of Vito's. After an update the plugin brings its
tables up to date by itself the first time it is used. Uninstalling keeps them, and with them
the record of which keys the plugin put where; set `ssh-access.drop_tables_on_uninstall` to `true` to have them
dropped. The keys on the servers stay where they are either way.

The work on the servers runs in Vito's `ssh` queue, like Vito's own.

## Security

- **What runs as whom.** Every script that touches keys runs as the account it is about, the way Vito itself deploys
  keys: Vito logs in as the SSH user of the server and hands the script to `sudo -u <user> bash -s`. So a script runs
  **as root only when the account is root**, and the files it creates belong to the account without a `chown`. Whatever
  the owner of an account does to their own `.ssh`, a link in the place of the file for example, can therefore not make
  the plugin write anywhere that account could not write itself. A script refuses to run when it finds itself in
  another account than the one it was made for, asks the system for the home directory instead of trusting the
  environment, and takes the same lock as Vito's own scripts, so the two never write a file at the same time.
- **What goes into a script.** Two kinds of values: the name of a Linux user, and a public key. The name has to look
  like the name of a Linux user, whatever Vito's tables say, and a key is only added to an account Vito knows for that
  server. The key is checked when it is added and again, from what is stored, right before a script is built. Both are
  quoted for the shell. Names of keys, comments from servers and everything else is only ever stored and shown.
- **What a key may be.** One line of plain ASCII: a type OpenSSH accepts today (ed25519, RSA, ECDSA, and the two
  security key types), key material in base64 that names the same type, and a comment of letters, digits and
  ``@ . _ + : = , / ( ) [ ] -``. Options in front of a key (`from=`, `command=`) are refused: the plugin grants
  plain access and does not take restrictions over from pasted text. Private keys are refused, too.
- **What is trusted.** Vito's list of the accounts of a server, Vito's rules for who may manage a server, and the
  server itself: whoever is root on a server can put keys into any account, and the plugin only sees them at the
  next inspection.
- **What is not trusted.** The content of `authorized_keys`. A line only counts as a key when its material names the
  same type; comments and options are cut and cleaned before they are stored and are escaped where they
  are shown. What a script reports is read from a marked line, and the file an inspection prints stands between
  marks with a random word, so no line of the file can pass for a result.
- **Vito's own key** for a server (the key pair Vito made for it, the key the server was created with, and the
  key of the instance for custom servers) is recognised by its material. It is refused where a grant, a revoke or
  a removal is asked for, and again right before a script would be built.
- **Removing** takes out only lines whose key is exactly the one asked for. The new file is written beside the old
  one and put in place in one step, and only when exactly the lines of that key are missing from it. Lines that are
  comments are never touched, and a link in the place of the file is left alone and reported.
- **Keys are instance-wide.** Everyone who is owner or admin of some project can add keys and sees the names and
  fingerprints of all keys. That includes the keys of Vito's own SSH Keys page, which in Vito each user only sees
  for themselves: their names, owners and fingerprints are shown here to everyone who may use this page, and in
  History also to members who may only look at a project.
- **Vito's tables are read, never written, and only half trusted.** A key from Vito's page passes the same checks
  as a pasted one before it can be used. Vito's record of where a key was deployed never creates a grant.
- **The first inspection is automatic.** Opening the page reads the `authorized_keys` of the accounts of every
  server that was never inspected and that the person may manage. Reading changes nothing on a server. A name is what somebody typed; the fingerprint is what identifies a key. Check it
  before giving a key access. Who added a key and who granted what is in the audit trail.
- **Logs.** Granting and revoking appear in the logs of the server in Vito, with what the script printed.
  Inspections do not: they list who can log in, and every member of the project can read those logs.
- **Revoking is not logging out.** Taking a key out of `authorized_keys` stops new logins. Sessions that are open
  stay open, and so does everything the person set up while they had access.

## Limitations

- Only `~/.ssh/authorized_keys` of the accounts Vito knows is read and written. A server whose sshd looks elsewhere
  (`AuthorizedKeysFile`, `AuthorizedKeysCommand`, `authorized_keys2`), keys in other accounts, such as one a
  deleted site left behind, passwords and certificates are not seen.
- Whether a key *can* log in also depends on sshd: with root login switched off, a key in root's file is shown as
  active and still cannot log in.
- A grant is plain access. Restrictions (`from=`, `command=`) cannot be set here; where a key stands in a file with
  options, the inspection shows them and a grant that takes the key over leaves the line as it is.
- A person is one key. Somebody with two keys is two entries, "alice laptop" and "alice desktop". A key cannot be
  renamed; delete it and add it again while it has no grants.
- Nothing expires by itself, and after the first inspection a server is only inspected again by itself when Vito
  changed its own key for it (at most every six hours): what somebody changes on a server by hand is seen at the next
  "Check servers" or "Check server".
- A first inspection that failed is not repeated by itself; the page says so with the reason, and "Check
  servers" tries again.
- Vito's own "SSH Keys" page keeps working beside the plugin and knows nothing of it. What is deployed there shows
  up here at the next inspection like any other key in the accounts that are read; what is granted here does not show
  up in Vito.
- With very many keys the page is long: there is a search box, but no paging. Each card carries the list of servers
  and users for "Give access", so the page grows with keys times servers.
- The grants of a server that is deleted in Vito are dropped; neither History nor the API says so.
- The audit trail has no export and is never shortened, but the page and the API only show its newest 300 entries
  (`ssh-access.audit_entries`).
- Tested against Vito 4.3.0, 4.4.0 and the 4.x branch. The plugin uses Vito's SSH connection and its list of accounts,
  which are not a public interface.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.4.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

The tests talk to no server. The scripts the plugin would send over SSH are run with bash against a directory per
account, with `id`, `getent` and `flock` replaced by stand-ins, so the tests see what the scripts really do to an
`authorized_keys` file.

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-ssh-access/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, new versions of Vito and its plugins; with the plugins below also sites and containers that are down, and failed backups. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly site backups: files and MySQL or MariaDB databases in one archive, kept as long as you set, with restore. |
| [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| [Docker Overview](https://github.com/wrklst/vito-docker-overview) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| **SSH Access** (this one) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving Hetzner Cloud servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
