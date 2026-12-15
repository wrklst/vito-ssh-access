@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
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
        @unless ($embed)
            <div class="actions"><a class="btn" href="{{ Urls::servers() }}">Back to servers</a></div>
        @endunless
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
    @elseif ($keys->isEmpty())
        <div class="card empty muted">
            No keys yet. Add the public key of a person or of a purpose, such as a deployment, below; then give it access here.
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
                        </th>
                    @endforeach
                    <th scope="col"></th>
                </tr>
                </thead>
                <tbody>
                @foreach ($keys as $key)
                    @php $mine = $grants[$key->id] ?? []; @endphp
                    <tr>
                        <th scope="row">
                            {{ $key->name }}
                            <div class="muted small mono">{{ $key->type }} {{ $key->fingerprint }}</div>
                            @if ($key->comment !== '')
                                <div class="muted small">{{ $key->comment }}</div>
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
                                @elseif ($here === [])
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
            What else is in the accounts of a server, the name of the server tells: its page reads them.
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
            </p>
        </form>
    @endif
</main>
{!! $scripts !!}
</body>
</html>
