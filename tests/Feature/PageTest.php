<?php

use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use App\Plugins\RegisterNavigationItem;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Keys\PublicKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Event;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
use App\Vito\Plugins\Wrklst\VitoSshAccess\ServerFeatures\OpenAccess;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

    $this->server->update(['name' => 'web-one']);
    $this->site->update(['user' => 'shop']);
    $this->manager = app(Manager::class);
});

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('the page shows a card per key with the servers and accounts it has access to', function (): void {
    $second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    $alice = $this->manager->addKey($this->user, 'alice', sshaKey('alice', 'alice@laptop'));
    $this->manager->addKey($this->user, 'deploy', sshaKey('deploy'));
    $this->manager->grant($this->user, $alice, $this->server, 'shop');
    $this->manager->grant($this->user, $alice, $this->server, 'root');
    $this->manager->grant($this->user, $alice, $second, 'vito');

    $this->get(Urls::index())
        ->assertOk()
        ->assertSeeInOrder(['SSH Access', 'History', 'Add key', 'alice', 'alice@laptop', $alice->fingerprint, 'Take all access away',
            'web-one', 'root', 'shop', 'web-two', 'vito', 'Give access', 'deploy', 'Delete key', 'No access yet'])
        ->assertSee(Urls::to("keys/{$alice->id}/grants"))
        // The key itself is not printed; its fingerprint tells which it is.
        ->assertDontSee(sshaMaterial('alice'));
});

test('a key is added, granted, revoked everywhere and deleted from the page', function (): void {
    $this->post(Urls::to('keys'), ['name' => 'alice', 'public_key' => sshaKey('alice')])->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status');
    $key = AccessKey::query()->firstOrFail();

    $this->post(Urls::to('keys'), ['name' => 'mallory', 'public_key' => sshaKey('mallory').' $(reboot)'])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post(Urls::to('keys'), ['name' => 'mallory', 'public_key' => ['a', 'list']])->assertRedirect()->assertSessionHas('ssh-access.error');
    expect(AccessKey::query()->count())->toBe(1);

    $this->post(Urls::to("servers/{$this->server->id}/grants"), ['key_id' => $key->id, 'user' => 'shop'])->assertRedirect()->assertSessionHas('ssh-access.status');
    $this->post(Urls::to("servers/{$this->server->id}/grants"), ['key_id' => $key->id, 'user' => 'root'])->assertRedirect();
    $this->post(Urls::to("servers/{$this->server->id}/grants"), ['key_id' => $key->id, 'user' => 'root; reboot'])->assertRedirect()->assertSessionHas('ssh-access.error');

    expect(Grant::query()->pluck('status', 'linux_user')->all())->toBe(['shop' => 'active', 'root' => 'active']);

    $this->post(Urls::to("keys/{$key->id}/delete"))->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post(Urls::to('grants/'.Grant::query()->where('linux_user', 'shop')->value('id').'/revoke'))->assertRedirect()->assertSessionHas('ssh-access.status');

    expect(Grant::query()->pluck('linux_user')->all())->toBe(['root'])
        ->and($this->remote->content($this->server, 'shop'))->toBe('')
        ->and($this->remote->content($this->server, 'root'))->toBe(sshaKey('alice')."\n");

    $this->post(Urls::to("keys/{$key->id}/revoke-all"))->assertRedirect()->assertSessionHas('ssh-access.status');
    expect(Grant::query()->count())->toBe(0)->and($this->remote->content($this->server, 'root'))->toBe('');

    $this->post(Urls::to("keys/{$key->id}/delete"))->assertRedirect()->assertSessionHas('ssh-access.status');
    expect(AccessKey::query()->count())->toBe(0);

    $this->get(Urls::index(['view' => 'audit']))
        ->assertOk()
        ->assertSeeInOrder(['Key deleted', 'Key is out of the account', 'Access revoked', 'Key is in the account', 'Access granted', 'Key added'])
        ->assertSee($this->user->name)
        ->assertSee('web-one');
});

