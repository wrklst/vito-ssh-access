@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    $back = ['server' => $server->id] + $keep;
    $what = [Operation::GRANT => 'Grant', Operation::REVOKE => 'Revoke', Operation::REMOVE => 'Remove a key without a grant', Operation::INSPECT => 'Inspect'];
    $tone = [Operation::DONE => 'ok', Operation::FAILED => 'bad', Operation::QUEUED => 'plain', Operation::RUNNING => 'info'];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>SSH access to {{ $server->name }}</h1>
            <p class="muted" style="margin-top:4px">
                The accounts of this server that Vito knows, and the keys in their <code>authorized_keys</code>.
                @if ($inspection?->inspected_at)
                    Read {{ $inspection->inspected_at->diffForHumans() }}.
                @else
                    Not read yet.
                @endif
            </p>
        </div>
        <div class="actions">
            <a class="btn" href="{{ Urls::index($keep) }}" @if ($embed) data-all-servers @endif>All servers</a>
            @if ($manageable)
                <form method="POST" action="{{ Urls::to("servers/{$server->id}/inspect", $back) }}">
                    @csrf
                    <button class="btn btn-primary" type="submit" @disabled($inspecting)>{{ $inspecting ? 'Inspecting…' : 'Inspect now' }}</button>
                </form>
            @endif
        </div>
    </div>

    {!! $notices !!}

    @unless ($manageable)
        <p class="notice warning">The server is not ready, or you may not manage it. Nothing can be changed here.</p>
    @endunless
    @if ($stale)
        <p class="notice warning">Keys were granted or revoked since the accounts were read. "Inspect now" reads them again.</p>
    @endif

    <h2>Grants</h2>
    <div class="card scroll">
        @if ($grants->isEmpty())
            <p class="empty muted">No key has a grant on this server.</p>
        @else
            <table>
                <thead><tr><th scope="col">Linux user</th><th scope="col">Key</th><th scope="col">Status</th><th scope="col"></th></tr></thead>
                <tbody>
                @foreach ($grants as $grant)
                    @php $status = Overview::status($grant); @endphp
                    <tr>
                        <td><code>{{ $grant->linux_user }}</code></td>
                        <td>{{ $grant->key?->name }}<div class="muted small mono">{{ $grant->key?->fingerprint }}</div></td>
                        <td>
                            <span class="badge {{ $status['tone'] }}">{{ $status['label'] }}</span>
                            <div class="muted small">{{ $status['hint'] }}</div>
                        </td>
                        <td>
                            @if ($manageable && ! isset($busy[$grant->id]))
                                <div class="actions">
                                    @if ($grant->status !== Grant::REMOVING || $grant->last_error !== null)
                                        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/revoke", $back) }}"
                                              data-confirm="{{ "Take the access of \"{$grant->key?->name}\" as {$grant->linux_user} on {$server->name} away?\n\nThe key is taken out of the authorized_keys of that account. Sessions that are open stay open." }}">
                                            @csrf
                                            <button class="btn btn-small btn-danger" type="submit">{{ $grant->status === Grant::REMOVING ? 'Try again' : 'Revoke' }}</button>
                                        </form>
                                    @endif
                                    @if (in_array($grant->status, [Grant::FAILED, Grant::PENDING], true))
                                        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/retry", $back) }}">
                                            @csrf
                                            <button class="btn btn-small" type="submit">Try again</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
    @if ($manageable && $keys->isNotEmpty())
        <form class="card pad actions" method="POST" action="{{ Urls::to("servers/{$server->id}/grants", $back) }}">
            @csrf
            <span>Let</span>
            <select name="key_id" aria-label="Key">
                @foreach ($keys as $key)
                    <option value="{{ $key->id }}">{{ $key->name }}</option>
                @endforeach
            </select>
            <span>log in as</span>
            <select name="user" aria-label="Linux user">
                @foreach ($users as $user)
                    <option value="{{ $user }}">{{ $user }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Grant</button>
        </form>
    @endif

    <h2>What is in the accounts</h2>
    <p class="muted" style="margin-top:4px">
        Every key the last inspection found, by account. A key Vito itself logs in with is shown and never touched:
        without it Vito, and this page with it, would be locked out of the server.
        Nothing is removed that nobody asked to remove.
    </p>
    @if ($manageable && $foundHere > 1)
        <form method="POST" action="{{ Urls::to("servers/{$server->id}/adopt-all", $back) }}" style="margin-top:12px"
              data-confirm="{{ "Take all {$foundHere} keys that are in an account without a grant over as grants? Nothing changes on the server." }}">
            @csrf
            <button class="btn" type="submit">Adopt all found ({{ $foundHere }})</button>
        </form>
    @endif
    @if ($inspection === null)
        <div class="card empty muted">The accounts of this server were not read yet. "Inspect now" reads them; nothing is changed by that.</div>
    @endif
    @foreach ($accounts as $account)
        <div class="card">
            <div class="account-head">
                <h3><code style="font-size:13px">{{ $account['user'] }}</code></h3>
                <span class="muted small">
                    @if ($account['state'] === Inspection::MISSING)
                        No authorized_keys: nobody can log in to this account with a key.
                    @elseif ($account['state'] === Inspection::FAILED)
                        Could not be read
                    @else
                        {{ count($account['keys']) }} {{ Str::plural('key', count($account['keys'])) }}
                    @endif
                </span>
            </div>
            @if ($account['error'])
                <p class="error-text" style="padding:10px 14px">{{ $account['error'] }}</p>
            @endif
            @if ($account['keys'] !== [] || $account['missing'] !== [])
                <div class="scroll">
                <table>
                    <tbody>
                    @foreach ($account['keys'] as $line)
                        <tr>
                            <td style="width:150px">
                                @switch($line['kind'])
                                    @case(Overview::VITO) <span class="badge plain">Vito's own key</span> @break
                                    @case(Overview::GRANTED) <span class="badge ok">Granted</span> @break
                                    @case(Overview::LEFTOVER) <span class="badge warn">No grant</span> @break
                                    @default <span class="badge bad">Unknown</span>
                                @endswitch
                            </td>
                            <td>
                                @if ($line['kind'] === Overview::VITO)
                                    The key Vito logs in to this server with. Not managed here and never removed.
                                @elseif ($line['key'])
                                    {{ $line['key']->name }}
                                    @if ($line['kind'] === Overview::LEFTOVER)
                                        <span class="muted">is known here, but has no grant for this account.</span>
                                    @endif
                                @else
                                    <span class="muted">Nobody gave this key a name here.</span>
                                    @if ($line['vito_name'])
                                        Vito's own SSH Keys page calls it "{{ $line['vito_name'] }}".
                                    @endif
                                @endif
                                <div class="muted small mono">{{ $line['type'] }} {{ $line['fingerprint'] }}</div>
                                @if ($line['comment'] !== '')
                                    <div class="muted small">Comment on the server: {{ $line['comment'] }}</div>
                                @endif
                                @if ($line['options'] !== '')
                                    <div class="small">Restricted by options on the server: <code>{{ $line['options'] }}</code></div>
                                @endif
                            </td>
                            <td style="width:330px">
                                @if ($manageable && $line['kind'] === Overview::LEFTOVER)
                                    <div class="actions">
                                        <form method="POST" action="{{ Urls::to("servers/{$server->id}/adopt", $back) }}">
                                            @csrf
                                            <input type="hidden" name="key_id" value="{{ $line['key']->id }}">
                                            <input type="hidden" name="user" value="{{ $account['user'] }}">
                                            <button class="btn btn-small" type="submit" title="Keep the key in the account and list it as a grant">Take over as a grant</button>
                                        </form>
                                        <form method="POST" action="{{ Urls::to("servers/{$server->id}/remove", $back) }}"
                                              data-confirm="{{ "Take the key \"{$line['key']->name}\" out of the account {$account['user']} on {$server->name}?" }}">
                                            @csrf
                                            <input type="hidden" name="key_id" value="{{ $line['key']->id }}">
                                            <input type="hidden" name="user" value="{{ $account['user'] }}">
                                            <button class="btn btn-small btn-danger" type="submit">Remove from account</button>
                                        </form>
                                    </div>
                                @elseif ($manageable && $canAddKeys && $line['kind'] === Overview::UNKNOWN)
                                    <form class="inline" method="POST" action="{{ Urls::to("servers/{$server->id}/name", $back) }}">
                                        @csrf
                                        <input type="hidden" name="user" value="{{ $account['user'] }}">
                                        <input type="hidden" name="fingerprint" value="{{ $line['fingerprint'] }}">
                                        <input class="small-field" type="text" name="name" maxlength="100" required placeholder="Whose key is it?" value="{{ $line['vito_name'] }}" aria-label="Name for this key">
                                        <button class="btn btn-small" type="submit" title="Give the key a name. After that it can be taken over as a grant or removed.">Name it</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @foreach ($account['missing'] as $grant)
                        <tr>
                            <td><span class="badge bad">Missing</span></td>
                            <td>
                                {{ $grant->key?->name }} <span class="muted">has a grant for this account, but its key was not in the file.</span>
                                <div class="muted small mono">{{ $grant->key?->fingerprint }}</div>
                            </td>
                            <td>
                                @if ($manageable && ! isset($busy[$grant->id]))
                                    <form method="POST" action="{{ Urls::to("grants/{$grant->id}/retry", $back) }}">
                                        @csrf
                                        <button class="btn btn-small" type="submit">Put the key back</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </div>
    @endforeach

    <h2>Last operations on this server</h2>
    <div class="card scroll">
        @if ($operations->isEmpty())
            <p class="empty muted">Nothing was done on this server yet.</p>
        @else
            <table>
                <thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">Status</th><th scope="col">Result</th></tr></thead>
                <tbody>
                @foreach ($operations as $operation)
                    <tr>
                        <td class="muted" style="white-space:nowrap">{{ $operation->created_at?->diffForHumans() }}</td>
                        <td>
                            {{ $what[$operation->type] ?? $operation->type }}
                            @if ($operation->key_id)
                                · {{ $keyNames[$operation->key_id] ?? 'a key that was deleted' }}
                            @endif
                            @if ($operation->linux_user)
                                · <code>{{ $operation->linux_user }}</code>
                            @endif
                        </td>
                        <td><span class="badge {{ $tone[$operation->shownStatus()] ?? 'plain' }}">{{ $operation->status === Operation::QUEUED && $operation->isOpen() ? 'Waiting for its turn' : ucfirst($operation->shownStatus()) }}</span></td>
                        <td>{{ $operation->result }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
    <p class="muted small" style="margin-top:8px">Operations on one server run one after the other, in the order they were asked for.</p>
</main>
{!! $scripts !!}
</body>
</html>
