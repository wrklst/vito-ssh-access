<?php

use App\Enums\ServerStatus;
use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Refused;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\VitoSync;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Jobs\RunOperationJob;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Operator;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../fixtures.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();

    $this->remote = new SshaLocalRunner(sshaTemporaryDirectory());
    app()->instance(Runner::class, $this->remote);

    $this->user->update(['name' => 'Olive Owner']);
    $this->server->update(['name' => 'web-one']);
    $this->site->update(['user' => 'shop']);
    $this->manager = app(Manager::class);
    $this->project = "/api/projects/{$this->server->project_id}/ssh-access";
    $this->base = "/api/projects/{$this->server->project_id}/servers/{$this->server->id}/ssh-access";

    // A key on Vito's own SSH Keys page, as Vito stores it.
    $this->inVito = fn (string $name, string $key, ?User $owner = null): SshKey => SshKey::query()->create(['user_id' => ($owner ?? $this->user)->id, 'name' => $name, 'public_key' => $key]);
    // The queue of the tests works at once. Where a test wants to see what waits, it runs the jobs itself.
    $this->work = function (): void {
        foreach (Operation::query()->where('status', Operation::QUEUED)->orderBy('id')->pluck('id') as $id) {
            app()->call([new RunOperationJob($id), 'handle']);
        }
    };
});

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('the keys vito knows are in the list without anybody adding them, with vito\'s name and owner', function (): void {
    $bob = User::factory()->create(['name' => 'Bob Builder']);
    ($this->inVito)('alice laptop', sshaKey('alice', 'alice@laptop'));
    ($this->inVito)('bob', sshaKey('bob')."\n", $bob);
    app(VitoSync::class)->run();

    $keys = AccessKey::query()->orderBy('name')->get();

    expect($keys->pluck('name')->all())->toBe(['alice laptop', 'bob'])
        ->and($keys[0]->material)->toBe(sshaMaterial('alice'))
        ->and($keys[0]->comment)->toBe('alice@laptop')
        ->and($keys[0]->fingerprint)->toBe(PublicKey::parse(sshaKey('alice'))->fingerprint())
        ->and($keys[0]->isInVito())->toBeTrue()
        ->and($keys[0]->vito_owner)->toBe('Olive Owner')
        ->and($keys[0]->origin())->toBe("From Vito's SSH keys of Olive Owner")
        ->and($keys[1]->vito_owner)->toBe('Bob Builder')
        ->and($keys[1]->created_by)->toBe($bob->id)
        // Taking a key over gives it no access anywhere.
        ->and(Grant::query()->count())->toBe(0)
        ->and(Event::query()->where('action', 'key.synced')->count())->toBe(2);

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['alice laptop', "From Vito's SSH keys of Olive Owner", 'bob', "From Vito's SSH keys of Bob Builder"], false);

    Sanctum::actingAs($this->user, ['read']);
    $this->getJson("{$this->project}/keys")
        ->assertOk()
        ->assertJsonCount(2, 'keys')
        ->assertJsonPath('keys.0.name', 'alice laptop')
        ->assertJsonPath('keys.0.in_vito', true)
        ->assertJsonPath('keys.0.vito_name', 'alice laptop')
        ->assertJsonPath('keys.0.vito_owner', 'Olive Owner')
        ->assertJsonPath('keys.0.grants', [])
        ->assertJsonPath('unusable_vito_keys', []);
});

test('a key in vito whose user no longer exists is still taken over', function (): void {
    DB::table('ssh_keys')->insert(['user_id' => 999999, 'name' => 'zoe', 'public_key' => encrypt(sshaKey('zoe'), false), 'created_at' => now(), 'updated_at' => now()]);

    app(VitoSync::class)->run();

    expect(AccessKey::query()->sole()->origin())->toBe("From Vito's SSH keys")
        ->and(AccessKey::query()->sole()->material)->toBe(sshaMaterial('zoe'));
});

