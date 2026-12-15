<?php

// Run inside a VitoDeploy checkout whose routes and configuration are cached, as on a production instance:
// php artisan tinker --execute 'require "app/Vito/Plugins/Wrklst/VitoSshAccess/bin/production-check.php";'
//
// Routes added by a plugin are not part of Vito's route cache and cannot be found by name there, and Vito switches
// a plugin off whose start throws. The tests run without caches and cannot see either.

use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (! app()->routesAreCached() || ! app()->configurationIsCached()) {
    throw new RuntimeException('Routes and configuration have to be cached for this check.');
}

(new Plugin)->boot();
(new Plugin)->boot(); // Starting twice must not fail either.

// Vito asks every action for its form on each page that lists servers.
foreach (config('server.features.ssh-access.actions') as $action) {
    (new $action['handler'](new Server))->form()?->toArray();
}

// The sign-in page still renders, carries the navigation script, and the script is served.
$page = app(Kernel::class)->handle(Request::create('/login'));

if ($page->getStatusCode() !== 200 || ! str_contains((string) $page->getContent(), InjectNavigation::MARKER)) {
    throw new RuntimeException('The sign-in page answered '.$page->getStatusCode().' or lacks the navigation script.');
}

preg_match('/<script src="([^"]+ssh-access[^"]+navigation\.js)"/', (string) $page->getContent(), $match);

$script = app(Kernel::class)->handle(Request::create($match[1] ?? '/missing'));

if ($script->getStatusCode() !== 200) {
    throw new RuntimeException('The navigation script answered '.$script->getStatusCode().'.');
}

// Without a token the endpoint has to be there and refuse, not be missing.
$request = Request::create('/api/projects/1/servers/1/ssh-access');
$request->headers->set('Accept', 'application/json');
$api = app(Kernel::class)->handle($request);

if ($api->getStatusCode() !== 401) {
    throw new RuntimeException('The endpoint answered '.$api->getStatusCode().' without a token, expected 401.');
}

$request = Request::create('/api/projects/1/ssh-access/keys');
$request->headers->set('Accept', 'application/json');
$keys = app(Kernel::class)->handle($request);

if ($keys->getStatusCode() !== 401) {
    throw new RuntimeException('The endpoint for keys answered '.$keys->getStatusCode().' without a token, expected 401.');
}

echo 'production-ok';
