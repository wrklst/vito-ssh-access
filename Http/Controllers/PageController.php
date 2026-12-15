<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Refused;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoKeys;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoSync;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\KeyBlocks;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The page: which key may log in as whom on which server, the accounts of one server as an inspection found them,
 * and the audit trail.
 */
class PageController extends Controller
{
    public function __construct(private readonly Manager $manager) {}

    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();
        $this->manager->forgetDeletedServers();
        // What Vito's own SSH Keys page has is in the list without anybody typing it again.
        $sync = app(VitoSync::class)->run();

        $servers = $this->servers($request);

        if ($request->query('view') === 'audit') {
            return $this->audit($request, $servers);
        }

        if ($request->filled('server')) {
            $server = $servers->firstWhere('id', $request->integer('server'));
            abort_if($server === null, 404);

            return $this->server($request, $server);
        }

        // A server nobody looked at yet is looked at now, in the queue, so the table fills by itself.
        $this->manager->inspectNew($servers->filter(fn (Server $server): bool => $this->canManage($request, $server)));

        $ids = $servers->pluck('id')->all();
        $open = Overview::openOperations($ids);
        $found = Overview::found($servers);
        $elsewhere = Grant::query()->whereNotIn('server_id', $ids)->selectRaw('key_id, count(*) as number')->groupBy('key_id')->pluck('number', 'key_id');

        $manageable = $servers->mapWithKeys(fn (Server $server): array => [$server->id => $this->canManage($request, $server)])->all();
        $grants = Overview::grants($ids);
        $blocks = KeyBlocks::build(AccessKey::query()->orderBy('name')->get(), $servers, $manageable, $grants, $found['found'], $sync->hints(), $elsewhere->all());
        $query = self::text($request, 'q');

