# Changelog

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
