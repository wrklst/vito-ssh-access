<?php

use App\Enums\ServerStatus;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\SshKey;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Jobs\RunOperationJob;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\AccessKey;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Grant;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Models\Operation;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Plugin;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Remote\Runner;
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

    $this->user->update(['name' => 'Olive Owner']);
    $this->server->update(['name' => 'web-one']);
    $this->site->update(['user' => 'shop']);
    $this->manager = app(Manager::class);
    $this->second = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-two']);
    Site::factory()->create(['server_id' => $this->second->id, 'domain' => 'blog.example', 'user' => 'blog']);
    $this->third = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-three']);
    $this->alice = $this->manager->addKey($this->user, 'alice', sshaKey('alice', 'alice@laptop'));

    // The page as a document, and the block of one key in it.
    $this->document = function (array $query = []): DOMXPath {
        $document = new DOMDocument;
        @$document->loadHTML((string) $this->get(Urls::index($query))->assertOk()->getContent());

        return new DOMXPath($document);
    };
    $this->block = fn (DOMXPath $page, AccessKey $key): ?DOMNode => $page->query('//article[@aria-labelledby="key-'.$key->id.'"]')->item(0);
    $this->texts = fn (DOMXPath $page, string $query, ?DOMNode $in = null): array => array_map(
        fn (DOMNode $node): string => trim((string) preg_replace('/\s+/', ' ', $node->textContent)),
        iterator_to_array($page->query($query, $in)),
    );
});

beforeEach(function (): void {
    // The accounts of a line, each with what the page says about it.
    $this->accounts = fn (DOMXPath $page, DOMNode $row): array => array_combine(
        ($this->texts)($page, './/span[@data-account]/@data-account', $row),
        ($this->texts)($page, './/span[@data-account]', $row),
    );
});

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('a card per key, with a line only for the servers it has access to', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');

    foreach (range(1, 25) as $number) {
        $server = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => "node-{$number}"]);
        $number <= 3 && $this->manager->grant($this->user, $this->alice, $server, 'root');
    }

    $page = ($this->document)();

    expect($page->query('//article[@data-key-block]')->length)->toBe(1)
        ->and($page->query('.//li[@data-key-server]', ($this->block)($page, $this->alice))->length)->toBe(4)
        ->and($page->query('//table')->length)->toBe(0)
        // Nothing has to be done about any server, so none is listed for itself.
        ->and($page->query('//article[@data-failed or @data-unknown]')->length)->toBe(0);
});

test('a key with access on two servers shows two lines with the right users and states', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $this->manager->grant($this->user, $this->alice, $this->server, 'root');
    $this->remote->unreachable = true;
    $this->manager->grant($this->user, $this->alice, $this->second, 'blog');
    $this->remote->unreachable = false;

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $rows = $page->query('.//li[@data-key-server]', $block);

    expect($rows->length)->toBe(2)
        ->and($rows->item(0)->getAttribute('data-key-server'))->toBe((string) $this->server->id)
        ->and($page->query('.//span[@class="where"]/a', $rows->item(0))->item(0)->getAttribute('href'))->toBe(Urls::index(['server' => $this->server->id]))
        // What simply works needs no words.
        ->and(($this->accounts)($page, $rows->item(0)))->toBe(['root' => 'root', 'shop' => 'shop'])
        ->and($page->query('.//button[@title="Take access away"]', $rows->item(0))->length)->toBe(2)
        ->and(($this->accounts)($page, $rows->item(1)))->toBe(['blog' => 'blog could not be added Try again'])
        ->and(($this->texts)($page, './/p[@class="why"]', $rows->item(1))[0])->toContain('could not be reached')
        ->and(($this->texts)($page, './/h3', $block))->toBe(['alice'])
        ->and($block->textContent)->toContain('alice@laptop')->toContain($this->alice->fingerprint);
});