test('the page of a server shows what is in its accounts and never offers anything for vito\'s own key', function (): void {
    $vitoKey = $this->server->sshKey()['public_key'];
    $alice = $this->manager->addKey($this->user, 'alice', sshaKey('alice'));
    // Vito's key is even known here by a name: it is still Vito's key.
    $this->manager->addKey($this->user, 'the panel', $vitoKey);
    // On Vito's own page with an option in front: not a key that can be used here, but Vito's name for it is a hint.
    SshKey::query()->create(['user_id' => $this->user->id, 'name' => 'carol in vito', 'public_key' => 'no-pty '.sshaKey('carol', 'carol@desk')]);
    $this->remote->put($this->server, 'root', $vitoKey."\n".sshaKey('alice', 'left behind')."\n");
    $this->remote->put($this->server, 'vito', $vitoKey."\n");
    $this->remote->put($this->server, 'shop', 'from="198.51.100.7" '.sshaKey('carol', '<b>carol</b>')."\n");

    $this->get(Urls::index(['server' => $this->server->id]))->assertOk()->assertSee('Not checked yet')->assertSee('Check server');
    $this->post(Urls::to("servers/{$this->server->id}/inspect"), ['server' => $this->server->id])->assertRedirect(Urls::index(['server' => $this->server->id]));

    $page = $this->get(Urls::index(['server' => $this->server->id]))
        ->assertOk()
        ->assertSee('SSH access to web-one')
        ->assertSeeInOrder(['<h3>root</h3>', 'alice', 'manages the server with it', '<h3>vito</h3>', 'manages the server with it', '<h3>shop</h3>', 'Unknown key', 'limited by', 'from=', 'carol in vito', 'Name it'], false)
        ->assertSee('&lt;b&gt;carol&lt;/b&gt;', false)
        ->assertDontSee('<b>carol</b>', false)
        ->assertDontSee(sshaMaterial('carol'));

    // Exactly one key can be removed and one be named; neither is Vito's.
    $html = (string) $page->getContent();
    $vito = AccessKey::query()->where('name', 'the panel')->firstOrFail();

    expect(substr_count($html, 'title="Take access away"'))->toBe(1)
        ->and(substr_count($html, '>Name it<'))->toBe(1)
        ->and($html)->not->toContain('name="key_id" value="'.$vito->id.'"')->not->toContain('<option value="'.$vito->id.'"')
        ->and($html)->not->toContain('the panel</');

    // On the page of all keys it is not offered for a grant on this server either.
    $this->get(Urls::index())->assertOk()->assertSeeInOrder(['the panel', "Vito's own key on web-one"], false)
        ->assertDontSee(Urls::to("keys/{$vito->id}/grants"));

    // Asked for all the same, it is refused.
    $this->post(Urls::to("servers/{$this->server->id}/remove"), ['key_id' => $vito->id, 'user' => 'root'])->assertSessionHas('ssh-access.error');
    $this->post(Urls::to("servers/{$this->server->id}/grants"), ['key_id' => $vito->id, 'user' => 'root'])->assertSessionHas('ssh-access.error');

    $this->manager->grant($this->user, $alice, $this->server, 'root', adopt: true);
    $this->post(Urls::to("servers/{$this->server->id}/name"), ['user' => 'shop', 'fingerprint' => PublicKey::parse(sshaKey('carol'))->fingerprint(), 'name' => 'carol'])->assertSessionHas('ssh-access.status');
    $this->post(Urls::to("servers/{$this->server->id}/remove"), ['key_id' => AccessKey::query()->where('name', 'carol')->value('id'), 'user' => 'shop'])->assertSessionHas('ssh-access.status');

    expect($this->remote->content($this->server, 'root'))->toBe($vitoKey."\n".sshaKey('alice', 'left behind')."\n")
        ->and($this->remote->content($this->server, 'vito'))->toBe($vitoKey."\n")
        ->and($this->remote->content($this->server, 'shop'))->toBe('')
        ->and(Grant::query()->pluck('linux_user')->all())->toBe(['root']);

    $this->get(Urls::index(['server' => $this->server->id]))
        ->assertOk()
        ->assertSeeInOrder(['<h3>root</h3>', 'alice', '<h3>shop</h3>', 'No keys'], false)
        ->assertDontSee('Unknown key');
});

test('who may only look at a project sees no server here and can change nothing', function (): void {
    $key = $this->manager->addKey($this->user, 'alice', sshaKey('alice'));
    $this->manager->grant($this->user, $key, $this->server, 'shop');
    $grant = Grant::query()->firstOrFail();

    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->get(Urls::index())->assertOk()->assertSee('There is no server whose access you may see')->assertDontSee('web-one')->assertDontSee('Add key');
    $this->get(Urls::index(['server' => $this->server->id]))->assertNotFound();
    $this->get(Urls::to('summary'))->assertOk()->assertExactJson(['grants' => 0, 'failed' => 0]);
    $this->post(Urls::to('keys'), ['name' => 'bob', 'public_key' => sshaKey('bob')])->assertForbidden();
    $this->post(Urls::to("keys/{$key->id}/delete"))->assertForbidden();
    $this->post(Urls::to("servers/{$this->server->id}/grants"), ['key_id' => $key->id, 'user' => 'root'])->assertNotFound();
    $this->post(Urls::to("servers/{$this->server->id}/inspect"))->assertNotFound();
    $this->post(Urls::to("grants/{$grant->id}/revoke"))->assertNotFound();
    $this->post(Urls::to("keys/{$key->id}/revoke-all"))->assertRedirect();

    expect(Grant::query()->count())->toBe(1)->and($grant->refresh()->status)->toBe(Grant::ACTIVE)
        ->and(AccessKey::query()->count())->toBe(1)
        ->and(Operation::query()->count())->toBe(1);
});

