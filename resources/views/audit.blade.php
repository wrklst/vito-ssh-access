@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
{!! $head !!}
<body>
<main>
    <div class="head">
        <h1>History</h1>
        <div class="actions"><a class="btn" href="{{ Urls::index($keep) }}">Back</a></div>
    </div>

    {!! $notices !!}

    <div class="card scroll block">
        @if ($events->isEmpty())
            <p class="empty muted">Nothing has happened yet.</p>
        @else
            <table>
                <thead><tr><th scope="col">When</th><th scope="col">Who</th><th scope="col">What</th><th scope="col">Key</th><th scope="col">Where</th><th scope="col"></th></tr></thead>
                <tbody>
                @foreach ($events as $event)
                    <tr>
                        <td style="white-space:nowrap" title="{{ $event->created_at?->toDateTimeString() }} UTC">{{ $event->created_at?->format('Y-m-d H:i') }}</td>
                        <td>{{ $event->user_name ?? '–' }}</td>
                        <td>{{ $event->label() }}</td>
                        <td title="{{ $event->fingerprint }}">{{ $event->key_name }}</td>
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
