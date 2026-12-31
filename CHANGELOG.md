# Changelog

## 0.5.3

- When Vito changes its own key for a server (Vito 4.4 rotates them), the server is looked at again by itself, within
  five minutes and at most every six hours. Until then the page counts the last look as out of date. Before, the last
  look showed Vito's former key as "1 key without a name" until somebody checked the server again.

## 0.5.2

- Vito 4.4: the entries "SSH Access" in the main navigation and in the menu of a server are Vito's own navigation
  entries; the plugin no longer builds them from Vito's markup. They keep the key icon and the number and still open
  the page inside Vito's layout. Up to Vito 4.3 nothing changes.
- Tested against Vito 4.3.0, 4.4.0 and the 4.x branch.

## 0.5.1

- Fixed: a user Vito only remembers, left over from a deleted site, was offered and was given default keys, which failed
  because it no longer exists on the server. Such users are left out everywhere now.
- An account that does not exist on the server is dropped from the list, whether the key was to be added, taken away or
  the server was checked. Before, all of that ended in an error that could not be got rid of.
- "All servers and sites" looks at every server first and then adds the key to the users that are there.
- Access to a user whose site was deleted in Vito ends by itself within five minutes; failed ones from 0.5.0 go the
  same way.
- More than three users of a server are one line on the card of a key ("12 users") that opens.

## 0.5.0

- **Access to all servers and sites in one click**, under "Give access" and when a key is added: the user Vito works with
  on every server and the users of all sites. Never root.
- **Default keys**: a key can also be added to every server and site that is created later, by itself, within five
  minutes. Where somebody takes it away it stays away. "Take all access away" ends it.
- API: `POST …/keys/{key}/everywhere`, and `default` with every key.

## 0.4.0

- **The pages were redone**, in the same look as Docker Overview 0.4: one card per key, one line per server with the
  Linux users there, and a × at each that takes the access away. The page of a server has one card per Linux user.
- Access is access: a key an inspection found in an account is shown and taken away like one that was given here. The
  distinction and "Adopt" are gone from the page; the API still has both.
- "Take all access away" also takes the key out of accounts it was only found in.
- Gone from the page, because it looked like work where there is none: the list of servers, counts, "Active" at every
  entry, hints from Vito's own records, keys of Vito that cannot be used here, the last operations of a server. A server
  is only listed when it could not be checked or has unknown keys.
- Fixed: after an access was taken away, an inspection from before still listed the key in that account as found.

## 0.3.0

The page of all servers is laid out by key. With many servers the table of keys against servers had to be scrolled
sideways and no longer told which server a key had access to.

- One block per key, below each other: the key with where it comes from, its fingerprint and one line on what it
  has, and below it one row per server on which it has anything, with the Linux users there, their states and
  "Revoke", and the accounts it was found in without a grant with "Adopt". Servers on which a key has nothing are
  not listed.
- "Grant access" at the end of each block: the server, then one of the Linux users Vito knows on it. Without the
  page's script it is one list of "server: user" entries.
- "Adopt all found" per key, beside the one for the whole page. The one per server is on the page of the server.
- The servers have their own list after the keys: last inspection, whether one waits, runs or failed, unknown
  keys, number of grants, "Inspect now" for each and "Inspect all servers" once.
- A filter narrows the keys by name, owner, fingerprint or server, while typing and, without the page's script, as
  a form.
- A grant whose key the last inspection did not find is shown as "Missing" on this page too, with "Put the key back".
- Nothing scrolls sideways at any width; on a narrow window the cells of a row stand below each other.
- The servers a person may see are no longer kept with the controller between requests, which would have mattered
  where Vito runs as a long-lived process.

The API, the page of a server, the scripts and the tables are unchanged.

## 0.2.0

What Vito already knows and what is already on the servers shows without anybody typing or clicking through.

- The keys of Vito's own SSH Keys page are in the list by themselves, under Vito's name and with their owner. A key
  that is in the plugin already is linked, not listed twice: the same key material is the same entry. Keys added
  or renamed in Vito later follow. Nothing is written to Vito's tables.
- A key of Vito that cannot be used here (options in front of it, a type OpenSSH no longer accepts, a comment with
  other characters, or one Vito cannot decrypt) is listed as "Known to Vito, cannot be used here" with the reason.
- Deleting a key in Vito ends no grant: the entry stays with its grants, marked as deleted in Vito, and can be
  deleted here once it has none. While Vito has a key it cannot be deleted here.
- A server that was never inspected is inspected once when the page or `GET …/ssh-access/servers` is opened, in the
  queue. "Inspect all servers" on the page and `POST …/ssh-access/inspect` read all servers the person may manage.
- The table shows per server when it was last inspected, whether an inspection waits, runs or failed, with the
  reason, and how many keys in its accounts nobody has a name for.
- A key the last inspection found in an account without a grant shows in the table as "There, not granted here",
  with "Adopt" for that one, "Adopt all found" per server and for the whole table, and the same in the API.
  Adopting changes nothing on a server; the server only confirms the key.
- Where Vito's own records list a key on a server, the table says so as a hint. No grant is made from it, and the
  Linux user Vito recorded is not read at all.
- An inspection in which no account could be read no longer replaces what an earlier one found, and counts as
  failed.
- The table of servers is shown also while there are no keys.

Updating from 0.1.0 needs nothing: the plugin adds three columns to its table of keys by itself.

## 0.1.0

The first version.

- Keys of people, or of purposes such as a deployment, are kept in one place for the whole Vito: a name, the public
  key and its fingerprint. A key is checked strictly before it is stored: one line, a known type, key material that
  really is a key of that type, a comment of harmless characters, no options.
- A key is given access to one Linux user of one server at a time: root, the SSH user of the server, or the user of
  a site. Every such grant is a row of its own, with its own status (pending, active, failed, removing) and its last
  error. One key in two accounts of one server is two grants, and revoking one leaves the other.
- Granting adds the key to `~/.ssh/authorized_keys` of exactly that account unless it is there already, and
  revoking takes exactly that key out of exactly that account. Both run as the account itself. Keys are recognised
  by their material, never by their comment.
- Operations on one server run strictly one after the other, in the order they were asked for.
- "Inspect" reads the `authorized_keys` of every account of a server that Vito knows and tells, per account, which
  keys have a grant, which are known here by name but have no grant there, and which are unknown. A key without a
  grant can be taken over as a grant or removed; an unknown key can be given a name first. A grant whose key is no
  longer in the account is shown as missing.
- The key Vito itself logs in to a server with is shown and never granted, revoked, removed or offered for any of it.
- A page for all servers, a page per server, and an audit trail of who asked for what and how it ended. Entries in
  Vito's main navigation and in the menu of every server.
- An API for everything the page does.