test('taking vito\'s keys over again changes nothing, and a key that is added in vito later follows', function (): void {
    ($this->inVito)('alice', sshaKey('alice'));
    Queue::fake();

    $this->get(Urls::index())->assertOk();
    $before = [AccessKey::query()->get()->toArray(), Event::query()->where('action', 'like', 'key.%')->count()];

    $this->travel(5)->minutes();
    app(VitoSync::class)->run();
    $this->get(Urls::index())->assertOk();
    $this->get(Urls::index(['server' => $this->server->id]))->assertOk();

    expect([AccessKey::query()->get()->toArray(), Event::query()->where('action', 'like', 'key.%')->count()])->toBe($before)
        ->and(AccessKey::query()->count())->toBe(1);

    ($this->inVito)('bob', sshaKey('bob'));
    $this->get(Urls::index())->assertOk()->assertSee('bob');

    expect(AccessKey::query()->orderBy('id')->pluck('name')->all())->toBe(['alice', 'bob']);

    // Renamed in Vito, a key that came from there follows.
    SshKey::query()->where('name', 'bob')->firstOrFail()->update(['name' => 'bob (new laptop)']);
    app(VitoSync::class)->run();

    expect(AccessKey::query()->orderBy('id')->pluck('name')->all())->toBe(['alice', 'bob (new laptop)'])
        ->and(AccessKey::query()->count())->toBe(2);
});

test('the same key is one entry: a key that is here already is linked, and two rows of vito with one key are one', function (): void {
    $mine = $this->manager->addKey($this->user, 'alice (ops)', sshaKey('alice', 'added here'));
    $this->manager->grant($this->user, $mine, $this->server, 'shop');

    // The same material under another comment and name, and once more by another user.
    ($this->inVito)('alice in vito', sshaKey('alice', 'another comment'));
    ($this->inVito)('alice again', sshaKey('alice'), User::factory()->create(['name' => 'Second User']));

    $sync = app(VitoSync::class)->run();
    $key = AccessKey::query()->sole();

    expect($key->id)->toBe($mine->id)
        // Its own name and comment stay; what Vito calls it is told beside them.
        ->and($key->name)->toBe('alice (ops)')
        ->and($key->comment)->toBe('added here')
        ->and($key->vito_name)->toBe('alice in vito')
        ->and($key->origin())->toBe('In Vito\'s SSH keys as "alice in vito" of Olive Owner')
        ->and($key->isInVito())->toBeTrue()
        ->and(Grant::query()->sole()->status)->toBe(Grant::ACTIVE)
        ->and($sync->unusable())->toBe([])
        // Nobody can add it a second time by hand either.
        ->and(fn () => $this->manager->addKey($this->user, 'alice once more', sshaKey('alice')))->toThrow(Refused::class);
});

test('a key of vito that cannot be used here is listed with the reason, not dropped and not taken over', function (): void {
    ($this->inVito)('restricted backup', 'command="/usr/bin/rrsync -ro /srv",no-pty '.sshaKey('backup'));
    ($this->inVito)('old dsa', str_replace('ssh-ed25519 ', 'ssh-dss ', sshaKey('old')));
    ($this->inVito)('odd comment', sshaKey('odd').' $(reboot)');
    ($this->inVito)('fine', sshaKey('fine'));
    // A row Vito cannot decrypt, as after a change of the application key.
    DB::table('ssh_keys')->insert(['user_id' => $this->user->id, 'name' => 'unreadable', 'public_key' => 'not-encrypted', 'created_at' => now(), 'updated_at' => now()]);

    $unusable = collect(app(VitoSync::class)->unusable())->keyBy('name');

    expect(AccessKey::query()->pluck('name')->all())->toBe(['fine'])
        ->and($unusable->keys()->all())->toBe(['restricted backup', 'old dsa', 'odd comment', 'unreadable'])
        ->and($unusable['restricted backup']['reason'])->toContain('Options in front of the key are not accepted')
        ->and($unusable['restricted backup']['owner'])->toBe('Olive Owner')
        ->and($unusable['old dsa']['reason'])->toContain('has to start with one of')
        ->and($unusable['odd comment']['reason'])->toContain('comment')
        ->and($unusable['unreadable']['reason'])->toBe('Vito cannot read the key it stored.');

    $this->get(Urls::index())
        ->assertOk()
        ->assertSeeInOrder(['Known to Vito, cannot be used here', 'restricted backup', 'Olive Owner', 'Options in front of the key are not accepted', 'old dsa', 'odd comment', 'unreadable'])
        // Not offered for a grant anywhere.
        ->assertDontSee('for restricted backup');

    Sanctum::actingAs($this->user, ['read']);
    $this->getJson("{$this->project}/keys")
        ->assertOk()
        ->assertJsonCount(1, 'keys')
        ->assertJsonCount(4, 'unusable_vito_keys')
        ->assertJsonPath('unusable_vito_keys.0.name', 'restricted backup')
        ->assertJsonPath('unusable_vito_keys.0.owner', 'Olive Owner');

    expect((string) $this->getJson("{$this->project}/keys")->getContent())->not->toContain(sshaMaterial('backup'));
});

