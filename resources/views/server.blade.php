@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    $back = ['server' => $server->id] + $keep;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <div>
            <h1>SSH access to {{ $server->name }}</h1>
            <p class="muted">@if ($inspecting) Checking… @elseif ($inspection?->inspected_at) Checked {{ $inspection->inspected_at->diffForHumans() }} @else Not checked yet @endif</p>
        </div>
        <div class="actions">
            <a class="btn" href="{{ Urls::index($keep) }}" @if ($embed) data-all-servers @endif>All keys</a>
            @if ($manageable)
                <form method="POST" action="{{ Urls::to("servers/{$server->id}/inspect", $back) }}">
                    @csrf
                    <button class="btn" type="submit" @disabled($inspecting)>Check server</button>
                </form>
            @endif
        </div>
    </div>

    {!! $notices !!}

    @if ($failure !== null)
        <p class="notice error">The server could not be checked. {{ $failure }}</p>
    @endif
    @unless ($manageable)
        <p class="notice">The server is not ready, or you may not manage it. Nothing can be changed here.</p>
    @endunless

    <div class="cards block">
        @foreach ($accounts as $card)
            <article class="card" data-user="{{ $card['user'] }}">
                <header><h3>{{ $card['user'] }}</h3></header>
                @if ($card['error']) <p class="why" style="padding:12px 16px">{{ $card['error'] }}</p> @endif
                @if ($card['access'] !== [] || $card['vito'] || $card['unknown'] !== [])
                    <ul>
                        @foreach ($card['access'] as $access)
                            <li>
                                <div class="line">
                                    <span class="dot {{ $access['tone'] }}"></span>
                                    <span class="where">
                                        {{ $access['key']?->name }}
                                        @if ($access['options']) <span class="muted">limited by <code>{{ $access['options'] }}</code></span> @endif
                                    </span>
                                    {!! view()->file($account, ['access' => $access, 'label' => null, 'key' => $access['key'], 'server' => $server, 'manageable' => $manageable, 'back' => $back])->render() !!}
                                </div>
                                @if ($access['error']) <p class="why">{{ $access['error'] }}</p> @endif
                            </li>
                        @endforeach
                        @if ($card['vito'])
                            <li class="line"><span class="dot ok"></span><span class="where">Vito <span class="muted">manages the server with it</span></span></li>
                        @endif
                        @foreach ($card['unknown'] as $line)
                            <li>
                                <div class="line">
                                    <span class="dot bad"></span>
                                    <span class="where" title="{{ $line['type'] }} {{ $line['fingerprint'] }}">
                                        Unknown key
                                        <span class="muted">{{ $line['comment'] !== '' ? $line['comment'] : Str::limit($line['fingerprint'], 22) }}</span>
                                        @if ($line['options'] !== '') <span class="muted">limited by <code>{{ $line['options'] }}</code></span> @endif
                                    </span>
                                    @if ($manageable && $canAddKeys)
                                        <form class="name" method="POST" action="{{ Urls::to("servers/{$server->id}/name", $back) }}">
                                            @csrf
                                            <input type="hidden" name="user" value="{{ $card['user'] }}">
                                            <input type="hidden" name="fingerprint" value="{{ $line['fingerprint'] }}">
                                            <input type="text" name="name" maxlength="100" required placeholder="Whose key is it?" value="{{ $line['vito_name'] }}" aria-label="Name for this key">
                                            <button class="btn btn-small" type="submit" title="With a name the key is listed, and its access can be taken away">Name it</button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @elseif (! $card['error'])
                    <p class="none muted">No keys</p>
                @endif

                @if ($manageable && $card['free'] !== [])
                    <details class="add">
                        <summary>+ Give a key access</summary>
                        <form method="POST" action="{{ Urls::to("servers/{$server->id}/grants", $back) }}">
                            @csrf
                            <input type="hidden" name="user" value="{{ $card['user'] }}">
                            <select name="key_id" required aria-label="Key">
                                @foreach ($card['free'] as $key)
                                    <option value="{{ $key->id }}">{{ $key->name }}</option>
                                @endforeach
                            </select>
                            <button class="btn btn-small btn-primary" type="submit">Give access</button>
                        </form>
                    </details>
                @endif
            </article>
        @endforeach
    </div>
</main>
{!! $scripts !!}
</body>
</html>