test('what is going on with an access is said where it is: adding, gone, not removed', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $this->manager->grant($this->user, $this->alice, $this->server, 'root');
    $this->manager->grant($this->user, $this->alice, $this->second, 'blog');
    $this->get(Urls::index())->assertOk();

    // Somebody takes the key out of the account of the shop by hand, and the server is looked at afterwards.
    $this->remote->put($this->server, 'shop', '');
    $this->travel(1)->minutes();
    $this->manager->inspect($this->user, $this->server);
    // A revoke that does not get through, and a grant that waits.
    $this->remote->unreachable = true;
    $this->manager->revoke($this->user, Grant::query()->where('linux_user', 'blog')->sole()->load('key', 'server'));
    Queue::fake();
    $this->manager->grant($this->user, $this->alice, $this->third, 'root');

    $page = ($this->document)();
    $rows = $page->query('.//li[@data-key-server]', ($this->block)($page, $this->alice));

    expect($rows->length)->toBe(3)
        ->and(($this->accounts)($page, $rows->item(0)))->toBe(['root' => 'root', 'shop' => 'shop gone from the server Put back'])
        // web-three: on its way, nothing to press until the server answered.
        ->and(($this->accounts)($page, $rows->item(1)))->toBe(['root' => 'root adding…'])
        ->and($page->query('.//button', $rows->item(1))->length)->toBe(0)
        ->and(($this->accounts)($page, $rows->item(2)))->toBe(['blog' => 'blog could not be removed'])
        ->and(($this->texts)($page, './/p[@class="why"]', $rows->item(2))[0])->toContain('could not be reached')
        ->and($page->query('.//button', $rows->item(2))->length)->toBe(1);
});

test('a server on which the key has nothing is not a row, but is offered in the grant form with its own users only', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $notReady = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-new', 'status' => ServerStatus::INSTALLING]);
    $foreign = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $form = $page->query('.//form[@data-grant-form]', $block)->item(0);
    $options = fn (string $server): array => ($this->texts)($page, './/optgroup[@label="'.$server.'"]/option/@value', $form);

    expect(($this->texts)($page, './/li[@data-key-server]//a', $block))->toBe(['web-one'])
        ->and($form->getAttribute('action'))->toBe(Urls::to("keys/{$this->alice->id}/grants"))
        ->and($form->getAttribute('method'))->toBe('POST')
        ->and(($this->texts)($page, './/label', $form))->toBe(['Server and Linux user'])
        ->and($page->query('.//select[@name="target" and @required and @data-grant-target]', $form)->length)->toBe(1)
        // The order of the list of servers, and per server the users Vito knows there and nobody else's.
        ->and(($this->texts)($page, './/optgroup/@label', $form))->toBe(['web-one', 'web-three', 'web-two'])
        // Already granted: shop is not offered a second time.
        ->and($options('web-one'))->toBe(["{$this->server->id}:root", "{$this->server->id}:vito"])
        ->and($options('web-two'))->toBe(["{$this->second->id}:root", "{$this->second->id}:vito", "{$this->second->id}:blog"])
        ->and($options('web-three'))->toBe(["{$this->third->id}:root", "{$this->third->id}:vito"])
        // Read without the page's script, a chosen entry names its server.
        ->and(($this->texts)($page, './/optgroup[@label="web-two"]/option', $form))->toBe(['web-two: root', 'web-two: vito', 'web-two: blog'])
        // What the page's script builds its two lists from: the server of each group, the user in each value.
        ->and($page->query('.//optgroup[@data-server="'.$this->second->id.'"]', $form)->length)->toBe(1)
        // A server that is not ready and a server of somebody else's project are not offered.
        ->and($form->textContent)->not->toContain('web-new')->not->toContain('theirs')
        ->and($notReady->exists && $foreign->exists)->toBeTrue();
});