test('deleting a key in vito ends no grant: the entry stays here, and can be deleted here once it has none', function (): void {
    $theirs = ($this->inVito)('alice', sshaKey('alice'));
    app(VitoSync::class)->run();
    $key = AccessKey::query()->sole();
    $this->manager->grant($this->user, $key, $this->server, 'shop');

    // While Vito has it, it would come back, so it is not deleted here.
    $this->manager->revoke($this->user, Grant::query()->sole());
    expect(fn () => $this->manager->deleteKey($this->user, $key))->toThrow(Refused::class);
    $this->get(Urls::index())->assertOk()->assertDontSee('Delete key');

    $this->manager->grant($this->user, $key, $this->server, 'shop');
    $theirs->delete();
    app(VitoSync::class)->run();
    app(VitoSync::class)->run();

    $key->refresh();

    expect($key->isInVito())->toBeFalse()
        ->and($key->origin())->toBe('Was "alice" of Olive Owner in Vito\'s SSH keys and was deleted there')
        ->and(Grant::query()->sole()->status)->toBe(Grant::ACTIVE)
        ->and($this->remote->content($this->server, 'shop'))->toBe(sshaKey('alice')."\n")
        ->and(Event::query()->where('action', 'key.unlinked')->count())->toBe(1);

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['alice', 'deleted there', 'shop', 'Active']);

    $this->manager->revoke($this->user, Grant::query()->sole());
    $this->manager->deleteKey($this->user, $key->refresh());

    // It does not come back: Vito no longer has it.
    app(VitoSync::class)->run();
    expect(AccessKey::query()->count())->toBe(0);
});

test('a login key of vito for a server that is also on vito\'s key page is still never offered on that server', function (): void {
    ($this->inVito)('the panel', $this->server->sshKey()['public_key']);
    $this->remote->put($this->server, 'root', $this->server->sshKey()['public_key']."\n");

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['the panel', 'Not offered on web-one: there it is the key Vito itself logs in with'], false)
        ->assertDontSee('badge warn">There, not granted here', false)
        ->assertDontSee('unknown key');

    $key = AccessKey::query()->sole();

    expect(Overview::found(collect([$this->server])))->toBe(['found' => [], 'unknown' => [$this->server->id => 0]])
        ->and($this->manager->adoptFound($this->user, $this->server))->toBe(0)
        ->and(fn () => $this->manager->grant($this->user, $key, $this->server, 'root', adopt: true))->toThrow(Refused::class)
        ->and(Grant::query()->count())->toBe(0);
});

test('a server that was never inspected gets one inspection queued when the page is opened, once, and the page does not wait for it', function (): void {
    Queue::fake();
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    $notReady = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-new', 'status' => ServerStatus::INSTALLING]);

    $this->get(Urls::index())
        ->assertOk()
        ->assertSeeInOrder(['web-new', 'Not inspected yet', 'web-one', 'Inspection waits for its turn', 'web-two', 'Inspection waits for its turn'])
        ->assertSee('http-equiv="refresh"', false);

    // Queued, not run: nothing was asked of a server while the page was made.
    Queue::assertPushed(RunOperationJob::class, 2);
    expect($this->remote->calls)->toBe([])
        ->and(Operation::query()->orderBy('server_id')->get()->map(fn (Operation $operation): array => [$operation->server_id, $operation->type, $operation->status, $operation->user_id])->all())
        ->toBe([[$this->server->id, Operation::INSPECT, Operation::QUEUED, null], [$second->id, Operation::INSPECT, Operation::QUEUED, null]]);

    // Opened again, and over the API: nothing more.
    $this->get(Urls::index())->assertOk();
    $this->get(Urls::index(['view' => 'audit']))->assertOk();
    Queue::assertPushed(RunOperationJob::class, 2);

    ($this->work)();

    $this->get(Urls::index())->assertOk()->assertSee('Inspected')->assertDontSee('Inspection waits')->assertDontSee('http-equiv="refresh"', false);
    Queue::assertPushed(RunOperationJob::class, 2);
    expect(Inspection::query()->count())->toBe(2)->and(Operation::query()->where('server_id', $notReady->id)->count())->toBe(0);
});

