<?php

use App\Enums\SiteStatus;
use App\Enums\UserRole;
use App\Models\IsolatedUser;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Accounts;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Refused;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Console\KeepUpCommand;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Inspection;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\Overview;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    $this->server->update(['name' => 'web-one']);
    $this->site->update(['user' => 'shop', 'status' => SiteStatus::READY]);
    $this->second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    Site::factory()->create(['server_id' => $this->second->id, 'domain' => 'blog.example', 'user' => 'blog', 'status' => SiteStatus::READY]);
    // Somebody else's server never gets anything.
    $this->foreign = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);

    $this->manager = app(Manager::class);
    $this->laptop = $this->manager->addKey($this->user, 'laptop', sshaKey('laptop'));
    $this->access = fn (): array => Grant::query()->with('server')->get()->map(fn (Grant $grant): string => "{$grant->server?->name}:{$grant->linux_user}:{$grant->status}")->sort()->values()->all();
    app(Kernel::class)->registerCommand(app(KeepUpCommand::class));
    $this->keepUp = fn () => $this->artisan('ssh-access:keep-up')->assertSuccessful()->run();
});

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('one click gives a key to the user of vito and the users of all sites on every server, not to root', function (): void {
    $this->get(Urls::index())->assertOk()->assertSee('All servers and sites')->assertSee('Every server is looked at first');
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"))->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, 'all users of 2 servers'));

    expect(($this->access)())->toBe(['web-one:shop:active', 'web-one:vito:active', 'web-two:blog:active', 'web-two:vito:active'])
        ->and($this->remote->content($this->server, 'shop'))->toContain(sshaMaterial('laptop'))
        ->and($this->laptop->refresh()->isDefault())->toBeFalse();

    // Once is once: what comes later does not get it.
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'new.example', 'user' => 'newsite', 'status' => SiteStatus::READY]);
    ($this->keepUp)();
    expect(($this->access)())->toHaveCount(4);
});

test('a default key is added to new servers and sites by itself, as soon as they are ready', function (): void {
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"), ['default' => 1])->assertRedirect();
    expect($this->laptop->refresh()->isDefault())->toBeTrue()->and(($this->access)())->toHaveCount(4);
    $this->get(Urls::index())->assertOk()->assertSee('>Default</span>', false)->assertSee('Do not add to new servers')->assertDontSee('also new ones</button>', false);

    $site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'new.example', 'user' => 'newsite', 'status' => SiteStatus::INSTALLING]);
    ($this->keepUp)();
    expect(($this->access)())->toHaveCount(4);

    $site->update(['status' => SiteStatus::READY]);
    Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-three']);
    ($this->keepUp)();
    ($this->keepUp)();
    expect(($this->access)())->toBe(['web-one:newsite:active', 'web-one:shop:active', 'web-one:vito:active', 'web-three:vito:active', 'web-two:blog:active', 'web-two:vito:active']);

    // What somebody took away stays away.
    $this->travel(5)->seconds();
    $this->manager->revoke($this->user, Grant::query()->where('linux_user', 'shop')->sole()->load('key', 'server'));
    ($this->keepUp)();
    expect(($this->access)())->not->toContain('web-one:shop:active')->toHaveCount(5);

    // No longer a default key: it keeps what it has and gets nothing new.
    $this->post(Urls::to("keys/{$this->laptop->id}/not-default"))->assertRedirect();
    Site::factory()->create(['server_id' => $this->second->id, 'domain' => 'later.example', 'user' => 'later', 'status' => SiteStatus::READY]);
    ($this->keepUp)();
    expect(($this->access)())->toHaveCount(5);
});

test('taking all access away ends that a key is a default key', function (): void {
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"), ['default' => 1]);
    $this->post(Urls::to("keys/{$this->laptop->id}/revoke-all"))->assertRedirect();
    ($this->keepUp)();

    expect(($this->access)())->toBe([])->and($this->laptop->refresh()->isDefault())->toBeFalse();
});

