<?php

use App\Enums\ServerStatus;
use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Jobs\RunOperationJob;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->remote = new SshaLocalRunner(sshaTemporaryDirectory());
    app()->instance(Runner::class, $this->remote);
    Sanctum::actingAs($this->user, ['read', 'write']);

    $this->server->update(['name' => 'web-one']);
    $this->site->update(['user' => 'shop']);
    $this->project = "/api/projects/{$this->server->project_id}/ssh-access";
    $this->base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/ssh-access";
});

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('keys are added, listed with their grants and deleted over the api', function (): void {
    $id = $this->postJson("{$this->project}/keys", ['name' => 'alice', 'public_key' => sshaKey('alice', 'alice@laptop')])
        ->assertCreated()
        ->assertJsonPath('name', 'alice')
        ->assertJsonPath('type', 'ssh-ed25519')
        ->assertJsonPath('comment', 'alice@laptop')
        ->assertJsonPath('public_key', sshaKey('alice', 'alice@laptop'))
        ->assertJsonPath('created_by', $this->user->id)
        ->json('id');

    $this->postJson("{$this->base}/grants", ['key_id' => $id, 'user' => 'shop'])->assertStatus(202);
    $this->postJson("{$this->base}/grants", ['key_id' => $id, 'user' => 'root'])->assertStatus(202);

    $this->getJson("{$this->project}/keys")
        ->assertOk()
        ->assertJsonCount(1, 'keys')
        ->assertJsonPath('keys.0.fingerprint', AccessKey::query()->firstOrFail()->fingerprint)
        ->assertJsonCount(2, 'keys.0.grants')
        ->assertJsonPath('keys.0.grants.0.user', 'root')
        ->assertJsonPath('keys.0.grants.0.status', 'active')
        ->assertJsonPath('keys.0.grants.1.user', 'shop')
        ->assertJsonPath('keys.0.grants.1.server_id', $this->server->id)
        ->assertJsonPath('keys.0.grants_elsewhere', 0);

    $this->deleteJson("{$this->project}/keys/{$id}")->assertStatus(409);

    foreach (Grant::query()->pluck('id') as $grant) {
        $this->deleteJson("{$this->base}/grants/{$grant}")->assertStatus(202);
    }

    $this->deleteJson("{$this->project}/keys/{$id}")->assertNoContent();
    $this->getJson("{$this->project}/keys")->assertOk()->assertJsonCount(0, 'keys');

    $this->getJson("{$this->project}/events")
        ->assertOk()
        ->assertJsonPath('events.0.action', 'key.deleted')
        ->assertJsonPath('events.0.by', $this->user->name)
        ->assertJsonPath('events.0.key_name', 'alice')
        ->assertJsonCount(10, 'events');
});

test('a hostile key or user name is refused over the api and nothing reaches a server', function (): void {
    $this->postJson("{$this->project}/keys", ['name' => 'mallory', 'public_key' => 'ssh-ed25519 '.sshaMaterial('mallory').' `reboot`'])->assertStatus(422);
    $this->postJson("{$this->project}/keys", ['name' => 'mallory', 'public_key' => sshaKey('mallory')."\n".sshaKey('second')])->assertStatus(422);
    $this->postJson("{$this->project}/keys", ['name' => 'mallory', 'public_key' => 'from="*" '.sshaKey('mallory')])->assertStatus(422);
    $this->postJson("{$this->project}/keys", ['name' => 'mallory'])->assertStatus(422);
    $this->postJson("{$this->project}/keys", ['name' => 'mallory', 'public_key' => ['an', 'array']])->assertStatus(422);

    $id = $this->postJson("{$this->project}/keys", ['name' => 'alice', 'public_key' => sshaKey('alice')])->assertCreated()->json('id');
    $this->postJson("{$this->project}/keys", ['name' => 'alice again', 'public_key' => sshaKey('alice', 'again')])->assertStatus(409);

    foreach (['root; reboot', '$(reboot)', 'postgres', "shop\nroot", '', '../root'] as $user) {
        $this->postJson("{$this->base}/grants", ['key_id' => $id, 'user' => $user])->assertStatus(422);
    }

    $this->postJson("{$this->base}/grants", ['key_id' => 999999, 'user' => 'shop'])->assertNotFound();

    expect(Grant::query()->count())->toBe(0)->and($this->remote->calls)->toBe([]);
});