test('a first inspection that failed is shown with its reason and is not tried again with every opening of the page', function (): void {
    $this->remote->unreachable = true;

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['web-one', 'Inspection failed', 'Not inspected yet', 'None of the 3 accounts could be read'])->assertDontSee('http-equiv="refresh"', false);
    $this->get(Urls::index())->assertOk();

    expect(Operation::query()->count())->toBe(1)
        ->and(Overview::inspectionStates(collect([$this->server]))[$this->server->id]['state'])->toBe(Overview::INSPECTION_FAILED);

    Sanctum::actingAs($this->user, ['read', 'write']);
    $this->getJson("{$this->project}/servers")
        ->assertOk()
        ->assertJsonPath('servers.0.name', 'web-one')
        ->assertJsonPath('servers.0.inspection', 'failed')
        // Nothing was read, so nothing counts as inspected.
        ->assertJsonPath('servers.0.inspected_at', null)
        ->assertJsonPath('servers.0.unknown_keys', null);
    expect((string) $this->getJson("{$this->project}/servers")->json('servers.0.inspection_error'))->toContain('None of the 3 accounts could be read')
        ->and(Operation::query()->count())->toBe(1)
        ->and(Inspection::query()->count())->toBe(0);

    // Asked for by hand it is tried, and what it finds replaces the failure.
    $this->remote->unreachable = false;
    $this->postJson("{$this->project}/inspect")->assertStatus(202)->assertJsonCount(1, 'operations')->assertJsonPath('operations.0.status', 'done');
    $this->getJson("{$this->project}/servers")->assertOk()->assertJsonPath('servers.0.inspection', 'inspected')->assertJsonPath('servers.0.inspection_error', null);
});

test('the api overview queues the first inspection only for a token that may manage the server', function (): void {
    Queue::fake();

    Sanctum::actingAs($this->user, ['read']);
    $this->getJson("{$this->project}/servers")->assertOk()->assertJsonPath('servers.0.inspection', 'queued')->assertJsonPath('servers.0.unknown_keys', null);
    $this->getJson("{$this->project}/servers")->assertOk()->assertJsonPath('servers.0.inspection', 'queued');
    $this->getJson("{$this->project}/keys")->assertOk();
    Queue::assertPushed(RunOperationJob::class, 1);

    // Somebody who may only look at the project sees none of it and starts nothing.
    Operation::query()->delete();
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    Sanctum::actingAs($member, ['read', 'write']);
    $this->getJson("{$this->project}/servers")->assertForbidden();
    $this->postJson("{$this->project}/inspect")->assertForbidden();
    $this->postJson("{$this->project}/adopt")->assertForbidden();
    $this->actingAs($member, 'web')->get(Urls::index())->assertOk();
    $this->actingAs($member, 'web')->post(Urls::to('inspect'))->assertRedirect();
    $this->actingAs($member, 'web')->post(Urls::to('adopt-all'))->assertRedirect();
    $this->actingAs($member, 'web')->post(Urls::to("servers/{$this->server->id}/adopt-all"))->assertNotFound();

    expect(Operation::query()->count())->toBe(0);
});

