<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Console\KeepUpCommand;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Controllers\ApiController;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Controllers\PageController;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\ServerFeatures\OpenAccess;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    /** Vito from 4.4 on. */
    private const string NAVIGATION_ITEM = 'App\\Plugins\\RegisterNavigationItem';

    public const string VIEW_NAMESPACE = 'ssh-access';

    public const string FEATURE = 'ssh-access';

    protected string $name = 'SSH Access';

    protected string $description = 'One place for who may log in where: give the keys of people access to Linux users of servers, see what is granted, and take it away again.';

    public function boot(): void
    {
        config(['ssh-access' => array_replace(require __DIR__.'/config.php', config('ssh-access', []))]);

        RegisterViews::make(self::VIEW_NAMESPACE)->path(__DIR__.'/resources/views')->register();

        RegisterCommand::make(KeepUpCommand::class)->register();

        $this->registerRoutes();
        $this->registerNavigation();
        $this->registerFeatures();
        $this->registerSchedule();
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }

    /**
     * Whether Vito lists plugin entries in its own navigation (from 4.4 on). Up to 4.3 the navigation script adds the
     * entries itself.
     */
    public static function hasNativeNavigation(): bool
    {
        return class_exists(self::NAVIGATION_ITEM);
    }

    /**
     * The entries "SSH Access" in Vito's main navigation (after "Sites") and in the menu of a server (after "SSH Keys"). They lead to the plugin's own page; the navigation script adds the plugin's icon and the number and opens the page inside Vito's layout instead.
     */
    private function registerNavigation(): void
    {
        if (! self::hasNativeNavigation() || ! config('ssh-access.vito_navigation', true)) {
            return;
        }

        $item = self::NAVIGATION_ITEM;
        // Vito starts its plugins anew with an empty list, but a plugin that is started twice must not fail.
        $registered = $item::get();

        if (! array_key_exists('ssh-access', $registered)) {
            $item::make('ssh-access')->label('SSH Access')->url('/'.Urls::PREFIX)->icon('key-round')->order(180)->register();
        }
        if (! array_key_exists('ssh-access-server', $registered)) {
            $item::make('ssh-access-server')->label('SSH Access')->url('/'.Urls::PREFIX.'?server={server}')->icon('key-round')->order(455)->server()->register();
        }
    }

    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'has-project'])->prefix(Urls::PREFIX)->group(function (): void {
            Route::get('/', [PageController::class, 'index']);
            Route::get('/summary', [PageController::class, 'summary']);
            Route::post('/inspect', [PageController::class, 'inspectAll']);
            Route::post('/keys', [PageController::class, 'addKey']);
            Route::post('/keys/{key}/delete', [PageController::class, 'deleteKey'])->whereNumber('key');
            Route::post('/keys/{key}/revoke-all', [PageController::class, 'revokeAll'])->whereNumber('key');
            Route::post('/keys/{key}/everywhere', [PageController::class, 'everywhere'])->whereNumber('key');
            Route::post('/keys/{key}/not-default', [PageController::class, 'notDefault'])->whereNumber('key');
            Route::post('/keys/{key}/grants', [PageController::class, 'grantTo'])->whereNumber('key');
            Route::post('/grants/{grant}/revoke', [PageController::class, 'revoke'])->whereNumber('grant');
            Route::post('/grants/{grant}/retry', [PageController::class, 'retry'])->whereNumber('grant');
            Route::post('/servers/{server}/grants', [PageController::class, 'grant'])->whereNumber('server');
            Route::post('/servers/{server}/inspect', [PageController::class, 'inspect'])->whereNumber('server');
            Route::post('/servers/{server}/remove', [PageController::class, 'remove'])->whereNumber('server');
            Route::post('/servers/{server}/name', [PageController::class, 'name'])->whereNumber('server');
        });

        // The same middleware and abilities as the endpoints of Vito's own API.
        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(Urls::API_PROJECT)->group(function (): void {
            Route::get('/keys', [ApiController::class, 'keys'])->middleware('ability:read');
            Route::post('/keys', [ApiController::class, 'addKey'])->middleware('ability:write');
            Route::post('/keys/{key}/everywhere', [ApiController::class, 'everywhere'])->middleware('ability:write')->whereNumber('key');
            Route::delete('/keys/{key}', [ApiController::class, 'deleteKey'])->middleware('ability:write')->whereNumber('key');
            Route::get('/events', [ApiController::class, 'events'])->middleware('ability:read');
            Route::get('/servers', [ApiController::class, 'servers'])->middleware('ability:read');
            Route::post('/inspect', [ApiController::class, 'inspectAll'])->middleware('ability:write');
            Route::post('/adopt', [ApiController::class, 'adoptAll'])->middleware('ability:write');
        });

        Route::middleware(['api', 'auth:sanctum', 'can-see-project'])->prefix(Urls::API_SERVER)->group(function (): void {
            Route::get('/', [ApiController::class, 'server'])->middleware('ability:read');
            Route::post('/grants', [ApiController::class, 'grant'])->middleware('ability:write');
            Route::delete('/grants/{grant}', [ApiController::class, 'revoke'])->middleware('ability:write')->whereNumber('grant');
            Route::get('/operations/{operation}', [ApiController::class, 'operation'])->middleware('ability:read')->whereNumber('operation');
            Route::post('/inspect', [ApiController::class, 'inspect'])->middleware('ability:write');
            Route::get('/inspection', [ApiController::class, 'inspection'])->middleware('ability:read');
            Route::post('/inspection/adopt', [ApiController::class, 'adopt'])->middleware('ability:write');
            Route::post('/inspection/adopt-all', [ApiController::class, 'adoptFound'])->middleware('ability:write');
            Route::post('/inspection/remove', [ApiController::class, 'remove'])->middleware('ability:write');
            Route::post('/inspection/name', [ApiController::class, 'name'])->middleware('ability:write');
        });

        // The navigation script is also loaded on the sign-in page (see InjectNavigation), so it is served without
        // a session. It is the same file as in the public repository.
        Route::middleware(['web'])
            ->get(Urls::PREFIX.'/assets/{stamp}/{file}', [PageController::class, 'asset'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js']);

        app('router')->pushMiddlewareToGroup('web', InjectNavigation::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    private function registerSchedule(): void
    {
        $register = static function (Schedule $schedule): void {
            $schedule->command('ssh-access:keep-up')->everyFiveMinutes()->withoutOverlapping(10);
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }

    /**
     * Vito refuses a feature that is registered twice, and it switches a plugin off whose start fails. The feature
     * is already there when the configuration was cached while the plugin was running, so it is added only where
     * it is missing.
     */
    private function registerFeatures(): void
    {
        if (config('server.features.'.self::FEATURE) !== null) {
            return;
        }

        RegisterServerFeature::make(self::FEATURE)
            ->label('SSH Access')
            ->description('Which key may log in as which Linux user of this server, and what is in the accounts')
            ->register();

        RegisterServerFeatureAction::make(self::FEATURE, 'open')
            ->label('Open')
            ->handler(OpenAccess::class)
            ->register();
    }
}