test('a grant is asked for, followed and revoked over the api', function (): void {
    Queue::fake();
    $key = app(Manager::class)->addKey($this->user, 'alice', sshaKey('alice'));

    $response = $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'shop'])
        ->assertStatus(202)
        ->assertJsonPath('grant.status', 'pending')
        ->assertJsonPath('grant.user', 'shop')
        ->assertJsonPath('grant.key_name', 'alice')
        ->assertJsonPath('operation.type', 'grant')
        ->assertJsonPath('operation.status', 'queued');
    $grant = $response->json('grant.id');
    $operation = $response->json('operation.id');

    Queue::assertPushed(RunOperationJob::class, fn (RunOperationJob $job): bool => $job->operationId === $operation);

    // The same again while it waits.
    $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'shop'])->assertStatus(409);
    $this->getJson("{$this->base}/operations/{$operation}")->assertOk()->assertJsonPath('status', 'queued');

    app()->call([new RunOperationJob($operation), 'handle']);

    $this->getJson("{$this->base}/operations/{$operation}")->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('result', 'The key was added to the account.');
    $this->getJson($this->base)
        ->assertOk()
        ->assertJsonPath('server', $this->server->id)
        ->assertJsonPath('users', ['root', 'vito', 'shop'])
        ->assertJsonCount(1, 'grants')
        ->assertJsonPath('grants.0.status', 'active')
        ->assertJsonPath('grants.0.operation', null)
        ->assertJsonPath('inspected_at', null);

    $revoke = $this->deleteJson("{$this->base}/grants/{$grant}")
        ->assertStatus(202)
        ->assertJsonPath('grant.status', 'removing')
        ->assertJsonPath('operation.type', 'revoke')
        ->json('operation.id');

    $this->deleteJson("{$this->base}/grants/{$grant}")->assertStatus(409);
    $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'shop'])->assertStatus(409);

    app()->call([new RunOperationJob($revoke), 'handle']);

    $this->getJson($this->base)->assertOk()->assertJsonCount(0, 'grants');
    $this->deleteJson("{$this->base}/grants/{$grant}")->assertNotFound();
    $this->getJson("{$this->base}/operations/999999")->assertNotFound();

    expect($this->remote->content($this->server, 'shop'))->toBe('');
});

test('an inspection is started and read over the api, and a leftover is taken over, removed or named', function (): void {
    $alice = app(Manager::class)->addKey($this->user, 'alice', sshaKey('alice'));
    $vitoKey = $this->server->sshKey()['public_key'];
    $this->remote->put($this->server, 'root', $vitoKey."\n".sshaKey('alice', 'left by hand')."\n");
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n".'no-pty '.sshaKey('stranger', 'who')."\n");

    $this->getJson("{$this->base}/inspection")->assertOk()->assertJsonPath('inspected_at', null)->assertJsonPath('accounts', []);
    $this->postJson("{$this->base}/inspect")->assertStatus(202)->assertJsonPath('operation.type', 'inspect');

    $inspection = $this->getJson("{$this->base}/inspection")
        ->assertOk()
        ->assertJsonPath('stale', false)
        ->assertJsonPath('accounts.0.user', 'root')
        ->assertJsonPath('accounts.0.state', 'read')
        ->assertJsonPath('accounts.0.keys.0.kind', 'vito')
        ->assertJsonPath('accounts.0.keys.0.key_id', null)
        ->assertJsonPath('accounts.0.keys.1.kind', 'leftover')
        ->assertJsonPath('accounts.0.keys.1.key_id', $alice->id)
        ->assertJsonPath('accounts.0.keys.1.key_name', 'alice')
        ->assertJsonPath('accounts.0.keys.1.comment', 'left by hand')
        ->assertJsonPath('accounts.1.user', 'vito')
        ->assertJsonPath('accounts.1.state', 'missing')
        ->assertJsonPath('accounts.2.keys.1.kind', 'unknown')
        ->assertJsonPath('accounts.2.keys.1.options', 'no-pty')
        ->assertJsonPath('accounts.2.keys.1.key_id', null);

    // Key material is not part of what an inspection tells.
    expect($inspection->getContent())->not->toContain(sshaMaterial('stranger'))->not->toContain(explode(' ', $vitoKey)[1]);

    $this->postJson("{$this->base}/inspection/adopt", ['key_id' => $alice->id, 'user' => 'root'])->assertStatus(202)->assertJsonPath('grant.status', 'active');
    $this->postJson("{$this->base}/inspection/remove", ['key_id' => $alice->id, 'user' => 'shop'])->assertStatus(202)->assertJsonPath('operation.type', 'remove');
    $this->postJson("{$this->base}/inspection/remove", ['key_id' => $alice->id, 'user' => 'root'])->assertStatus(409);

    $carol = $this->postJson("{$this->base}/inspection/name", ['user' => 'shop', 'fingerprint' => $inspection->json('accounts.2.keys.1.fingerprint'), 'name' => 'carol'])
        ->assertCreated()->assertJsonPath('name', 'carol')->json('id');
    $this->postJson("{$this->base}/inspection/name", ['user' => 'root', 'fingerprint' => $inspection->json('accounts.0.keys.0.fingerprint'), 'name' => 'mine now'])->assertStatus(422);

    $this->getJson("{$this->base}/inspection")
        ->assertOk()
        ->assertJsonPath('stale', true)
        ->assertJsonPath('accounts.0.keys.1.kind', 'granted')
        ->assertJsonCount(1, 'accounts.2.keys')
        ->assertJsonPath('accounts.2.keys.0.kind', 'leftover')
        ->assertJsonPath('accounts.2.keys.0.key_id', $carol);

    expect($this->remote->content($this->server, 'root'))->toBe($vitoKey."\n".sshaKey('alice', 'left by hand')."\n")
        ->and($this->remote->content($this->server, 'shop'))->toBe('no-pty '.sshaKey('stranger', 'who')."\n");
});