test('inspect all asks every server the person may manage, one inspection per server, and no other server', function (): void {
    Queue::fake();
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    $notReady = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-new', 'status' => ServerStatus::INSTALLING]);
    $stranger = User::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);

    $this->post(Urls::to('inspect'))->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, '2 servers') && str_contains($text, '1 is not ready'));
    // Pressed twice: the inspection that waits is enough.
    $this->post(Urls::to('inspect'))->assertRedirect();

    expect(Operation::query()->orderBy('server_id')->pluck('server_id')->all())->toBe([$this->server->id, $second->id])
        ->and(Operation::query()->pluck('user_id')->unique()->all())->toBe([$this->user->id]);

    // On one server still one after the other: a grant asked for now waits behind the inspection.
    $key = $this->manager->addKey($this->user, 'alice', sshaKey('alice'));
    $grant = $this->manager->grant($this->user, $key, $this->server, 'shop');
    $job = (new RunOperationJob($grant->id))->withFakeQueueInteractions();
    $job->handle(app(Operator::class));
    $job->assertReleased();
    expect($this->remote->calls)->toBe([]);

    ($this->work)();
    expect(Inspection::query()->orderBy('server_id')->pluck('server_id')->all())->toBe([$this->server->id, $second->id])
        ->and(Grant::query()->sole()->status)->toBe(Grant::ACTIVE);

    // Over the API, for the servers of the project.
    Sanctum::actingAs($this->user, ['read', 'write']);
    $this->postJson("{$this->project}/inspect")
        ->assertStatus(202)
        ->assertJsonCount(2, 'operations')
        ->assertJsonPath('operations.0.type', 'inspect')
        ->assertJsonPath('operations.0.status', 'queued')
        ->assertJsonPath('skipped_servers', [$notReady->id]);
    $this->postJson("/api/projects/{$foreign->project_id}/ssh-access/inspect")->assertForbidden();

    Sanctum::actingAs($this->user, ['read']);
    $this->postJson("{$this->project}/inspect")->assertForbidden();

    expect(Operation::query()->whereIn('server_id', [$notReady->id, $foreign->id])->count())->toBe(0);
});

test('a key the inspection found in an account without a grant shows in the table of all servers and is adopted with one click', function (): void {
    ($this->inVito)('alice', sshaKey('alice'));
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    $vitoKey = $this->server->sshKey()['public_key'];
    // What Vito's bug leaves behind: the key in root and in the site's user, however Vito lists it.
    $this->remote->put($this->server, 'root', $vitoKey."\n".sshaKey('alice', 'by vito')."\n".sshaKey('stranger')."\n");
    $this->remote->put($this->server, 'shop', 'from="198.51.100.7" '.sshaKey('alice')."\n".sshaKey('alice', 'twice')."\n".sshaKey('stranger')."\n".sshaKey('another stranger')."\n");
    $this->remote->put($second, 'vito', sshaKey('alice')."\n");

    // Opening the page has the servers inspected; the next look shows what was found.
    $this->get(Urls::index())->assertOk();
    $key = AccessKey::query()->sole();
    $page = $this->get(Urls::index())
        ->assertOk()
        ->assertSeeInOrder(['web-one', 'Inspected', '2 unknown keys', 'web-two', 'Inspected', 'None'])
        ->assertSeeInOrder(['alice', 'Found without a grant in 3 accounts.', 'Adopt all found (3)', 'web-one', 'root', 'There, not granted here', 'Adopt', 'shop', 'There, not granted here', 'Adopt', 'web-two', 'vito', 'There, not granted here', 'Adopt'])
        ->assertDontSee('badge ok">Active', false);

    expect(substr_count((string) $page->getContent(), 'There, not granted here</span>'))->toBe(3)
        ->and(Overview::found(collect([$this->server, $second])))->toBe([
            'found' => [$key->id => [$this->server->id => ['root', 'shop'], $second->id => ['vito']]],
            'unknown' => [$this->server->id => 2, $second->id => 0],
        ])
        ->and(Grant::query()->count())->toBe(0);

    $before = [$this->remote->content($this->server, 'root'), $this->remote->content($this->server, 'shop')];
    $this->post(Urls::to("servers/{$this->server->id}/adopt"), ['key_id' => $key->id, 'user' => 'root'])->assertSessionHas('ssh-access.status');

    $grant = Grant::query()->sole();

    expect([$grant->linux_user, $grant->status])->toBe(['root', Grant::ACTIVE])
        ->and($grant->confirmed_at)->not->toBeNull()
        ->and(Operation::query()->where('type', Operation::GRANT)->sole()->result)->toBe('The key was in the account already.')
        ->and([$this->remote->content($this->server, 'root'), $this->remote->content($this->server, 'shop')])->toBe($before)
        ->and(Event::query()->where('action', 'grant.adopted')->count())->toBe(1);

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['alice', 'Access to 1 account on 1 server, found without a grant in 2 accounts.', 'root', 'Active', 'shop', 'There, not granted here', 'vito', 'There, not granted here'])->assertSee('Adopt all found (2)');
});

