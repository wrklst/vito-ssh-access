@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    $anyManageable = in_array(true, $manageable, true);
    // Servers that were not read, or whose last reading failed, waits or found keys nobody has a name for.
    $attention = $servers->filter(fn ($server) => $states[$server->id]['state'] !== Overview::INSPECTED || ($unknown[$server->id] ?? 0) > 0)->count();
    $lastInspection = collect($states)->pluck('inspected_at')->filter()->max();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>SSH Access</h1>
            <p class="muted" style="margin-top:4px">
                Which key may log in as which Linux user on which server. One block per key, with the servers it has
                anything on; every grant is its own entry and is taken away on its own.
            </p>
        </div>
        <div class="actions">
            @unless ($embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endunless
            @if ($adoptable > 0)
                <form method="POST" action="{{ Urls::to('adopt-all', $keep) }}"
                      data-confirm="{{ "Take all {$adoptable} ".Str::plural('key', $adoptable)." that ".($adoptable === 1 ? 'is' : 'are')." in an account without a grant over as ".Str::plural('grant', $adoptable)."?\n\nNothing changes on the servers: the keys stay where they are and are listed here from then on, where each can be revoked." }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Adopt all found ({{ $adoptable }})</button>
                </form>
            @endif
        </div>
    </div>

    {!! $notices !!}

    <nav class="tabs" aria-label="Views">
        <a href="{{ Urls::index(array_diff_key($keep, ['q' => 1])) }}" aria-current="page">Keys and servers</a>
        <a href="{{ Urls::index(['view' => 'audit'] + array_diff_key($keep, ['q' => 1])) }}">Audit trail</a>
    </nav>

    @if ($servers->isEmpty())
        <div class="card empty muted">
            There is no server whose access you may see. That takes being owner or admin of the server's project.
        </div>
    @else
        <p class="server-line" data-server-summary>
            <a href="#servers">{{ $servers->count() }} {{ Str::plural('server', $servers->count()) }}</a>{{ $attention > 0 ? ", {$attention} to look at" : '' }}
            <span class="muted">· {{ $lastInspection ? 'last inspection '.$lastInspection->diffForHumans() : 'none inspected yet' }}</span>
        </p>

        <section aria-labelledby="keys-title">
            <div class="section-head">
                <h2 id="keys-title">Keys</h2>
                {{-- Sent to the server it narrows the blocks there; the page's script narrows them while typing. --}}
                <form class="filter" method="GET" action="{{ Urls::index() }}" role="search" data-filter-form>
                    @if ($embed)
                        <input type="hidden" name="embed" value="1">
                    @endif
                    <label class="sr-only" for="filter">Filter keys by name, owner, fingerprint or server</label>
                    <input type="search" id="filter" name="q" value="{{ $query }}" placeholder="Filter by key, owner, fingerprint or server" autocomplete="off" data-filter-input>
                    <button class="btn" type="submit" data-filter-submit>Filter</button>
                    @if ($query !== '')
                        <a class="btn" href="{{ Urls::index(array_diff_key($keep, ['q' => 1])) }}">Show all</a>
                    @endif
                </form>
            </div>
            <p class="muted small" style="margin-top:6px" role="status" data-filter-count>
                @if ($query !== '')
                    {{ count($blocks) }} of {{ $keyCount }} {{ Str::plural('key', $keyCount) }} match "{{ $query }}".
                @else
                    {{ $keyCount }} {{ Str::plural('key', $keyCount) }}.
                @endif
            </p>

            @if ($keyCount === 0)
                <div class="card empty muted">
                    No keys yet. The keys of Vito's own SSH Keys page appear here by themselves; there are none. Add the public key of a
                    person or of a purpose, such as a deployment, below; then give it access here.
                </div>
            @endif

            @foreach ($blocks as $block)
                @php $key = $block['key']; @endphp
                <article class="card key" data-key-block data-search="{{ $block['search'] }}" aria-labelledby="key-{{ $key->id }}">
                    <header class="key-head">
                        <div class="key-about">
                            <h3 id="key-{{ $key->id }}">{{ $key->name }}</h3>
                            <div class="muted small">{{ $key->origin() ?? 'Added here' }}@if ($key->comment !== '') · {{ $key->comment }}@endif</div>
                            <div class="muted small mono">{{ $key->type }} {{ $key->fingerprint }}</div>
                            <p class="summary" data-key-summary>{{ $block['summary'] }}</p>
                        </div>
                        <div class="actions">
                            @if ($block['adoptable'] > 0)
                                <form method="POST" action="{{ Urls::to("keys/{$key->id}/adopt-all", $keep) }}"
                                      data-confirm="{{ "Take \"{$key->name}\" over as a grant in the {$block['adoptable']} ".Str::plural('account', $block['adoptable'])." it was found in? Nothing changes on the servers." }}">
                                    @csrf
                                    <button class="btn btn-small" type="submit">Adopt all found ({{ $block['adoptable'] }})</button>
                                </form>
                            @endif
                            @if ($block['grants'] > 0)
                                <form method="POST" action="{{ Urls::to("keys/{$key->id}/revoke-all", $keep) }}"
                                      data-confirm="{{ "Take every access of \"{$key->name}\" away, on all servers you may manage?" }}">
                                    @csrf
                                    <button class="btn btn-small btn-danger" type="submit">Revoke everywhere</button>
                                </form>
                            @elseif ($key->isInVito())
                                <span class="muted small" title="It is on Vito's own SSH Keys page and would come back from there. Delete it there.">In Vito</span>
                            @elseif ($canAddKeys && $block['elsewhere'] === 0)
                                <form method="POST" action="{{ Urls::to("keys/{$key->id}/delete", $keep) }}" data-confirm="{{ "Delete the key \"{$key->name}\"? It has no access anywhere." }}">
                                    @csrf
                                    <button class="btn btn-small" type="submit">Delete key</button>
                                </form>
                            @endif
                        </div>
                    </header>

                    @if ($block['rows'] !== [])
                        <table class="list" data-key-servers>
                            <thead>
                            <tr>
                                <th scope="col" style="width:28%">Server</th>
                                <th scope="col">Linux users of "{{ $key->name }}" there</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($block['rows'] as $row)
                                @php $server = $row['server']; @endphp
                                <tr data-key-server="{{ $server->id }}">
                                    <th scope="row">
                                        <a href="{{ Urls::index(['server' => $server->id] + array_diff_key($keep, ['q' => 1])) }}" title="The accounts of this server and what is in them">{{ $server->name }}</a>
                                        <div class="muted small">{{ $server->project?->name }}@unless ($row['manageable']) · not ready @endunless</div>
                                    </th>
                                    <td data-label="Linux users">
                                        @foreach ($row['grants'] as $grant)
                                            @php $status = Overview::status($grant); @endphp
                                            <div class="grant">
                                                <code>{{ $grant->linux_user }}</code>
                                                @if (isset($missing[$grant->id]))
                                                    <span class="badge bad" title="The grant is active, but the last inspection did not find its key in the account.">Missing</span>
                                                @else
                                                    <span class="badge {{ $status['tone'] }}" title="{{ $status['hint'] }}">{{ $status['label'] }}</span>
                                                @endif
                                                @if ($row['manageable'] && ! isset($busy[$grant->id]))
                                                    @if (isset($missing[$grant->id]))
                                                        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/retry", $keep) }}">
                                                            @csrf
                                                            <button class="btn btn-small" type="submit">Put the key back</button>
                                                        </form>
                                                    @endif
                                                    @if ($grant->status !== Grant::REMOVING || $grant->last_error !== null)
                                                        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/revoke", $keep) }}"
                                                              data-confirm="{{ "Take the access of \"{$key->name}\" as {$grant->linux_user} on {$server->name} away?\n\nThe key is taken out of the authorized_keys of that account. Sessions that are open stay open." }}">
                                                            @csrf
                                                            <button class="btn btn-small btn-danger" type="submit" aria-label="{{ $grant->status === Grant::REMOVING ? 'Try again to revoke' : 'Revoke' }} {{ $grant->linux_user }} on {{ $server->name }}">{{ $grant->status === Grant::REMOVING ? 'Try again' : 'Revoke' }}</button>
                                                        </form>
                                                    @endif
                                                    @if (in_array($grant->status, [Grant::FAILED, Grant::PENDING], true))
                                                        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/retry", $keep) }}">
                                                            @csrf
                                                            <button class="btn btn-small" type="submit">Try again</button>
                                                        </form>
                                                    @endif
                                                @endif
                                                @if ($grant->last_error !== null)
                                                    <span class="error-text">{{ $grant->last_error }}</span>
                                                @endif
                                            </div>
                                        @endforeach
                                        @foreach ($row['found'] as $user)
                                            <div class="grant found" title="The last inspection found this key in the account. There is no grant for it here.">
                                                <code>{{ $user }}</code>
                                                <span class="badge warn">There, not granted here</span>
                                                @if ($row['manageable'])
                                                    <form method="POST" action="{{ Urls::to("servers/{$server->id}/adopt", $keep) }}">
                                                        @csrf
                                                        <input type="hidden" name="key_id" value="{{ $key->id }}">
                                                        <input type="hidden" name="user" value="{{ $user }}">
                                                        <button class="btn btn-small" type="submit" title="Keep the key in the account and list it as a grant. Nothing changes on the server." aria-label="Adopt {{ $user }} on {{ $server->name }}">Adopt</button>
                                                    </form>
                                                @endif
                                            </div>
                                        @endforeach
                                        @if ($row['hint'])
                                            <div class="muted small">
                                                Vito's SSH Keys page lists it on this server.
                                                {{ $states[$server->id]['inspected_at'] ? 'The last inspection did not find it in any account.' : 'Whether it is there shows once the server is inspected.' }}
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif

                    @if ($block['own'] !== [])
                        <p class="muted small key-note">
                            Not offered on {{ implode(', ', $block['own']) }}: there it is the key Vito itself logs in with, which is not managed here.
                        </p>
                    @endif

                    @if ($block['targets'] !== [])
                        {{-- One list of "server: user" that only holds the users of each server, so it is right without
                             a script. The page's script turns it into two lists: the server, then its users. --}}
                        <form class="grant-form" method="POST" action="{{ Urls::to("keys/{$key->id}/grants", $keep) }}" data-grant-form>
                            @csrf
                            <label for="target-{{ $key->id }}">Grant access</label>
                            <select id="target-{{ $key->id }}" name="target" required data-grant-target>
                                <option value="">Server and Linux user…</option>
                                {{-- Written without line breaks and indentation: with many keys and servers these lines are most of the page. --}}
                                @foreach ($block['targets'] as $target)<optgroup label="{{ $target['server']->name }}" data-server="{{ $target['server']->id }}">@foreach ($target['users'] as $user)<option value="{{ $target['server']->id }}:{{ $user }}">{{ $target['server']->name }}: {{ $user }}</option>@endforeach</optgroup>@endforeach

                            </select>
                            <button class="btn btn-small" type="submit">Grant</button>
                        </form>
                    @endif
                </article>
            @endforeach

            @if ($keyCount > 0)
                <div class="card empty muted" data-filter-empty @if ($blocks !== []) hidden @endif>
                    No key matches. The filter looks at the names of keys, their owners in Vito, fingerprints, and the names of the servers a key has something on.
                </div>
                <p class="muted small" style="margin-top:8px">
                    Only "Active" was confirmed by the server. A grant that is being removed counts as access until the server confirmed that the key is gone.
                    "There, not granted here" is a key the last inspection found in an account that has no grant for it: "Adopt" lists it as a grant
                    and changes nothing on the server. Keys nobody has a name for, and removing a key, are on the page of the server: its name leads there.
                </p>
            @endif
        </section>

        {{-- The servers come after the keys: with many servers their list is long, and who has access is what the page
             is opened for. The line above the keys tells in short how the servers stand and leads here. --}}
        <section aria-labelledby="servers-title" data-server-list>
            <div class="section-head" id="servers">
                <h2 id="servers-title">Servers</h2>
                @if ($anyManageable)
                    <form method="POST" action="{{ Urls::to('inspect', $keep) }}">
                        @csrf
                        <button class="btn" type="submit" title="Read the authorized_keys of every account of every server. Nothing is changed by that.">Inspect all servers</button>
                    </form>
                @endif
            </div>
                <div class="card">
                    <table class="list">
                        <thead>
                        <tr>
                            <th scope="col" style="width:26%">Server</th>
                            <th scope="col" style="width:34%">Inspection</th>
                            <th scope="col" style="width:14%">Unknown keys</th>
                            <th scope="col" style="width:10%">Grants</th>
                            <th scope="col" style="width:16%"><span class="sr-only">Inspect</span></th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach ($servers as $server)
                            @php $state = $states[$server->id]; @endphp
                            <tr data-server-row="{{ $server->id }}">
                                <th scope="row">
                                    <a href="{{ Urls::index(['server' => $server->id] + array_diff_key($keep, ['q' => 1])) }}" title="The accounts of this server and what is in them">{{ $server->name }}</a>
                                    <div class="muted small">{{ $server->project?->name }}@unless ($manageable[$server->id]) · not ready @endunless</div>
                                </th>
                                <td data-label="Inspection">
                                    @switch($state['state'])
                                        @case(Overview::WAITING) <span class="badge info">Inspection waits for its turn</span> @break
                                        @case(Overview::INSPECTING) <span class="badge info">Inspecting…</span> @break
                                        @case(Overview::INSPECTION_FAILED) <span class="badge bad">Inspection failed</span> @break
                                    @endswitch
                                    @if ($state['inspected_at'])
                                        <span title="{{ $state['inspected_at']->toDateTimeString() }}">Inspected {{ $state['inspected_at']->diffForHumans() }}</span>
                                    @else
                                        Not inspected yet
                                    @endif
                                    @if ($state['state'] === Overview::INSPECTION_FAILED)
                                        <div class="error-text">{{ $state['error'] }}</div>
                                    @endif
                                </td>
                                <td data-label="Unknown keys">
                                    @if (($unknown[$server->id] ?? 0) > 0)
                                        <a href="{{ Urls::index(['server' => $server->id] + array_diff_key($keep, ['q' => 1])) }}">{{ $unknown[$server->id] }} unknown {{ Str::plural('key', $unknown[$server->id]) }}</a>
                                    @elseif (isset($unknown[$server->id]))
                                        <span class="muted">None</span>
                                    @else
                                        <span class="muted">–</span>
                                    @endif
                                </td>
                                <td data-label="Grants" class="num">{{ $grantCounts[$server->id] ?? 0 }}</td>
                                <td>
                                    @if ($manageable[$server->id])
                                        <form method="POST" action="{{ Urls::to("servers/{$server->id}/inspect", $keep) }}">
                                            @csrf
                                            <button class="btn btn-small" type="submit" @disabled(isset($inspecting[$server->id])) aria-label="Inspect {{ $server->name }} now">Inspect now</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
        </section>
    @endif

    @if ($unusable !== [])
        <h2>Known to Vito, cannot be used here</h2>
        <div class="card">
            <table class="list">
                <thead><tr><th scope="col" style="width:26%">Name in Vito</th><th scope="col" style="width:22%">Owner</th><th scope="col">Why not</th></tr></thead>
                <tbody>
                @foreach ($unusable as $theirs)
                    <tr><th scope="row">{{ $theirs['name'] }}</th><td data-label="Owner">{{ $theirs['owner'] ?? '–' }}</td><td data-label="Why not">{{ $theirs['reason'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted small" style="margin-top:8px">
            These are on Vito's own SSH Keys page. They are not changed there and not offered here; where such a key is in an account, the page of the server shows it.
        </p>
    @endif

    @if ($canAddKeys)
        <h2>Add a key</h2>
        <form class="card pad" method="POST" action="{{ Urls::to('keys', $keep) }}">
            @csrf
            <div class="fields">
                <div>
                    <label for="name">Whose it is, or what it is for</label>
                    <input type="text" id="name" name="name" maxlength="100" required placeholder="alice" style="width:100%" value="{{ old('name') }}">
                </div>
                <div>
                    <label for="public_key">Public key</label>
                    <textarea id="public_key" name="public_key" required spellcheck="false" placeholder="ssh-ed25519 AAAA… alice@laptop"></textarea>
                </div>
                <button class="btn btn-primary" type="submit">Add key</button>
            </div>
            <p class="muted small" style="margin-top:8px">
                The single line of a <code>.pub</code> file. Keys are the same for all projects of this Vito; adding one gives it no access anywhere.
                A key that is added on Vito's own SSH Keys page appears here by itself.
            </p>
        </form>
    @endif
</main>
{!! $scripts !!}
<script>
    // Narrow the blocks of the keys while typing. Without this script the form sends what was typed to the
    // server, which narrows them the same way.
    (() => {
        const input = document.querySelector('[data-filter-input]');
        const blocks = Array.from(document.querySelectorAll('[data-key-block]'));
        // With a filter that the server applied already, the blocks that are left out are not in the page.
        if (!input || input.value.trim() !== '') return;

        const count = document.querySelector('[data-filter-count]');
        const empty = document.querySelector('[data-filter-empty]');
        const total = blocks.length;

        const apply = () => {
            const words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
            let shown = 0;
            for (const block of blocks) {
                const text = block.dataset.search || '';
                const match = words.every((word) => text.includes(word));
                block.hidden = !match;
                if (match) shown++;
            }
            if (empty) empty.hidden = shown > 0;
            if (count) count.textContent = words.length ? `${shown} of ${total} ${total === 1 ? 'key' : 'keys'} match.` : `${total} ${total === 1 ? 'key' : 'keys'}.`;
        };

        input.addEventListener('input', apply);
        // Enter narrows what is there; nothing has to be loaded for it.
        input.form.addEventListener('submit', (event) => { event.preventDefault(); apply(); });
        const submit = document.querySelector('[data-filter-submit]');
        if (submit) submit.hidden = true;
    })();

    // "Grant access": choose the server first, then one of its Linux users. Built from the one list the page
    // came with, which stays as it is where this does not run.
    (() => {
        for (const form of document.querySelectorAll('[data-grant-form]')) {
            const target = form.querySelector('[data-grant-target]');
            const groups = target ? Array.from(target.querySelectorAll('optgroup')) : [];
            if (!target || groups.length === 0) continue;

            const server = document.createElement('select');
            server.name = 'server_id';
            server.required = true;
            server.setAttribute('aria-label', 'Server');
            server.add(new Option('Server…', ''));
            for (const group of groups) server.add(new Option(group.label, group.dataset.server));

            const user = document.createElement('select');
            user.name = 'user';
            user.required = true;
            user.disabled = true;
            user.setAttribute('aria-label', 'Linux user on the chosen server');
            user.add(new Option('Linux user…', ''));

            server.addEventListener('change', () => {
                const group = groups.find((candidate) => candidate.dataset.server === server.value);
                user.length = 1;
                for (const option of group ? group.querySelectorAll('option') : []) {
                    // The value is "server:user".
                    const name = option.value.slice(option.value.indexOf(':') + 1);
                    user.add(new Option(name, name));
                }
                user.disabled = !group;
                // A server with one account left needs no second choice.
                if (user.length === 2) user.selectedIndex = 1;
            });

            const label = form.querySelector('label');
            if (label) label.removeAttribute('for');
            target.disabled = true;
            target.hidden = true;
            target.after(server, user);
        }
    })();
</script>
</body>
</html>
