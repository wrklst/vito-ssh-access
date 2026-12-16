@if (session('ssh-access.error'))
    <p class="notice error" role="alert">{{ session('ssh-access.error') }}</p>
@elseif (session('ssh-access.status') && ! $working)
    {{-- While something is being worked on, it shows where it happens. --}}
    <p class="notice" role="status">{{ session('ssh-access.status') }}</p>
@endif
