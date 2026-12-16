@php
    use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;

    /** One account a key may log in to, or one key of an account: what it is called, how it stands, and what can be done. */
    $grant = $access['grant'];
    $question = "Take the access of \"{$key?->name}\" as {$access['user']} on {$server->name} away?\n\nThe key is taken out of that account. Sessions that are open stay open.";
@endphp
<span class="account{{ $label === null && ! $access['label'] ? ' bare' : '' }}" data-account="{{ $access['user'] }}" data-state="{{ $access['tone'] }}">
    @if ($label !== null) <span>{{ $label }}</span> @endif
    @if ($access['label']) <span class="{{ $access['tone'] }}">{{ $access['label'] }}</span> @endif
    @if ($manageable && $access['retry'])
        <form method="POST" action="{{ Urls::to("grants/{$grant->id}/retry", $back) }}">@csrf<button class="link" type="submit">{{ $access['retry'] }}</button></form>
    @endif
    @if ($manageable && $access['remove'])
        <form method="POST" action="{{ $grant ? Urls::to("grants/{$grant->id}/revoke", $back) : Urls::to("servers/{$server->id}/remove", $back) }}" data-confirm="{{ $question }}">
            @csrf
            @if (! $grant)
                <input type="hidden" name="key_id" value="{{ $key->id }}">
                <input type="hidden" name="user" value="{{ $access['user'] }}">
            @endif
            <button class="tool" type="submit" title="Take access away" aria-label="Take the access of {{ $key->name }} as {{ $access['user'] }} on {{ $server->name }} away"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </form>
    @endif
</span>