test('the grant form grants with one field or with two, and only a user of the chosen server', function (): void {
    $url = Urls::to("keys/{$this->alice->id}/grants");

    // Without the page's script: one field, "server:user".
    $this->post($url, ['target' => "{$this->second->id}:blog"])->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status');
    // With it: the server, then the user.
    $this->post($url, ['server_id' => (string) $this->server->id, 'user' => 'shop'])->assertRedirect()->assertSessionHas('ssh-access.status');

    expect(Grant::query()->orderBy('id')->get()->map(fn (Grant $grant): array => [$grant->server_id, $grant->linux_user, $grant->status])->all())
        ->toBe([[$this->second->id, 'blog', Grant::ACTIVE], [$this->server->id, 'shop', Grant::ACTIVE]])
        ->and($this->remote->content($this->second, 'blog'))->toBe(sshaKey('alice', 'alice@laptop')."\n");

    // The user of one server on another, in both forms; nothing chosen; nonsense; a server one may not manage.
    $foreign = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id]);
    $this->post($url, ['target' => "{$this->server->id}:blog"])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['server_id' => (string) $this->third->id, 'user' => 'shop'])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['target' => ''])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, [])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['target' => "{$this->server->id}:root; reboot"])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['target' => 'x:root'])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['target' => ['a', 'list']])->assertRedirect()->assertSessionHas('ssh-access.error');
    $this->post($url, ['target' => "{$foreign->id}:root"])->assertNotFound();
    $this->post(Urls::to('keys/999999/grants'), ['target' => "{$this->server->id}:root"])->assertNotFound();

    expect(Grant::query()->count())->toBe(2)->and(Operation::query()->where('type', Operation::GRANT)->count())->toBe(2);
});

test('a key without any access has its card, and vito\'s own key is not offered for its server', function (): void {
    $vito = $this->manager->addKey($this->user, 'the panel', $this->server->sshKey()['public_key']);

    $page = ($this->document)();
    $alice = ($this->block)($page, $this->alice);
    $panel = ($this->block)($page, $vito);

    expect($alice->textContent)->toContain('No access yet')
        ->and($page->query('.//li', $alice)->length)->toBe(0)
        ->and(($this->texts)($page, './/form[@data-grant-form]//optgroup/@label', $alice))->toBe(['web-one', 'web-three', 'web-two'])
        ->and(($this->texts)($page, './/button', $alice))->toBe(['Delete key', 'Give access', 'All servers and sites', 'All servers and sites, also new ones'])
        // The login key of Vito for web-one can be granted elsewhere, never there.
        ->and(($this->texts)($page, './/form[@data-grant-form]//optgroup/@label', $panel))->toBe(['web-three', 'web-two'])
        ->and($panel->textContent)->toContain("Vito's own key on web-one.");

    $this->post(Urls::to("keys/{$vito->id}/grants"), ['target' => "{$this->server->id}:root"])->assertSessionHas('ssh-access.error');
    expect(Grant::query()->count())->toBe(0);
});

