<?php

use App\Enums\SiteStatus;
use App\Enums\UserRole;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Console\KeepUpCommand;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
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
    $this->get(Urls::index())->assertOk()->assertSee('All servers and sites')->assertSee('It is added to 4 more accounts');
    $this->post(Urls::to("keys/{$this->laptop->id}/everywhere"))->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, 'to 4 accounts'));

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
    $this->post(Urls::to('keys'), ['name' => 'desktop', 'public_key' => sshaKey('desktop'), 'access' => 'default'])->assertRedirect()->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, 'to 4 accounts. New servers'));
    expect(AccessKey::query()->where('name', 'desktop')->sole()->isDefault())->toBeTrue()->and(($this->access)())->toHaveCount(4);

    $vito = $this->manager->addKey($this->user, 'the panel', $this->server->sshKey()['public_key']);
    expect(app(Everywhere::class)->give($this->user, $vito, [$this->server]))->toBe(0);
});

test('over the api a key gets access to all servers of the project, and the schedule looks for new ones', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write']);
    $this->postJson("api/projects/{$this->server->project_id}/ssh-access/keys/{$this->laptop->id}/everywhere")->assertStatus(202)->assertExactJson(['accounts' => 4]);
    $this->getJson("api/projects/{$this->server->project_id}/ssh-access/keys")->assertOk()->assertJsonPath('keys.0.default', false);

    expect(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, 'ssh-access:keep-up') && $event->expression === '*/5 * * * *'))->toBeTrue();
});