test('adopt all takes everything found over, per server or for the whole table, and changes no account', function (): void {
    ($this->inVito)('alice', sshaKey('alice'));
    ($this->inVito)('bob', sshaKey('bob'));
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    $stranger = User::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);
    $this->remote->put($this->server, 'root', $this->server->sshKey()['public_key']."\n".sshaKey('alice')."\n".sshaKey('bob')."\n".sshaKey('stranger')."\n");
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n");
    $this->remote->put($second, 'root', sshaKey('bob')."\n");
    $this->remote->put($foreign, 'root', sshaKey('alice')."\n");
    $this->get(Urls::index())->assertOk();
    $this->manager->inspect($stranger, $foreign);
    $files = fn (): array => [$this->remote->content($this->server, 'root'), $this->remote->content($this->server, 'shop'), $this->remote->content($second, 'root'), $this->remote->content($foreign, 'root')];
    $before = $files();

    // One server.
    $this->post(Urls::to("servers/{$second->id}/adopt-all"))->assertSessionHas('ssh-access.status', fn (string $text): bool => str_starts_with($text, '1 key in accounts is taken over as grant.'));
    expect(Grant::query()->pluck('server_id')->all())->toBe([$second->id]);

    // Everything the person may manage: not the server of somebody else's project, and never an unknown key or Vito's own.
    $this->post(Urls::to('adopt-all'))->assertSessionHas('ssh-access.status', fn (string $text): bool => str_starts_with($text, '3 keys in accounts are taken over as grants.'));

    expect(Grant::query()->orderBy('server_id')->orderBy('linux_user')->orderBy('key_id')->get()->map(fn (Grant $grant): array => [$grant->server_id, $grant->linux_user, $grant->key?->name, $grant->status])->all())->toBe([
        [$this->server->id, 'root', 'alice', Grant::ACTIVE],
        [$this->server->id, 'root', 'bob', Grant::ACTIVE],
        [$this->server->id, 'shop', 'alice', Grant::ACTIVE],
        [$second->id, 'root', 'bob', Grant::ACTIVE],
    ])
        ->and($files())->toBe($before)
        ->and(Overview::found(collect([$this->server, $second]))['found'])->toBe([])
        ->and(Overview::found(collect([$foreign]))['found'])->not->toBe([]);

    // Again: nothing left to take over.
    $this->post(Urls::to('adopt-all'))->assertSessionHas('ssh-access.status', 'There was nothing to take over.');
    $this->get(Urls::index())->assertOk()->assertDontSee('Adopt all found')->assertDontSee('badge warn">There, not granted here', false)->assertSee('1 unknown key');
    expect(Grant::query()->count())->toBe(4);
});

test('what was found is listed and adopted over the api', function (): void {
    ($this->inVito)('alice', sshaKey('alice'));
    $this->remote->put($this->server, 'root', sshaKey('alice')."\n".sshaKey('stranger')."\n");
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n");
    Sanctum::actingAs($this->user, ['read', 'write']);

    // The first look at the overview starts the inspection; with a queue that works at once it is through already.
    $this->getJson("{$this->project}/servers")->assertOk();
    $key = AccessKey::query()->sole();

    $this->getJson("{$this->project}/servers")
        ->assertOk()
        ->assertJsonPath('servers.0.id', $this->server->id)
        ->assertJsonPath('servers.0.manageable', true)
        ->assertJsonPath('servers.0.users', ['root', 'vito', 'shop'])
        ->assertJsonPath('servers.0.inspection', 'inspected')
        ->assertJsonPath('servers.0.unknown_keys', 1)
        ->assertJsonPath('servers.0.found', [['key_id' => $key->id, 'user' => 'root'], ['key_id' => $key->id, 'user' => 'shop']]);
    $this->getJson("{$this->project}/keys")
        ->assertOk()
        ->assertJsonPath('keys.0.found', [['server_id' => $this->server->id, 'user' => 'root'], ['server_id' => $this->server->id, 'user' => 'shop']])
        ->assertJsonPath('keys.0.grants', []);

    $this->postJson("{$this->base}/inspection/adopt", ['key_id' => $key->id, 'user' => 'root'])->assertStatus(202)->assertJsonPath('grant.status', 'active');
    $this->postJson("{$this->base}/inspection/adopt-all")->assertStatus(202)->assertExactJson(['adopted' => 1]);
    $this->postJson("{$this->project}/adopt")->assertStatus(202)->assertExactJson(['adopted' => 0]);

    $this->getJson("{$this->project}/keys")->assertOk()->assertJsonPath('keys.0.found', [])->assertJsonCount(2, 'keys.0.grants')->assertJsonPath('keys.0.grants.0.status', 'active');

    Sanctum::actingAs($this->user, ['read']);
    $this->postJson("{$this->base}/inspection/adopt-all")->assertForbidden();
    $this->postJson("{$this->project}/adopt")->assertForbidden();
});