test('access an inspection found is shown and taken away like any other, one by one or for the whole key', function (): void {
    $bob = $this->manager->addKey($this->user, 'bob', sshaKey('bob'));
    $this->remote->put($this->server, 'root', sshaKey('alice')."\n".sshaKey('bob')."\n".sshaKey('stranger')."\n");
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n");
    $this->remote->put($this->second, 'blog', sshaKey('alice')."\n");
    $this->manager->grant($this->user, $this->alice, $this->second, 'root');
    $this->get(Urls::index())->assertOk();

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $rows = $page->query('.//li[@data-key-server]', $block);

    expect(($this->accounts)($page, $rows->item(0)))->toBe(['root' => 'root', 'shop' => 'shop'])
        ->and(($this->accounts)($page, $rows->item(1)))->toBe(['blog' => 'blog', 'root' => 'root'])
        ->and(($this->texts)($page, './/header//button', $block))->toBe(['Take all access away'])
        ->and($page->query('.//header//form/@data-confirm', $block)->item(0)->textContent)->toContain('out of 4 accounts')
        // Where it has access already, it is not offered a second time.
        ->and(($this->texts)($page, './/optgroup[@label="web-two"]/option/@value', $block))->toBe(["{$this->second->id}:vito"]);

    // One account, and nobody else's key in it.
    $this->post(Urls::to("servers/{$this->server->id}/remove"), ['key_id' => $this->alice->id, 'user' => 'root'])->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status');
    expect($this->remote->content($this->server, 'root'))->toBe(sshaKey('bob')."\n".sshaKey('stranger')."\n")
        ->and($this->remote->content($this->server, 'shop'))->toBe(sshaKey('alice')."\n");

    // One that does not get through says so, and can be pressed again.
    $this->remote->unreachable = true;
    $this->post(Urls::to("servers/{$this->server->id}/remove"), ['key_id' => $this->alice->id, 'user' => 'shop']);
    $this->remote->unreachable = false;
    $page = ($this->document)();
    $row = $page->query('.//li[@data-key-server]', ($this->block)($page, $this->alice))->item(0);
    expect(($this->accounts)($page, $row))->toBe(['shop' => 'shop could not be removed'])
        ->and($page->query('.//button', $row)->length)->toBe(1);

    // Given here after the inspection had read it, then taken away: nothing of it is left to see.
    $this->manager->grant($this->user, $bob, $this->server, 'root', adopt: true);
    $this->manager->revoke($this->user, Grant::query()->where('key_id', $bob->id)->sole()->load('key', 'server'));
    expect(($this->block)(($this->document)(), $bob)->textContent)->toContain('No access yet');
    $this->remote->put($this->server, 'root', sshaKey('bob')."\n".sshaKey('stranger')."\n");

    // The whole key, wherever its access came from.
    $this->post(Urls::to("keys/{$this->alice->id}/revoke-all"))->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status', fn (string $text): bool => str_contains($text, 'out of 3 accounts'));
    expect($this->remote->content($this->server, 'shop'))->toBe('')
        ->and($this->remote->content($this->second, 'blog'))->toBe('')
        ->and($this->remote->content($this->second, 'root'))->toBe('')
        ->and($this->remote->content($this->server, 'root'))->toBe(sshaKey('bob')."\n".sshaKey('stranger')."\n")
        ->and(Grant::query()->count())->toBe(0)
        ->and($bob->exists)->toBeTrue()
        ->and((string) $this->get(Urls::index())->getContent())->toContain('No access yet');
});

test('a server is only listed for itself when there is something to do about it', function (): void {
    Queue::fake();
    $this->remote->put($this->server, 'root', sshaKey('stranger')."\n".sshaKey('another')."\n");

    // Opening the page queues the first inspections. One of them gets through, one fails, one still waits.
    $this->get(Urls::index())->assertOk()->assertSee('Checking servers…');
    $run = fn (Server $server) => app()->call([new RunOperationJob(Operation::query()->where('server_id', $server->id)->sole()->id), 'handle']);
    $run($this->server);
    $this->remote->unreachable = true;
    $run($this->second);
    $this->remote->unreachable = false;

    $page = ($this->document)();
    $unknown = $page->query('//article[@data-unknown]')->item(0);
    $failed = $page->query('//article[@data-failed]')->item(0);

    expect(($this->texts)($page, './/li', $unknown))->toBe(['web-one 2 keys without a name Show'])
        ->and($page->query('.//a', $unknown)->item(0)->getAttribute('href'))->toBe(Urls::index(['server' => $this->server->id]))
        ->and(($this->texts)($page, './/li', $failed))->toHaveCount(1)
        ->and($failed->textContent)->toContain('web-two')->toContain('None of the 3 accounts could be read')->not->toContain('web-three')
        ->and($page->query('.//form', $failed)->item(0)->getAttribute('action'))->toBe(Urls::to("servers/{$this->second->id}/inspect"));

    $this->post(Urls::to("servers/{$this->second->id}/inspect"))->assertRedirect(Urls::index());
    expect(Operation::query()->where('server_id', $this->second->id)->where('status', Operation::QUEUED)->count())->toBe(1);
});