test('grants on servers of projects one is no member of are counted, not shown, and survive revoke everywhere', function (): void {
    $stranger = User::factory()->create();
    $foreign = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);
    $key = $this->manager->addKey($this->user, 'alice', sshaKey('alice'));
    $this->manager->grant($stranger, $key, $foreign, 'root');
    $this->manager->grant($this->user, $key, $this->server, 'shop');

    $this->get(Urls::index())->assertOk()->assertDontSee('theirs')->assertSee('Also has access on servers you cannot see (1).');
    $this->post(Urls::to("keys/{$key->id}/revoke-all"))->assertRedirect()->assertSessionHas('ssh-access.status');
    $this->post(Urls::to("keys/{$key->id}/delete"))->assertSessionHas('ssh-access.error');
    $this->post(Urls::to('grants/'.Grant::query()->where('server_id', $foreign->id)->value('id').'/revoke'))->assertNotFound();
    $this->get(Urls::index(['server' => $foreign->id]))->assertNotFound();

    expect(Grant::query()->pluck('server_id')->all())->toBe([$foreign->id])
        ->and($this->remote->content($foreign, 'root'))->toBe(sshaKey('alice')."\n");

    // Their part of the trail stays theirs.
    $this->get(Urls::index(['view' => 'audit']))->assertOk()->assertSee('web-one')->assertDontSee('theirs');
    expect(Event::query()->where('server_name', 'theirs')->exists())->toBeTrue();
});

test('a failed grant is shown with its reason and counted for the navigation, and the page refreshes while work waits', function (): void {
    $key = $this->manager->addKey($this->user, 'alice', sshaKey('alice'));
    $this->remote->unreachable = true;
    $this->manager->grant($this->user, $key, $this->server, 'shop');

    $this->get(Urls::index())->assertOk()->assertSee('could not be added')->assertSee('could not be reached')->assertSee('Try again')->assertDontSee('http-equiv="refresh"', false);
    $this->get(Urls::to('summary'))->assertOk()->assertExactJson(['grants' => 1, 'failed' => 1]);

    Queue::fake();
    $this->post(Urls::to('grants/'.Grant::query()->value('id').'/retry'))->assertSessionHas('ssh-access.status');

    $this->get(Urls::index())->assertOk()->assertSee('adding…')->assertSee('http-equiv="refresh"', false);
});

test('the navigation script is added to the pages of vito, served, and can be switched off', function (): void {
    $page = $this->get('/servers')->assertOk();

    expect((string) $page->getContent())->toContain(InjectNavigation::MARKER)->toContain('/ssh-access/assets/');

    preg_match('/<script src="([^"]+ssh-access[^"]+navigation\.js)"/', (string) $page->getContent(), $match);
    $this->get($match[1])->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=UTF-8');
    $this->get('/ssh-access/assets/0123456789/missing.js')->assertNotFound();

    // The plugin's own page does not carry it: it runs inside the frame.
    expect((string) $this->get(Urls::index())->getContent())->not->toContain(InjectNavigation::MARKER);

    config(['ssh-access.vito_navigation' => false]);
    expect((string) $this->get('/servers')->getContent())->not->toContain(InjectNavigation::MARKER)
        ->and(Urls::inVito($this->server->id))->toBe(Urls::index(['server' => $this->server->id]));
});

test('from vito 4.4 on the entries are in vito\'s own navigation, and the script only adds to them', function (): void {
    $page = $this->get('/servers')->assertOk()->assertSee('data-page="/'.Urls::PREFIX.'"', false);

    if (! Plugin::hasNativeNavigation()) {
        $page->assertDontSee('data-native', false);

        return;
    }

    $page->assertSee('data-native', false);
    $items = RegisterNavigationItem::get();
    expect($items['ssh-access'])->toMatchArray(['label' => 'SSH Access', 'url' => '/'.Urls::PREFIX, 'icon' => 'key-round', 'order' => 180, 'location' => 'main'])
        ->and($items['ssh-access-server'])->toMatchArray(['label' => 'SSH Access', 'url' => '/'.Urls::PREFIX.'?server={server}', 'icon' => 'key-round', 'order' => 455, 'location' => 'server']);

    // The address of the server's entry opens the page of that server.
    $this->get(str_replace('{server}', (string) $this->server->id, $items['ssh-access-server']['url']))->assertOk()->assertSee('web-one');

    // Started again, it neither fails nor adds more entries.
    (new Plugin)->boot();
    expect(array_keys(RegisterNavigationItem::get()))->toBe(['ssh-access', 'ssh-access-server']);

    // Switched off, there are none.
    config([RegisterNavigationItem::CONFIG_KEY => [], 'ssh-access.vito_navigation' => false]);
    (new Plugin)->boot();
    expect(RegisterNavigationItem::get())->toBe([]);
});

test('the feature of a server opens the page, and the plugin can start twice', function (): void {
    (new Plugin)->boot();

    expect(config('server.features.ssh-access.label'))->toBe('SSH Access')
        ->and(config('server.features.ssh-access.actions.open.handler'))->toBe(OpenAccess::class)
        ->and((new OpenAccess($this->server))->form()?->toArray())->toBeArray()
        ->and(Urls::inVito($this->server->id))->toBe(url("/servers/{$this->server->id}?ssh-access={$this->server->id}"))
        ->and(Urls::inVito())->toBe(url('/servers?ssh-access=all'));

    $this->post('/logout');
    $this->get(Urls::index())->assertRedirect();
});
