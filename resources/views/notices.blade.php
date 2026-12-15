@if (session('ssh-access.error'))
    <p class="notice error" role="alert">{{ session('ssh-access.error') }}</p>
@endif
@if (session('ssh-access.status') || $working)
    <p class="notice" role="status">{{ session('ssh-access.status') ?? 'Servers are being worked on. This page refreshes until that is done.' }}</p>
@endif
