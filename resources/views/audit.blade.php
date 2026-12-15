@php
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
            <p class="muted" style="margin-top:4px">Who asked for what, and how the server answered. Newest first.</p>
        </div>
    </div>

    {!! $notices !!}

    <nav class="tabs" aria-label="Views">
        <a href="{{ Urls::index($keep) }}">Keys and servers</a>
        <a href="{{ Urls::index(['view' => 'audit'] + $keep) }}" aria-current="page">Audit trail</a>
    </nav>

    <div class="card scroll">
        @if ($events->isEmpty())
            <p class="empty muted">Nothing has happened yet.</p>
        @else
            <table>
                <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">What</th><th scope="col">Key</th><th scope="col">Where</th><th scope="col">Detail</th></tr></thead>
                <tbody>
                @foreach ($events as $event)
                    <tr>
                        <td style="white-space:nowrap" title="{{ $event->created_at?->diffForHumans() }}">{{ $event->created_at?->format('Y-m-d H:i:s') }}</td>
                        <td>{{ $event->user_name ?? '–' }}</td>
                        <td>{{ $event->label() }}</td>
                        <td>{{ $event->key_name }}<div class="muted small mono">{{ $event->fingerprint }}</div></td>
                        <td>
                            @if ($event->server_name)
                                <code>{{ $event->linux_user }}</code> on {{ $event->server_name }}
                            @endif
                        </td>
                        <td class="muted">{{ $event->detail }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</main>
{!! $scripts !!}
</body>
</html>
