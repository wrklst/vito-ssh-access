@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    $plain = array_diff_key($keep, ['q' => 1]);
    $checked = collect($states)->pluck('inspected_at')->filter()->min();
    $failed = $servers->filter(fn ($server) => $states[$server->id]['state'] === Overview::INSPECTION_FAILED);
    $strangers = $servers->filter(fn ($server) => ($unknown[$server->id] ?? 0) > 0);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>SSH Access</h1>
            @if ($inspecting->isNotEmpty()) <p class="muted">Checking servers…</p>
            @elseif ($checked) <p class="muted">Checked {{ $checked->diffForHumans() }}</p>
            @endif
        </div>
        <div class="actions">
            @unless ($embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endunless
            <a class="btn" href="{{ Urls::index(['view' => 'audit'] + $plain) }}">History</a>
            @if (in_array(true, $manageable, true))
                <form method="POST" action="{{ Urls::to('inspect', $keep) }}">
                    @csrf
                    <button class="btn" type="submit" @disabled($inspecting->isNotEmpty())>Check servers</button>
                </form>
            @endif
            @if ($canAddKeys)
                <details class="menu panel">
                    <summary class="btn btn-primary">Add key</summary>
                    <div>
                        <form method="POST" action="{{ Urls::to('keys', $keep) }}">
                            @csrf
                            <div class="field">
                                <label for="name">Name</label>
                                <input type="text" id="name" name="name" maxlength="100" required placeholder="Whose key it is">
                            </div>
                            <div class="field">
                                <label for="public_key">Public key</label>
                                <textarea id="public_key" name="public_key" required spellcheck="false" placeholder="ssh-ed25519 AAAA… alice@laptop"></textarea>
                            </div>
                            <div class="field">
                                <label for="access">Access</label>
                                <select id="access" name="access" style="width:100%">
                                    <option value="">None yet</option>
                                    <option value="all">All servers and sites</option>
                                    <option value="default">All servers and sites, also new ones</option>
                                </select>
                            </div>
                            <button class="btn btn-primary" type="submit">Add key</button>
                        </form>
                    </div>
                </details>
            @endif
        </div>
    </div>

    {!! $notices !!}

    @if ($servers->isEmpty())
        <div class="card empty block"><p class="muted">There is no server whose access you may see. That takes being owner or admin of its project.</p></div>
    @endif

    {{-- Only when there is something to do about a server. --}}
    @if ($failed->isNotEmpty() || $strangers->isNotEmpty())
        <div class="cards block">
            @if ($strangers->isNotEmpty())
                <article class="card" data-unknown>
                    <header><h3>Unknown keys</h3></header>
                    <ul>
                        @foreach ($strangers as $server)
                            <li class="line">
                                <span class="dot bad"></span>
                                <span class="where">{{ $server->name }} <span class="muted">{{ $unknown[$server->id] }} {{ Str::plural('key', $unknown[$server->id]) }} without a name</span></span>
                                <a class="btn btn-small" href="{{ Urls::index(['server' => $server->id] + $plain) }}">Show</a>
                            </li>
                        @endforeach
                    </ul>
                </article>
            @endif
            @if ($failed->isNotEmpty())
                <article class="card" data-failed>
                    <header><h3>Could not be checked</h3></header>
                    <ul>
                        @foreach ($failed as $server)
                            <li>
                                <div class="line">
                                    <span class="dot bad"></span>
                                    <span class="where">{{ $server->name }}</span>
                                    @if ($manageable[$server->id])
                                        <form method="POST" action="{{ Urls::to("servers/{$server->id}/inspect", $keep) }}">@csrf<button class="btn btn-small" type="submit">Try again</button></form>
                                    @endif
                                </div>
                                <p class="why">{{ $states[$server->id]['error'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                </article>
            @endif
        </div>
    @endif

    {{-- With a handful of keys everything is in sight. --}}
    @if ($servers->isNotEmpty() && ($keyCount > 8 || $query !== ''))
        <form class="filter" method="GET" action="{{ Urls::index() }}" role="search" data-filter-form>
            @if ($embed) <input type="hidden" name="embed" value="1"> @endif
            <label class="sr-only" for="filter">Search by key, owner or server</label>
            <input type="search" id="filter" name="q" value="{{ $query }}" placeholder="Search by key, owner or server" autocomplete="off" data-filter-input>
            <button class="btn" type="submit" data-filter-submit>Search</button>
            @if ($query !== '') <a class="btn" href="{{ Urls::index($plain) }}">Show all</a> @endif
        </form>
    @endif

    @if ($servers->isNotEmpty())
        @if ($keyCount === 0)
            <div class="card empty block"><p class="muted">No keys yet.</p></div>
        @else
            <div class="card empty block" data-filter-empty @if ($blocks !== []) hidden @endif><p class="muted">No key matches.</p></div>
        @endif

        <div class="cards block">
            @foreach ($blocks as $block)
                @php
                    $key = $block['key'];
                    $about = collect([$key->vito_owner, $key->comment])->filter(fn ($text) => filled($text) && $text !== $key->name)->unique()->implode(' · ');
                    $deletable = $canAddKeys && ! $key->isInVito() && $block['grants'] + $block['found'] + $block['elsewhere'] === 0;
                @endphp
                <article class="card" data-key-block data-search="{{ $block['search'] }}" aria-labelledby="key-{{ $key->id }}">
                    <header>
                        <div class="about">
                            <h3 id="key-{{ $key->id }}">{{ $key->name }}@if ($key->isDefault()) <span class="default" title="New servers and sites get this key by themselves">Default</span>@endif</h3>
                            @if ($about !== '') <p class="muted">{{ $about }}</p> @endif
                        </div>
                        <details class="menu">
                            <summary class="tool" title="More" aria-label="More for {{ $key->name }}"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg></summary>
                            <div>
                                <p class="id muted"><code>{{ $key->type }} {{ $key->fingerprint }}</code></p>
                                @if ($key->isDefault() && $canAddKeys)
                                    <form method="POST" action="{{ Urls::to("keys/{$key->id}/not-default", $keep) }}">@csrf<button type="submit">Do not add to new servers</button></form>
                                @endif
                                @if ($block['removable'] > 0)
                                    <form method="POST" action="{{ Urls::to("keys/{$key->id}/revoke-all", $keep) }}" data-confirm="{{ "Take all access of \"{$key->name}\" away?\n\nThe key is taken out of {$block['removable']} ".Str::plural('account', $block['removable']).". Sessions that are open stay open.".($key->isDefault() ? "\n\nIt is no longer a default key then." : '') }}">
                                        @csrf
                                        <button class="danger" type="submit">Take all access away</button>
                                    </form>
                                @elseif ($deletable)
                                    <form method="POST" action="{{ Urls::to("keys/{$key->id}/delete", $keep) }}" data-confirm="{{ "Delete the key \"{$key->name}\"? It has no access anywhere." }}">
                                        @csrf
                                        <button class="danger" type="submit">Delete key</button>
                                    </form>
                                @endif
                            </div>
                        </details>
                    </header>

                    @if ($block['rows'] !== [])
                        <ul>
                            @foreach ($block['rows'] as $row)
                                @php $server = $row['server']; @endphp
                                <li data-key-server="{{ $server->id }}">
                                    @php
                                        // More than a few users of one server are one line that opens; what needs a look is said on it.
                                        $many = count($row['accounts']) > 3;
                                        $tones = array_count_values(array_column($row['accounts'], 'tone'));
                                    @endphp
                                    @if ($many)
                                        <details class="many">
                                            <summary class="line">
                                                <span class="dot {{ $row['tone'] }}"></span>
                                                <span class="where"><a href="{{ Urls::index(['server' => $server->id] + $plain) }}">{{ $server->name }}</a></span>
                                                @if ($tones['bad'] ?? 0) <span class="state bad">{{ $tones['bad'] }} failed</span>
                                                @elseif ($tones['busy'] ?? 0) <span class="state busy">{{ $tones['busy'] }} in progress…</span> @endif
                                                <span class="muted count">{{ count($row['accounts']) }} users</span>
                                            </summary>
                                            <div class="accounts all">
                                                @foreach ($row['accounts'] as $access)
                                                    {!! view()->file($account, ['access' => $access, 'label' => $access['user'], 'key' => $key, 'server' => $server, 'manageable' => $row['manageable'], 'back' => $keep])->render() !!}
                                                @endforeach
                                            </div>
                                        </details>
                                    @else
                                    <div class="line">
                                        <span class="dot {{ $row['tone'] }}"></span>
                                        <span class="where"><a href="{{ Urls::index(['server' => $server->id] + $plain) }}">{{ $server->name }}</a></span>
                                        <span class="accounts">
                                            @foreach ($row['accounts'] as $access)
                                                {!! view()->file($account, ['access' => $access, 'label' => $access['user'], 'key' => $key, 'server' => $server, 'manageable' => $row['manageable'], 'back' => $keep])->render() !!}
                                            @endforeach
                                        </span>
                                    </div>
                                    @endif
                                    @foreach (array_unique(array_filter(array_column($row['accounts'], 'error'))) as $error)
                                        <p class="why">{{ $error }}</p>
                                    @endforeach
                                </li>
                            @endforeach
                        </ul>
                    @elseif ($block['own'] === [] && $block['elsewhere'] === 0)
                        <p class="none muted">No access yet</p>
                    @endif
                    @if ($block['elsewhere'] > 0)
                        <p class="note muted" @if ($block['rows'] === []) style="padding-top:12px" @endif>Also has access on servers you cannot see ({{ $block['elsewhere'] }}).</p>
                    @endif
                    @if ($block['own'] !== [])
                        <p class="note muted" @if ($block['rows'] === []) style="padding-top:12px" @endif>Vito's own key on {{ implode(', ', $block['own']) }}.</p>
                    @endif

                    @php $anywhere = $canAddKeys && $block['own'] === [] && in_array(true, $manageable, true) && ($block['without'] > 0 || ! $key->isDefault()); @endphp
                    @if ($block['targets'] !== [] || $anywhere)
                        {{-- One list of "server: user" that only holds the users of each server, so it is right without
                             a script. The page's script turns it into two lists: the server, then its users. --}}
                        <details class="add">
                            <summary>+ Give access</summary>
                            @if ($block['targets'] !== [])
                            <form method="POST" action="{{ Urls::to("keys/{$key->id}/grants", $keep) }}" data-grant-form>
                                @csrf
                                <label class="sr-only" for="target-{{ $key->id }}">Server and Linux user</label>
                                <select id="target-{{ $key->id }}" name="target" required data-grant-target>
                                    <option value="">Server and user…</option>
                                    {{-- Written without line breaks and indentation: with many keys and servers these lines are most of the page. --}}
                                    @foreach ($block['targets'] as $target)<optgroup label="{{ $target['server']->name }}" data-server="{{ $target['server']->id }}">@foreach ($target['users'] as $user)<option value="{{ $target['server']->id }}:{{ $user }}">{{ $target['server']->name }}: {{ $user }}</option>@endforeach</optgroup>@endforeach

                                </select>
                                <button class="btn btn-small btn-primary" type="submit">Give access</button>
                            </form>
                            @endif
                            @if ($anywhere)
                                @php $question = "Give \"{$key->name}\" access to all servers and sites?\n\nEvery server is looked at first, then the key is added to the user Vito works with and to the users of all sites that are there. Not to root."; @endphp
                                <div class="everywhere">
                                    @if ($block['without'] > 0)
                                        <form method="POST" action="{{ Urls::to("keys/{$key->id}/everywhere", $keep) }}" data-confirm="{{ $question }}">@csrf<button class="btn btn-small" type="submit">All servers and sites</button></form>
                                    @endif
                                    @unless ($key->isDefault())
                                        <form method="POST" action="{{ Urls::to("keys/{$key->id}/everywhere", $keep) }}" data-confirm="{{ $question."\n\nNew servers and sites get it by themselves from then on." }}">@csrf<input type="hidden" name="default" value="1"><button class="btn btn-small" type="submit">All servers and sites, also new ones</button></form>
                                    @endunless
                                </div>
                            @endif
                        </details>
                    @endif
                </article>
            @endforeach
        </div>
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

        const empty = document.querySelector('[data-filter-empty]');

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
            user.add(new Option('User…', ''));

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
