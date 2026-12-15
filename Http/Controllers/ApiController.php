<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Refused;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the page does, for programs, with an API key of Vito.
 *
 * Who can log in to a server as whom is for the people who run it: everything here, reading included, takes
 * write access to the project (owner or admin), and changing something on a server takes what Vito asks for
 * managing that server.
 */
class ApiController extends Controller
{
    public function __construct(private readonly Manager $manager) {}

    /**
     * The keys, each with its grants on the servers of this project.
     */
    public function keys(Project $project): JsonResponse
    {
        $this->project($project);
        $this->manager->forgetDeletedServers();

        $servers = $project->servers()->pluck('id')->all();
        $grants = Overview::grants($servers);
        $elsewhere = Grant::query()->whereNotIn('server_id', $servers)->selectRaw('key_id, count(*) as number')->groupBy('key_id')->pluck('number', 'key_id');

        return response()->json(['keys' => AccessKey::query()->orderBy('name')->get()->map(fn (AccessKey $key): array => [
            ...self::keyData($key),
            'grants' => array_map(fn (Grant $grant): array => $this->grantData($grant, $key), array_merge(...array_values($grants[$key->id] ?? []))),
            // On servers of other projects. A key can only be deleted when it has no grants anywhere.
            'grants_elsewhere' => (int) ($elsewhere[$key->id] ?? 0),
        ])->all()]);
    }

    public function addKey(Request $request, Project $project): JsonResponse
    {
        $this->project($project);

        $key = $this->attempt(fn (): AccessKey => $this->manager->addKey($request->user(), self::text($request, 'name'), self::text($request, 'public_key')));

        return response()->json([...self::keyData($key), 'grants' => [], 'grants_elsewhere' => 0], 201);
    }

    public function deleteKey(Request $request, Project $project, int $key): JsonResponse
    {
        $this->project($project);

        $key = AccessKey::query()->findOrFail($key);
        $this->manager->forgetDeletedServers();
        $this->attempt(fn () => $this->manager->deleteKey($request->user(), $key));

        return response()->json(null, 204);
    }

    /**
     * The audit trail of the project's servers, and of the keys, newest first.
     */
    public function events(Project $project): JsonResponse
    {
        $this->project($project);

        $events = Event::query()->where(fn (Builder $query) => $query->where('project_id', $project->id)->orWhereNull('server_id'))
            ->orderByDesc('id')->limit(max(1, (int) config('ssh-access.audit_entries', 300)))->get();

        return response()->json(['events' => $events->map(self::eventData(...))->all()]);
    }

    /**
     * The accounts of a server Vito knows, and the grants on it.
     */
    public function server(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);