test('the filter narrows the blocks by key, owner, fingerprint or server, on the server and for the script', function (): void {
    $bob = $this->manager->addKey($this->user, 'bob', sshaKey('bob'));
    SshKey::query()->create(['user_id' => User::factory()->create(['name' => 'Carla Coder'])->id, 'name' => 'ci deploy', 'public_key' => sshaKey('deploy')]);
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $this->manager->grant($this->user, $bob, $this->second, 'blog');

    // With a handful of keys there is nothing to search.
    expect(($this->document)()->query('//form[@data-filter-form]')->length)->toBe(0);
    foreach (range(1, 6) as $number) {
        $this->manager->addKey($this->user, "zz {$number}", sshaKey("zz{$number}"));
    }
    $few = fn (array $names): array => array_values(array_filter($names, fn (string $name): bool => ! str_starts_with($name, 'zz ')));

    $page = ($this->document)();
    $deploy = AccessKey::query()->where('name', 'ci deploy')->sole();
    $form = $page->query('//form[@data-filter-form]')->item(0);
    $shown = fn (array $query): array => $few(($this->texts)(($this->document)($query), '//article[@data-key-block]//h3'));

    // What the script works on, and what the form sends where it does not run.
    expect($form->getAttribute('method'))->toBe('GET')
        ->and($form->getAttribute('role'))->toBe('search')
        ->and($page->query('.//input[@type="search" and @name="q" and @data-filter-input and @id="filter"]', $form)->length)->toBe(1)
        ->and(($this->texts)($page, './/label[@for="filter"]', $form))->toBe(['Search by key, owner or server'])
        ->and($page->query('.//button[@type="submit" and @data-filter-submit]', $form)->length)->toBe(1)
        ->and($page->query('//*[@data-filter-empty and @hidden]')->length)->toBe(1)
        ->and($page->query('//article[@data-key-block and @data-search]')->length)->toBe(9)
        ->and(($this->block)($page, $this->alice)->getAttribute('data-search'))->toContain('alice')->toContain('web-one')->toContain(mb_strtolower($this->alice->fingerprint))->not->toContain('web-two')
        ->and(($this->block)($page, $deploy)->getAttribute('data-search'))->toContain('ci deploy')->toContain('carla coder');

    // Sent to the server, as without the script.
    expect($shown([]))->toBe(['alice', 'bob', 'ci deploy'])
        ->and($shown(['q' => 'ALICE']))->toBe(['alice'])
        ->and($shown(['q' => 'carla']))->toBe(['ci deploy'])
        ->and($shown(['q' => substr($bob->fingerprint, 7, 12)]))->toBe(['bob'])
        ->and($shown(['q' => 'web-two']))->toBe(['bob'])
        ->and($shown(['q' => 'web-two alice']))->toBe([])
        ->and($shown(['q' => '  ']))->toBe(['alice', 'bob', 'ci deploy'])
        ->and($shown(['q' => ['a', 'list']]))->toBe(['alice', 'bob', 'ci deploy']);

    $filtered = ($this->document)(['q' => 'web-two']);

    expect($filtered->query('//input[@data-filter-input]')->item(0)->getAttribute('value'))->toBe('web-two')
        // What is done from a narrowed page comes back to it.
        ->and($filtered->query('//article[@data-key-block]//form[@data-grant-form]')->item(0)->getAttribute('action'))->toBe(Urls::to("keys/{$bob->id}/grants", ['q' => 'web-two']))
        ->and(($this->texts)(($this->document)(['q' => 'nobody']), '//*[@data-filter-empty and not(@hidden)]')[0])->toStartWith('No key matches.');

    $this->post(Urls::to("keys/{$bob->id}/grants", ['q' => 'web-two']), ['target' => "{$this->second->id}:root"])->assertRedirect(Urls::index(['q' => 'web-two']));
});