test('the api takes a token that may write for changes, and write access to the project for everything', function (): void {
    $key = app(Manager::class)->addKey($this->user, 'alice', sshaKey('alice'));
    app(Manager::class)->grant($this->user, $key, $this->server, 'shop');
    $grant = Grant::query()->firstOrFail();

    // A token that may only read.
    Sanctum::actingAs($this->user, ['read']);
    $this->getJson("{$this->project}/keys")->assertOk();
    $this->getJson($this->base)->assertOk();
    $this->getJson("{$this->base}/inspection")->assertOk();
    $this->postJson("{$this->project}/keys", ['name' => 'bob', 'public_key' => sshaKey('bob')])->assertForbidden();
    $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'root'])->assertForbidden();
    $this->deleteJson("{$this->base}/grants/{$grant->id}")->assertForbidden();
    $this->postJson("{$this->base}/inspect")->assertForbidden();
    $this->postJson("{$this->base}/inspection/remove", ['key_id' => $key->id, 'user' => 'shop'])->assertForbidden();

    // A member of the project who may look at it but not run its servers sees none of this.
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    Sanctum::actingAs($member, ['read', 'write']);
    $this->getJson("{$this->project}/keys")->assertForbidden();
    $this->getJson("{$this->project}/events")->assertForbidden();
    $this->getJson($this->base)->assertForbidden();
    $this->getJson("{$this->base}/inspection")->assertForbidden();
    $this->postJson("{$this->project}/keys", ['name' => 'bob', 'public_key' => sshaKey('bob')])->assertForbidden();
    $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'root'])->assertForbidden();
    $this->deleteJson("{$this->base}/grants/{$grant->id}")->assertForbidden();
    $this->postJson("{$this->base}/inspect")->assertForbidden();

    // Somebody who is no member of the project at all.
    Sanctum::actingAs(User::factory()->create(), ['read', 'write']);
    $this->getJson($this->base)->assertForbidden();
    $this->deleteJson("{$this->base}/grants/{$grant->id}")->assertForbidden();

    expect(Grant::query()->count())->toBe(1)->and($grant->refresh()->status)->toBe(Grant::ACTIVE)
        ->and(AccessKey::query()->count())->toBe(1);
});

test('a server is only reached through its own project, and a grant only through its own server', function (): void {
    $key = app(Manager::class)->addKey($this->user, 'alice', sshaKey('alice'));

    // A server of a project the user has nothing to do with, asked for through the user's own project.
    $stranger = User::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => Project::factory()->create()->id]);
    $this->getJson("/api/projects/{$this->server->project_id}/servers/{$foreign->id}/ssh-access")->assertNotFound();
    $this->postJson("/api/projects/{$this->server->project_id}/servers/{$foreign->id}/ssh-access/grants", ['key_id' => $key->id, 'user' => 'root'])->assertNotFound();
    $this->getJson("/api/projects/{$foreign->project_id}/servers/{$foreign->id}/ssh-access")->assertForbidden();

    // A grant of another server of the same project.
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id]);
    app(Manager::class)->grant($this->user, $key, $second, 'root');
    $grant = Grant::query()->firstOrFail();
    $this->deleteJson("{$this->base}/grants/{$grant->id}")->assertNotFound();

    expect($grant->refresh()->status)->toBe(Grant::ACTIVE);

    // The grants on servers of other projects are counted, not shown.
    app(Manager::class)->grant($stranger, $key, $foreign, 'root');
    $this->getJson("{$this->project}/keys")->assertOk()->assertJsonCount(1, 'keys.0.grants')->assertJsonPath('keys.0.grants_elsewhere', 1);
    $this->deleteJson("{$this->base}/grants/".Grant::query()->where('server_id', $foreign->id)->value('id'))->assertNotFound();
});

test('nothing is changed on a server that is not ready, but its grants can be read', function (): void {
    $key = app(Manager::class)->addKey($this->user, 'alice', sshaKey('alice'));
    app(Manager::class)->grant($this->user, $key, $this->server, 'shop');
    $this->server->update(['status' => ServerStatus::INSTALLING]);

    $this->getJson($this->base)->assertOk()->assertJsonCount(1, 'grants');
    $this->postJson("{$this->base}/grants", ['key_id' => $key->id, 'user' => 'root'])->assertForbidden();
    $this->postJson("{$this->base}/inspect")->assertForbidden();

    expect(Operation::query()->count())->toBe(1);
});