test('a default key only reaches servers the person who made it one may manage now', function (): void {
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"), ['default' => 1]);
    $this->server->project->users()->where('user_id', $this->user->id)->delete();
    Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'new.example', 'user' => 'newsite', 'status' => SiteStatus::READY]);
    ($this->keepUp)();

    expect(($this->access)())->toHaveCount(4);

    // Who may only look cannot make one.
    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"), ['default' => 1])->assertForbidden();
    $this->post(Urls::to("keys/{$this->laptop->id}/not-default"))->assertForbidden();
});

test('a key can be added with access everywhere at once, and the key vito logs in with is left alone', function (): void {
    $this->post(Urls::to('keys'), ['name' => 'desktop', 'public_key' => sshaKey('desktop'), 'access' => 'default'])->assertRedirect()->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, 'all users of 2 servers. New servers'));
    expect(AccessKey::query()->where('name', 'desktop')->sole()->isDefault())->toBeTrue()->and(($this->access)())->toHaveCount(4);

    $vito = $this->manager->addKey($this->user, 'the panel', $this->server->sshKey()['public_key']);
    expect(app(Everywhere::class)->give($this->user, $vito, [$this->server]))->toBe(0);
});

test('over the api a key gets access to all servers of the project, and the schedule looks for new ones', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write']);
    $this->postJson("api/projects/{$this->server->project_id}/ssh-access/keys/{$this->laptop->id}/everywhere")->assertStatus(202)->assertExactJson(['servers' => 2]);
    $this->getJson("api/projects/{$this->server->project_id}/ssh-access/keys")->assertOk()->assertJsonPath('keys.0.default', false);

    expect(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'ssh-access:keep-up') && $event->expression === '*/5 * * * *'))->toBeTrue();
});

test('a user vito only remembers from a deleted site is offered nowhere, and access to it ends by itself', function (): void {
    $ghost = IsolatedUser::query()->create(['server_id' => $this->server->id, 'username' => 'rehearsal']);
    $this->remote->gone = ['rehearsal'];
    expect($this->server->getSshUsers())->toContain('rehearsal')
        ->and(Accounts::of($this->server))->toBe(['root', 'vito', 'shop'])
        ->and(fn () => $this->manager->grant($this->user, $this->laptop, $this->server, 'rehearsal'))->toThrow(Refused::class);

    // What an earlier version made of it: an access that could not be added.
    Grant::query()->create(['key_id' => $this->laptop->id, 'server_id' => $this->server->id, 'linux_user' => 'rehearsal', 'status' => Grant::FAILED, 'last_error' => 'SSH command failed with an error']);
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"), ['default' => 1]);
    ($this->keepUp)();
    expect(($this->access)())->toBe(['web-one:shop:active', 'web-one:vito:active', 'web-two:blog:active', 'web-two:vito:active']);

    // A site is deleted later, and its user with it. One of the same name gets the key again.
    $this->second->sites()->delete();
    $this->remote->gone = ['rehearsal', 'blog'];
    $this->travel(5)->seconds();
    ($this->keepUp)();
    expect(($this->access)())->toBe(['web-one:shop:active', 'web-one:vito:active', 'web-two:vito:active']);

    $this->remote->gone = [];
    $ghost->delete();
    Site::factory()->create(['server_id' => $this->second->id, 'domain' => 'blog.example', 'user' => 'blog', 'status' => SiteStatus::READY]);
    ($this->keepUp)();
    expect(($this->access)())->toContain('web-two:blog:active');
});

test('many users of a server are one line that opens', function (): void {
    foreach (['one', 'two', 'three'] as $name) {
        Site::factory()->create(['server_id' => $this->server->id, 'domain' => "{$name}.example", 'user' => $name, 'status' => SiteStatus::READY]);
    }
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"));

    $html = (string) $this->get(Urls::index())->assertOk()->assertSee('5 users')->assertDontSee(' failed</span>', false)->getContent();
    expect(substr_count($html, '<details class="many">'))->toBe(1)->and(substr_count($html, 'title="Take access away"'))->toBe(7);
});