        return $this->page($request, 'overview', [
            'servers' => $servers,
            // One block per key. With something typed into the filter, the blocks that have every word of it.
            'blocks' => KeyBlocks::filter($blocks, $query),
            'keyCount' => count($blocks),
            'query' => trim($query),
            'manageable' => $manageable,
            'busy' => $open->pluck('grant_id')->filter()->flip(),
            'working' => $open->isNotEmpty(),
            'states' => Overview::inspectionStates($servers),
            'inspecting' => $open->filter(fn (Operation $operation): bool => $operation->type === Operation::INSPECT)->pluck('server_id')->flip(),
            // Grants the server had confirmed whose key the last inspection did not find.
            'missing' => Overview::missing($servers),
            'grantCounts' => Grant::query()->whereIn('server_id', $ids)->selectRaw('server_id, count(*) as number')->groupBy('server_id')->pluck('number', 'server_id'),
            // Per server, the keys in its accounts that nobody has a name for.
            'unknown' => $found['unknown'],
            'adoptable' => array_sum(array_column($blocks, 'adoptable')),
            'unusable' => $sync->unusable(),
        ]);
    }

    private function server(Request $request, Server $server): View
    {
        $inspection = Inspection::query()->where('server_id', $server->id)->first();
        $open = Overview::openOperations([$server->id]);

        return $this->page($request, 'server', [
            'server' => $server,
            'manageable' => $this->canManage($request, $server),
            'inspection' => $inspection,
            'stale' => Overview::inspectionIsStale($server, $inspection),
            'accounts' => Overview::inspection($server, $inspection),
            'users' => $server->getSshUsers(),
            'grants' => Grant::query()->where('server_id', $server->id)->with('key')->orderBy('linux_user')->get(),
            // A key Vito itself logs in to this server with is not offered for a grant, whatever it is called here.
            'keys' => AccessKey::query()->orderBy('name')->get()->reject(fn (AccessKey $key): bool => VitoKeys::isOwn($server, $key->material))->values(),
            'busy' => $open->pluck('grant_id')->filter()->flip(),
            'inspecting' => $open->contains(fn (Operation $operation): bool => $operation->type === Operation::INSPECT),
            'operations' => Operation::query()->where('server_id', $server->id)->orderByDesc('id')->limit(15)->get(),
            'foundHere' => array_sum(array_map(fn (array $byServer): int => count($byServer[$server->id] ?? []), Overview::found(collect([$server]))['found'])),
            'keyNames' => AccessKey::query()->pluck('name', 'id'),
            'vitoKeys' => count(VitoKeys::own($server)),
            'working' => $open->isNotEmpty(),
        ]);
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function audit(Request $request, Collection $servers): View
    {
        // What happened on the servers of the person's projects, and what happened to keys, which belong to no server.
        $events = Event::query()
            ->where(fn (Builder $query) => $query->whereIn('project_id', $servers->pluck('project_id')->unique()->all())->orWhereNull('server_id'))
            ->orderByDesc('id')->limit(max(1, (int) config('ssh-access.audit_entries', 300)))->get();

        return $this->page($request, 'audit', ['events' => $events, 'working' => false]);
    }

    public function addKey(Request $request): RedirectResponse
    {
        $this->assertCanAddKeys($request);

        return $this->attempt($request, function () use ($request): string {
            $key = $this->manager->addKey($request->user(), self::text($request, 'name'), self::text($request, 'public_key'));

            return "\"{$key->name}\" was added ({$key->fingerprint}). It has no access anywhere yet.";
        });
    }

    public function deleteKey(Request $request, int $key): RedirectResponse
    {
        $this->assertCanAddKeys($request);
        $key = AccessKey::query()->findOrFail($key);

        return $this->attempt($request, function () use ($request, $key): string {
            $this->manager->deleteKey($request->user(), $key);

            return "\"{$key->name}\" was deleted.";
        });
    }

    /**
     * Revoke every grant of a key on the servers the person may manage.
     */
    public function revokeAll(Request $request, int $key): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $key = AccessKey::query()->findOrFail($key);
        $servers = $this->servers($request)->filter(fn (Server $server): bool => $this->canManage($request, $server))->keyBy('id');
        $started = 0;
        $skipped = 0;

        foreach ($key->grants()->with('key', 'server')->get() as $grant) {
            if (! $servers->has($grant->server_id)) {
                $skipped++;

                continue;
            }

            try {
                $this->manager->revoke($request->user(), $grant);
                $started++;
            } catch (Refused) {
                // Already being revoked.
            }
        }

        return $this->back($request, "Revoking {$started} ".Str::plural('grant', $started)." of \"{$key->name}\"."
            .($skipped > 0 ? " {$skipped} on servers you cannot manage ".($skipped === 1 ? 'was' : 'were').' left as '.($skipped === 1 ? 'it is' : 'they are').'.' : ''));
    }

    public function grant(Request $request, int $server): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);
        $key = AccessKey::query()->findOrFail($request->integer('key_id'));

        return $this->attempt($request, function () use ($request, $server, $key): string {
            $user = self::text($request, 'user');
            $this->manager->grant($request->user(), $key, $server, $user);

            return "\"{$key->name}\" is on its way to {$user} on {$server->name}. This page refreshes until the server confirmed it.";
        });
    }

    /**
     * Take one key over as grants wherever the last inspections found it without one.
     */
    public function adoptKey(Request $request, int $key): RedirectResponse
    {
        return $this->adoptAll($request, null, $key);
    }

    /**
     * Grant from the block of a key, where the server is chosen in the form. The form sends the server and the
     * Linux user as two fields, or, where the page's script did not run, as one field "server:user" of a list
     * that only holds the users of each server. Either way the pair is checked like any other grant.
     */
    public function grantTo(Request $request, int $key): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $key = AccessKey::query()->findOrFail($key);
        [$serverId, $user] = [self::text($request, 'server_id'), self::text($request, 'user')];

        if (preg_match('/^(\d+):(.+)$/D', self::text($request, 'target'), $match) === 1 && $serverId === '') {
            [$serverId, $user] = [$match[1], $match[2]];
        }

        if (preg_match('/^\d+$/D', $serverId) !== 1) {
            return $this->back($request, 'Choose a server and a Linux user to grant access to.', 'error');
        }

        $server = $this->manageableServer($request, (int) $serverId);

        return $this->attempt($request, function () use ($request, $server, $key, $user): string {
            $this->manager->grant($request->user(), $key, $server, $user);

            return "\"{$key->name}\" is on its way to {$user} on {$server->name}. This page refreshes until the server confirmed it.";
        });
    }

    public function revoke(Request $request, int $grant): RedirectResponse
    {
        $grant = $this->manageableGrant($request, $grant);

        return $this->attempt($request, function () use ($request, $grant): string {
            $this->manager->revoke($request->user(), $grant);

            return "\"{$grant->key?->name}\" is being taken out of {$grant->linux_user} on {$grant->server?->name}. This page refreshes until the server confirmed it.";
        });
    }

    /**
     * Send the key of a grant to the server again: after it failed, or to have it confirmed.
     */
    public function retry(Request $request, int $grant): RedirectResponse
    {
        $grant = $this->manageableGrant($request, $grant);
        abort_if($grant->key === null || $grant->server === null, 404);

        return $this->attempt($request, function () use ($request, $grant): string {
            $this->manager->grant($request->user(), $grant->key, $grant->server, $grant->linux_user);

            return "\"{$grant->key->name}\" is on its way to {$grant->linux_user} on {$grant->server->name} again.";
        });
    }

    public function inspect(Request $request, int $server): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);
        $this->manager->inspect($request->user(), $server);

        return $this->back($request, "Reading the accounts of {$server->name}. This page refreshes until that is done.");
    }

    /**
     * Have every server looked at that the person may manage.
     */
    public function inspectAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $servers = $this->servers($request);
        $manageable = $servers->filter(fn (Server $server): bool => $this->canManage($request, $server));
        $manageable->each(fn (Server $server) => $this->manager->inspect($request->user(), $server));
        $left = $servers->count() - $manageable->count();

        return $this->back($request, "Reading the accounts of {$manageable->count()} ".Str::plural('server', $manageable->count()).'. This page refreshes until that is done.'
            .($left > 0 ? " {$left} ".($left === 1 ? 'is' : 'are').' not ready and '.($left === 1 ? 'was' : 'were').' left out.' : ''));
    }

    /**
     * Take everything over as grants that the last inspections found without one: on one server, or on all the
     * person may manage, and for one key or for all.
     */
    public function adoptAll(Request $request, ?int $server = null, ?int $key = null): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $only = $key === null ? null : AccessKey::query()->findOrFail($key);

        $servers = $server === null
            ? $this->servers($request)->filter(fn (Server $server): bool => $this->canManage($request, $server))
            : collect([$this->manageableServer($request, $server)]);
        $adopted = $servers->sum(fn (Server $server): int => $this->manager->adoptFound($request->user(), $server, $only));

        return $this->back($request, $adopted === 0
            ? 'There was nothing to take over.'
            : "{$adopted} ".Str::plural('key', $adopted).' in accounts '.($adopted === 1 ? 'is' : 'are').' taken over as '.Str::plural('grant', $adopted).'. Nothing changes on the servers; they only confirm the keys.');
    }

    public function adopt(Request $request, int $server): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);
        $key = AccessKey::query()->findOrFail($request->integer('key_id'));

        return $this->attempt($request, function () use ($request, $server, $key): string {
            $user = self::text($request, 'user');
            $this->manager->grant($request->user(), $key, $server, $user, adopt: true);

            return "\"{$key->name}\" in {$user} is taken over as a grant. Nothing changes on the server; it only confirms the key.";
        });
    }

    public function remove(Request $request, int $server): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);
        $key = AccessKey::query()->findOrFail($request->integer('key_id'));

        return $this->attempt($request, function () use ($request, $server, $key): string {
            $user = self::text($request, 'user');
            $this->manager->remove($request->user(), $key, $server, $user);

            return "\"{$key->name}\" is being taken out of {$user} on {$server->name}.";
        });
    }

    public function name(Request $request, int $server): RedirectResponse
    {
        $server = $this->manageableServer($request, $server);

        return $this->attempt($request, function () use ($request, $server): string {
            $key = $this->manager->nameFound($request->user(), $server, self::text($request, 'user'), self::text($request, 'fingerprint'), self::text($request, 'name'));

            return "The key is now known as \"{$key->name}\". It can be taken over as a grant or removed.";
        });
    }

    /**
     * The number for the entry in Vito's navigation: grants that need a look.
     */
    public function summary(Request $request): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $grants = Grant::query()->whereIn('server_id', $this->servers($request)->pluck('id')->all())->get();

        return response()->json([
            'grants' => $grants->count(),
            'failed' => $grants->filter(fn (Grant $grant): bool => $grant->status === Grant::FAILED || ($grant->status === Grant::REMOVING && $grant->last_error !== null))->count(),
        ]);
    }

    public function asset(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function page(Request $request, string $view, array $data): View
    {
        $views = dirname(__DIR__, 2).'/resources/views';
        $embed = $request->boolean('embed');
        // What every address of the page carries on: the frame it runs in.
        // And what was typed into the filter, so an action comes back to the same blocks.
        $keep = array_filter(['embed' => $embed ? 1 : null, 'q' => trim(self::text($request, 'q')) ?: null]);

        return view()->file("{$views}/{$view}.blade.php", [
            ...$data,
            'embed' => $embed,
            'keep' => $keep,
            'canAddKeys' => $this->canAddKeys($request),
            // The parts every view shares are read from their files as well. Views are not looked up by the name of
            // the plugin: Vito only knows that name once it has started the plugin itself.
            'notices' => view()->file("{$views}/notices.blade.php", ['working' => (bool) ($data['working'] ?? false)])->render(),
            'scripts' => view()->file("{$views}/scripts.blade.php", ['embed' => $embed])->render(),
            'head' => view()->file("{$views}/head.blade.php", [
                'embed' => $embed,
                'refresh' => (bool) ($data['working'] ?? false),
                'title' => match ($view) {
                    'server' => 'SSH access to '.$data['server']->name,
                    'audit' => 'SSH Access: audit trail',
                    default => 'SSH Access',
                },
            ])->render(),
        ]);
    }

    /**
     * Do what was asked and come back with what happened, or with the reason it was refused.
     *
     * @param  callable(): string  $do
     */
    private function attempt(Request $request, callable $do): RedirectResponse
    {
        try {
            return $this->back($request, $do());
        } catch (Refused $refused) {
            return $this->back($request, $refused->getMessage(), 'error');
        }
    }

    private function back(Request $request, string $message, string $kind = 'status'): RedirectResponse
    {
        return redirect()->to(Urls::index($request->only('embed', 'server', 'view', 'q')))->with("ssh-access.{$kind}", $message);
    }

    private function canManage(Request $request, Server $server): bool
    {
        return (bool) $request->user()?->can('manage', $server);
    }

    /**
     * Keys belong to the whole instance, not to a project. Who runs at least one project's servers can add them.
     */
    private function canAddKeys(Request $request): bool
    {
        return $this->servers($request)->isNotEmpty()
            || $request->user()->allProjects()->get()->contains(fn ($project): bool => (bool) $request->user()->can('update', $project));
    }

    private function assertCanAddKeys(Request $request): void
    {
        app(SchemaManager::class)->ensureInstalled();

        abort_unless($this->canAddKeys($request), 403);
    }

    private function manageableServer(Request $request, int $id): Server
    {
        app(SchemaManager::class)->ensureInstalled();

        $server = $this->servers($request)->firstWhere('id', $id);

        abort_if($server === null, 404);
        // Changing who can log in takes what Vito asks for managing the server.
        abort_unless($this->canManage($request, $server), 403);

        return $server;
    }

    private function manageableGrant(Request $request, int $id): Grant
    {
        app(SchemaManager::class)->ensureInstalled();

        $grant = Grant::query()->with('key', 'server')->findOrFail($id);
        $this->manageableServer($request, $grant->server_id);

        return $grant;
    }

    /**
     * The servers whose access the person may see: those of the projects they are owner or admin of. Who can log
     * in to a server as whom is not for everybody who may look at the project.
     *
     * @return Collection<int, Server>
     */
    private function servers(Request $request): Collection
    {
        // Kept with the request, not with the controller: where Vito runs as a long-lived process, the controller
        // outlives the request and would answer the next person with this one's servers.
        if (! $request->attributes->has('ssh-access.servers')) {
            $request->attributes->set('ssh-access.servers', $request->user()->allServers()->with('project')->orderBy('name')->get()
                ->filter(fn (Server $server): bool => (bool) $request->user()->can('update', $server))->values());
        }

        return $request->attributes->get('ssh-access.servers');
    }

    /**
     * A field of the request as text. Anything else that was sent under the name, a list for example, is no text.
     */
    private static function text(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
