@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    // Everything the last inspections found in accounts without a grant, on servers that can be changed.
    $foundOn = fn (int $serverId): int => array_sum(array_map(fn (array $byServer): int => count($byServer[$serverId] ?? []), $found));
    $foundAll = $servers->filter(fn ($server) => $manageable[$server->id])->sum(fn ($server) => $foundOn($server->id));
    $anyManageable = collect($manageable)->contains(true);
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
                Which key may log in as which Linux user on which server. One row per key, one column per server;
                every grant is its own entry and is taken away on its own.
            </p>
        </div>
        <div class="actions">
            @unless ($embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endunless
            @if ($anyManageable)
                <form method="POST" action="{{ Urls::to('inspect', $keep) }}">
                    @csrf
                    <button class="btn {{ $foundAll > 0 ? '' : 'btn-primary' }}" type="submit" title="Read the authorized_keys of every account of every server. Nothing is changed by that.">Inspect all servers</button>
                </form>
            @endif
            @if ($foundAll > 0)
                <form method="POST" action="{{ Urls::to('adopt-all', $keep) }}"
                      data-confirm="{{ "Take all {$foundAll} ".Str::plural('key', $foundAll)." that ".($foundAll === 1 ? 'is' : 'are')." in an account without a grant over as ".Str::plural('grant', $foundAll)."?\n\nNothing changes on the servers: the keys stay where they are and are listed here from then on, where each can be revoked." }}">
                    @csrf
                    <button class="btn btn-primary" type="submit">Adopt all found ({{ $foundAll }})</button>
                </form>
            @endif
        </div>
    </div>

    {!! $notices !!}

    <nav class="tabs" aria-label="Views">
        <a href="{{ Urls::index($keep) }}" aria-current="page">Keys and servers</a>
        <a href="{{ Urls::index(['view' => 'audit'] + $keep) }}">Audit trail</a>
    </nav>

    @if ($servers->isEmpty())
        <div class="card empty muted">
            There is no server whose access you may see. That takes being owner or admin of the server's project.
        </div>
    @else
        <div class="card scroll">
            <table>
                <thead>
                <tr>
                    <th scope="col">Key</th>
                    @foreach ($servers as $server)
                        <th scope="col">
                            <a href="{{ Urls::index(['server' => $server->id] + $keep) }}" title="The accounts of this server and what is in them">{{ $server->name }}</a><br>
                            {{ $server->project?->name }}@unless ($manageable[$server->id]) · not ready @endunless
                            @php $state = $states[$server->id]; @endphp
                            <div style="font-weight:400">
                                @switch($state['state'])
                                    @case(Overview::WAITING) <span class="badge info">Inspection waits for its turn</span> @break
                                    @case(Overview::INSPECTING) <span class="badge info">Inspecting…</span> @break
                                    @case(Overview::INSPECTION_FAILED) <span class="badge bad" title="{{ $state['error'] }}">Inspection failed</span> @break
                                @endswitch
                                @if ($state['inspected_at'])
                                    <span title="{{ $state['inspected_at']->toDateTimeString() }}">Inspected {{ $state['inspected_at']->diffForHumans() }}</span>
                                @else
                                    Not inspected yet
                                @endif
                            </div>
                            @if ($state['state'] === Overview::INSPECTION_FAILED)
                                <div class="error-text" style="white-space:normal;font-weight:400;max-width:260px">{{ $state['error'] }}</div>
                            @endif
                            @if (($unknown[$server->id] ?? 0) > 0)
                                <div style="font-weight:400">
                                    <a href="{{ Urls::index(['server' => $server->id] + $keep) }}">{{ $unknown[$server->id] }} unknown {{ Str::plural('key', $unknown[$server->id]) }}</a>
                                </div>
                            @endif
                            @if ($manageable[$server->id] && $foundOn($server->id) > 0)
                                <form method="POST" action="{{ Urls::to("servers/{$server->id}/adopt-all", $keep) }}" style="margin-top:4px"
                                      data-confirm="{{ 'Take all '.$foundOn($server->id).' found on '.$server->name.' over as grants? Nothing changes on the server.' }}">
                                    @csrf
                                    <button class="btn btn-small" type="submit">Adopt all found ({{ $foundOn($server->id) }})</button>
                                </form>
                            @endif
                        </th>
                    @endforeach
                    <th scope="col"></th>
                </tr>
                </thead>
                <tbody>
                @if ($keys->isEmpty())
                    <tr>
                        <td class="muted" colspan="{{ $servers->count() + 2 }}">
                            No keys yet. The keys of Vito's own SSH Keys page appear here by themselves; there are none. Add the public key of a
                            person or of a purpose, such as a deployment, below; then give it access here.
                        </td>
                    </tr>
                @endif
                @foreach ($keys as $key)
                    @php $mine = $grants[$key->id] ?? []; @endphp
                    <tr>
                        <th scope="row">
                            {{ $key->name }}
                            <div class="muted small mono">{{ $key->type }} {{ $key->fingerprint }}</div>
                            @if ($key->comment !== '')
                                <div class="muted small">{{ $key->comment }}</div>
                            @endif
                            @if ($key->origin())
                                <div class="muted small">{{ $key->origin() }}</div>
                            @endif
                            @if (($elsewhere[$key->id] ?? 0) > 0)
                                <div class="muted small">Also {{ $elsewhere[$key->id] }} {{ Str::plural('grant', $elsewhere[$key->id]) }} on servers you cannot see here.</div>
                            @endif
                        </th>
                        @foreach ($servers as $server)
                            @php $here = $mine[$server->id] ?? []; @endphp
                            <td class="cell">
                                @foreach ($here as $grant)
                                    @php $status = Overview::status($grant); @endphp
                                    <div class="grant">
                                        <code>{{ $grant->linux_user }}</code>
                                        <span class="badge {{ $status['tone'] }}" title="{{ $status['hint'] }}">{{ $status['label'] }}</span>
                                        @if ($manageable[$server->id] && ! isset($busy[$grant->id]))
                                            @if ($grant->status !== Grant::REMOVING || $grant->last_error !== null)
                                                <form method="POST" action="{{ Urls::to("grants/{$grant->id}/revoke", $keep) }}"
                                                      data-confirm="{{ "Take the access of \"{$key->name}\" as {$grant->linux_user} on {$server->name} away?\n\nThe key is taken out of the authorized_keys of that account. Sessions that are open stay open." }}">
                                                    @csrf
                                                    <button class="btn btn-small btn-danger" type="submit">{{ $grant->status === Grant::REMOVING ? 'Try again' : 'Revoke' }}</button>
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
                                @foreach ($found[$key->id][$server->id] ?? [] as $user)
                                    <div class="grant found" title="The last inspection found this key in the account. There is no grant for it here.">
                                        <code>{{ $user }}</code>
                                        <span class="badge warn">There, not granted here</span>
                                        @if ($manageable[$server->id])
                                            <form method="POST" action="{{ Urls::to("servers/{$server->id}/adopt", $keep) }}">
                                                @csrf
                                                <input type="hidden" name="key_id" value="{{ $key->id }}">
                                                <input type="hidden" name="user" value="{{ $user }}">
                                                <button class="btn btn-small" type="submit" title="Keep the key in the account and list it as a grant. Nothing changes on the server.">Adopt</button>
                                            </form>
                                        @endif
                                    </div>
                                @endforeach
                                @if ($here === [] && ($found[$key->id][$server->id] ?? []) === [] && in_array($server->id, $hints[$key->id] ?? [], true))
                                    <div class="muted small" style="margin-bottom:6px">
                                        Vito's SSH Keys page lists it on this server.
                                        {{ $states[$server->id]['inspected_at'] ? 'The last inspection did not find it in any account.' : 'Whether it is there shows once the server is inspected.' }}
                                    </div>
                                @endif
                                @php $free = array_values(array_diff($accounts[$server->id], array_map(fn ($grant) => $grant->linux_user, $here))); @endphp
                                @if (in_array($key->material, $own[$server->id], true))
                                    <span class="muted small">Vito's own key for this server. Not managed here.</span>
                                @elseif ($manageable[$server->id] && $free !== [])
                                    <form class="inline" method="POST" action="{{ Urls::to("servers/{$server->id}/grants", $keep) }}">
                                        @csrf
                                        <input type="hidden" name="key_id" value="{{ $key->id }}">
                                        <select class="small-field" name="user" aria-label="Linux user on {{ $server->name }} for {{ $key->name }}">
                                            @foreach ($free as $user)
                                                <option value="{{ $user }}">{{ $user }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-small" type="submit">Grant</button>
                                    </form>
                                @elseif ($here === [] && ($found[$key->id][$server->id] ?? []) === [])
                                    <span class="muted">–</span>
                                @endif
                            </td>
                        @endforeach
                        <td>
                            @if ($mine !== [])
                                <form method="POST" action="{{ Urls::to("keys/{$key->id}/revoke-all", $keep) }}"
                                      data-confirm="{{ "Take every access of \"{$key->name}\" away, on all servers you may manage?" }}">
                                    @csrf
                                    <button class="btn btn-small btn-danger" type="submit">Revoke everywhere</button>
                                </form>
                            @elseif ($key->isInVito())
                                <span class="muted small" title="It is on Vito's own SSH Keys page and would come back from there. Delete it there.">In Vito</span>
                            @elseif ($canAddKeys && ($elsewhere[$key->id] ?? 0) === 0)
                                <form method="POST" action="{{ Urls::to("keys/{$key->id}/delete", $keep) }}" data-confirm="{{ "Delete the key \"{$key->name}\"? It has no access anywhere." }}">
                                    @csrf
                                    <button class="btn btn-small" type="submit">Delete key</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="muted small" style="margin-top:8px">
            Only "Active" was confirmed by the server. A grant that is being removed counts as access until the server confirmed that the key is gone.
            "There, not granted here" is a key the last inspection found in an account that has no grant for it: "Adopt" lists it as a grant
            and changes nothing on the server. Keys nobody has a name for, and removing a key, are on the page of the server: its name leads there.
        </p>
    @endif

    @if ($unusable !== [])
        <h2>Known to Vito, cannot be used here</h2>
        <div class="card scroll">
            <table>
                <thead><tr><th scope="col">Name in Vito</th><th scope="col">Owner</th><th scope="col">Why not</th></tr></thead>
                <tbody>
                @foreach ($unusable as $theirs)
                    <tr><td>{{ $theirs['name'] }}</td><td>{{ $theirs['owner'] ?? '–' }}</td><td>{{ $theirs['reason'] }}</td></tr>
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
</body>
</html>
