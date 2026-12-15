<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess;

/**
 * The addresses of the plugin's pages.
 *
 * They are built from paths, never from route names: Vito caches its routes in production, and routes a plugin
 * adds afterwards cannot be found by name there.
 */
class Urls
{
    public const string PREFIX = 'ssh-access';

    /** The keys and the audit trail, for programs, with an API key of Vito. */
    public const string API_PROJECT = 'api/projects/{project}/ssh-access';

    /** What a key may do on one server. */
    public const string API_SERVER = 'api/projects/{project}/servers/{server}/ssh-access';

    /**
     * @param  array<string, mixed>  $query
     */
    public static function index(array $query = []): string
    {
        return self::to('', $query);
    }

    /**
     * An address below the page's own.
     *
     * @param  array<string, mixed>  $query
     */
    public static function to(string $path, array $query = []): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return url('/'.self::PREFIX.($path === '' ? '' : '/'.ltrim($path, '/'))).($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The page inside Vito's layout, where the navigation script is switched on; its own page otherwise. With a
     * server it shows the accounts of that server.
     */
    public static function inVito(?int $serverId = null): string
    {
        if (! config('ssh-access.vito_navigation', true)) {
            return self::index(['server' => $serverId]);
        }

        return $serverId === null ? url('/servers?ssh-access=all') : url("/servers/{$serverId}?ssh-access={$serverId}");
    }

    /**
     * The address of a static file of the plugin. It carries a stamp of the file, so browsers fetch a new version
     * after an update and keep the current one otherwise.
     */
    public static function asset(string $file): string
    {
        $path = __DIR__.'/resources/assets/'.$file;

        return url('/'.self::PREFIX.'/assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    public static function servers(): string
    {
        return url('/servers');
    }
}