test('an account that is not on the server is dropped, not shown as an error, whatever was asked for', function (): void {
    // Vito has the site, and its user is gone from the server.
    $this->remote->gone = ['shop'];

    $this->post(Urls::to("keys/{$this->laptop->id}/grants"), ['target' => "{$this->server->id}:shop"])->assertRedirect();
    expect(($this->access)())->toBe([]);

    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"));
    expect(($this->access)())->toBe(['web-one:vito:active', 'web-two:blog:active', 'web-two:vito:active']);

    // Taking it away.
    $failed = fn (): Grant => Grant::query()->create(['key_id' => $this->laptop->id, 'server_id' => $this->server->id, 'linux_user' => 'shop', 'status' => Grant::FAILED, 'last_error' => 'SSH command failed with an error']);
    $this->post(Urls::to("grants/{$failed()->id}/revoke"))->assertRedirect();
    expect(($this->access)())->toHaveCount(3);

    // Looking at the server.
    $failed();
    $this->post(Urls::to("servers/{$this->server->id}/inspect"))->assertRedirect();
    expect(($this->access)())->toHaveCount(3);
    $this->get(Urls::index())->assertOk()->assertDontSee('could not be')->assertDontSee('Could not be checked');
});

test('a server that cannot be reached is no reason to drop anything, and is asked again for the same', function (): void {
    $this->manager->grant($this->user, $this->laptop, $this->server, 'shop');
    $this->remote->unreachable = true;
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"));
    expect(($this->access)())->toBe(['web-one:shop:active']);
    $this->get(Urls::index())->assertOk()->assertSee('Could not be checked');

    $this->remote->unreachable = false;
    $this->post(Urls::to("servers/{$this->server->id}/inspect"));
    expect(($this->access)())->toBe(['web-one:shop:active', 'web-one:vito:active']);
});

test('when vito changes its own key for a server, the server is looked at again and the former key is not shown as unknown', function (): void {
    $this->server->update(['public_key' => sshaKey('vito-before', 'vito-server')]);
    $this->remote->put($this->server, 'root', sshaKey('vito-before', 'vito-server')."\n");
    $this->manager->inspect(null, $this->server);
    $unknown = fn (): array => collect(Overview::inspection($this->server->refresh(), Inspection::query()->where('server_id', $this->server->id)->firstOrFail()))
        ->flatMap(fn (array $account): array => $account['keys'])->where('kind', Overview::UNKNOWN)->values()->all();

    expect($unknown())->toBe([])
        ->and(Overview::inspectionIsStale($this->server, Inspection::query()->where('server_id', $this->server->id)->first()))->toBeFalse();

    // Nothing changed: keeping up asks no server again.
    $inspections = fn (): int => Operation::query()->where(['server_id' => $this->server->id, 'type' => Operation::INSPECT])->count();
    $before = $inspections();
    ($this->keepUp)();
    expect($inspections())->toBe($before);

    // Vito rotates its key: the server holds the new one, the look still shows the former one, which is no longer Vito's.
    $this->server->update(['public_key' => sshaKey('vito-after', 'vito-server')]);
    $this->remote->put($this->server, 'root', sshaKey('vito-after', 'vito-server')."\n");
    expect($unknown())->toHaveCount(1)
        ->and(Overview::inspectionIsStale($this->server, Inspection::query()->where('server_id', $this->server->id)->first()))->toBeTrue();

    // Six hours after the last look, keeping up looks again, and the former key is gone from the page.
    $this->travel(7)->hours();
    ($this->keepUp)();
    expect($inspections())->toBe($before + 1)
        ->and($unknown())->toBe([])
        ->and(Overview::inspectionIsStale($this->server, Inspection::query()->where('server_id', $this->server->id)->first()))->toBeFalse();
});

test('a server whose vito key changed is looked at again at most every six hours, also when it cannot be reached', function (): void {
    $this->manager->inspect(null, $this->server);
    $this->server->update(['public_key' => sshaKey('vito-after', 'vito-server')]);
    $this->remote->unreachable = true;
    $inspections = fn (): int => Operation::query()->where(['server_id' => $this->server->id, 'type' => Operation::INSPECT])->count();
    $before = $inspections();

    // Just looked at: it waits.
    ($this->keepUp)();
    expect($inspections())->toBe($before);

    $this->travel(7)->hours();
    ($this->keepUp)();
    ($this->keepUp)();
    expect($inspections())->toBe($before + 1);
});