        return response()->json([
            'server' => $server->id,
            'users' => $server->getSshUsers(),
            'grants' => Grant::query()->where('server_id', $server->id)->with('key')->orderBy('linux_user')->get()
                ->map(fn (Grant $grant): array => $this->grantData($grant, $grant->key))->all(),
            'inspected_at' => Inspection::query()->where('server_id', $server->id)->first()?->inspected_at?->toIso8601String(),
        ]);
    }

    /**
     * Let a key log in as a Linux user of the server. Answers at once; the grant is "pending" until the server
     * confirmed the key, which `GET operations/{id}` and `GET /` tell.
     */
    public function grant(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        $key = AccessKey::query()->findOrFail($request->integer('key_id'));
        $operation = $this->attempt(fn (): Operation => $this->manager->grant($request->user(), $key, $server, self::text($request, 'user')));

        return response()->json(['grant' => $this->grantData(Grant::query()->findOrFail($operation->grant_id), $key), 'operation' => self::operationData($operation->refresh())], 202);
    }

    public function revoke(Request $request, Project $project, Server $server, int $grant): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        $grant = Grant::query()->where('server_id', $server->id)->with('key', 'server')->findOrFail($grant);
        $operation = $this->attempt(fn (): Operation => $this->manager->revoke($request->user(), $grant));

        // With a queue that works at once the grant may be gone by now.
        $left = Grant::query()->find($grant->id);

        return response()->json(['grant' => $left === null ? null : $this->grantData($left, $grant->key), 'operation' => self::operationData($operation->refresh())], 202);
    }

    public function operation(Project $project, Server $server, int $operation): JsonResponse
    {
        $this->prepare($project, $server);

        return response()->json(self::operationData(Operation::query()->where('server_id', $server->id)->findOrFail($operation)));
    }

    /**
     * Have the authorized_keys of every account of the server read. Answers at once; `GET inspection` has the result.
     */
    public function inspect(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        return response()->json(['operation' => self::operationData($this->manager->inspect($request->user(), $server)->refresh())], 202);
    }

    /**
     * What the last inspection found, account by account. Each key is "granted", "leftover" (known here by name,
     * no grant for this account), "unknown", or "vito": the key Vito itself logs in with, which nothing here touches.
     */
    public function inspection(Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server);

        $inspection = Inspection::query()->where('server_id', $server->id)->first();

        return response()->json([
            'server' => $server->id,
            'inspected_at' => $inspection?->inspected_at?->toIso8601String(),
            'stale' => Overview::inspectionIsStale($server, $inspection),
            'accounts' => array_map(fn (array $account): array => [
                'user' => $account['user'],
                'state' => $account['state'],
                'error' => $account['error'],
                'keys' => array_map(fn (array $key): array => [
                    'kind' => $key['kind'],
                    'type' => $key['type'],
                    'fingerprint' => $key['fingerprint'],
                    'comment' => $key['comment'],
                    'options' => $key['options'],
                    'key_id' => $key['key']?->id,
                    'key_name' => $key['key']?->name,
                    'grant_id' => $key['grant']?->id,
                    'vito_name' => $key['vito_name'],
                ], $account['keys']),
                // Grants whose key was not in the account.
                'missing_grants' => array_map(fn (Grant $grant): int => $grant->id, $account['missing']),
            ], Overview::inspection($server, $inspection)),
        ]);
    }

    /**
     * Take a leftover over as a grant: a key the inspection found in an account that has no grant for it.
     */
    public function adopt(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        $key = AccessKey::query()->findOrFail($request->integer('key_id'));
        $operation = $this->attempt(fn (): Operation => $this->manager->grant($request->user(), $key, $server, self::text($request, 'user'), adopt: true));

        return response()->json(['grant' => $this->grantData(Grant::query()->findOrFail($operation->grant_id), $key), 'operation' => self::operationData($operation->refresh())], 202);
    }

    /**
     * Take a leftover out of the account.
     */
    public function remove(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        $key = AccessKey::query()->findOrFail($request->integer('key_id'));
        $operation = $this->attempt(fn (): Operation => $this->manager->remove($request->user(), $key, $server, self::text($request, 'user')));

        return response()->json(['operation' => self::operationData($operation->refresh())], 202);
    }

    /**
     * Give an unknown key that the inspection found a name, which makes it a leftover.
     */
    public function name(Request $request, Project $project, Server $server): JsonResponse
    {
        $this->prepare($project, $server, manage: true);

        $key = $this->attempt(fn (): AccessKey => $this->manager->nameFound($request->user(), $server, self::text($request, 'user'), self::text($request, 'fingerprint'), self::text($request, 'name')));

        return response()->json(self::keyData($key), 201);
    }

    /**
     * @return array<string, mixed>
     */
    public static function keyData(AccessKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'type' => $key->type,
            'fingerprint' => $key->fingerprint,
            'comment' => $key->comment,
            'public_key' => rtrim("{$key->type} {$key->material} {$key->comment}"),
            'created_by' => $key->created_by,
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function grantData(Grant $grant, ?AccessKey $key): array
    {
        $operation = $this->manager->openOperation($grant);

        return [
            'id' => $grant->id,
            'key_id' => $grant->key_id,
            'key_name' => $key?->name,
            'fingerprint' => $key?->fingerprint,
            'server_id' => $grant->server_id,
            'user' => $grant->linux_user,
            // pending, active, failed or removing. Only "active" was confirmed by the server; with "removing"
            // the key has to be taken for still being able to log in.
            'status' => $grant->status,
            'last_error' => $grant->last_error,
            'confirmed_at' => $grant->confirmed_at?->toIso8601String(),
            'created_at' => $grant->created_at?->toIso8601String(),
            'operation' => $operation === null ? null : self::operationData($operation),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function operationData(Operation $operation): array
    {
        return [
            'id' => $operation->id,
            'type' => $operation->type,
            'server_id' => $operation->server_id,
            'grant_id' => $operation->grant_id,
            'key_id' => $operation->key_id,
            'user' => $operation->linux_user,
            'status' => $operation->shownStatus(),
            'result' => $operation->result,
            'started_at' => $operation->started_at?->toIso8601String(),
            'finished_at' => $operation->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function eventData(Event $event): array
    {
        return [
            'id' => $event->id,
            'at' => $event->created_at?->toIso8601String(),
            'action' => $event->action,
            'by' => $event->user_name,
            'by_id' => $event->user_id,
            'key_id' => $event->key_id,
            'key_name' => $event->key_name,
            'fingerprint' => $event->fingerprint,
            'server_id' => $event->server_id,
            'server_name' => $event->server_name,
            'user' => $event->linux_user,
            'detail' => $event->detail,
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    private function attempt(callable $do): mixed
    {
        try {
            return $do();
        } catch (Refused $refused) {
            abort($refused->status, $refused->getMessage());
        }
    }

    private function project(Project $project): void
    {
        app(SchemaManager::class)->ensureInstalled();

        $this->authorize('update', $project);
    }

    private function prepare(Project $project, Server $server, bool $manage = false): void
    {
        abort_unless($project->id === $server->project_id, 404, 'Server not found in project');

        app(SchemaManager::class)->ensureInstalled();

        $this->authorize($manage ? 'manage' : 'update', [$server]);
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