test('what vito\'s own records say about a key on a server is a hint and never becomes a grant', function (): void {
    $theirs = ($this->inVito)('alice', sshaKey('alice'));
    // Vito's row says "deployed to root". The key is in the account of the site instead, and not in root's.
    DB::table('server_ssh_keys')->insert(['server_id' => $this->server->id, 'ssh_key_id' => $theirs->id, 'status' => 'added', 'user' => 'root', 'created_at' => now(), 'updated_at' => now()]);
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    DB::table('server_ssh_keys')->insert(['server_id' => $second->id, 'ssh_key_id' => $theirs->id, 'status' => 'added', 'user' => 'root', 'created_at' => now(), 'updated_at' => now()]);
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n");
    Queue::fake();

    $key = tap(app(VitoSync::class)->run(), fn (VitoSync $sync) => expect($sync->hints())->toBe([AccessKey::query()->sole()->id => [$this->server->id, $second->id]]))
        ->hints();

    $this->get(Urls::index())->assertOk()->assertSee("Vito's SSH Keys page lists it on this server.", false)->assertSee('Whether it is there shows once the server is inspected.');
    expect(Grant::query()->count())->toBe(0);

    ($this->work)();

    // Where the key really is decides: found in shop, not in root, whatever Vito's row says.
    $this->get(Urls::index())
        ->assertOk()
        ->assertSeeInOrder(['alice', 'shop', 'There, not granted here', "Vito's SSH Keys page lists it on this server.", 'The last inspection did not find it in any account.'], false);

    expect(Overview::found(collect([$this->server, $second]))['found'])->toBe([array_key_first($key) => [$this->server->id => ['shop']]])
        ->and($this->manager->adoptFound($this->user, $second))->toBe(0)
        ->and(Grant::query()->count())->toBe(0);

    Sanctum::actingAs($this->user, ['read']);
    $this->getJson("{$this->project}/keys")->assertOk()->assertJsonPath('keys.0.vito_lists_on_servers', [$this->server->id, $second->id])->assertJsonPath('keys.0.grants', []);
});

test('the tables of version 0.1.0 are brought up to date', function (): void {
    Schema::table(SchemaManager::KEYS, function (Blueprint $table): void {
        $table->dropIndex(SchemaManager::KEYS.'_vito_key_id_index');
    });
    Schema::table(SchemaManager::KEYS, function (Blueprint $table): void {
        $table->dropColumn(['vito_key_id', 'vito_name', 'vito_owner']);
    });
    DB::table(SchemaManager::KEYS)->insert(['name' => 'alice', 'type' => 'ssh-ed25519', 'material' => sshaMaterial('alice'), 'comment' => '', 'fingerprint' => PublicKey::parse(sshaKey('alice'))->fingerprint()]);

    SchemaManager::forget();
    (new Plugin)->enable();
    ($this->inVito)('alice in vito', sshaKey('alice'));

    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['alice', 'In Vito&#039;s SSH keys as &quot;alice in vito&quot;'], false);

    expect(Schema::hasColumn(SchemaManager::KEYS, 'vito_key_id'))->toBeTrue()->and(AccessKey::query()->sole()->vito_name)->toBe('alice in vito');
});
