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
use App\Vito\Plugins\Wrklst\VitoSshAccess\Support\KeyBlocks;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

afterEach(function (): void {
    sshaRemoveDirectory($this->remote->root);
});

test('servers are rows and never columns, however many there are', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $columns = fn (DOMXPath $page): array => ($this->texts)($page, '//th[@scope="col"]');
    $before = $columns(($this->document)());

    foreach (range(1, 25) as $number) {
        $server = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => "node-{$number}"]);
        $number <= 3 && $this->manager->grant($this->user, $this->alice, $server, 'root');
    }

    $page = ($this->document)();
    $after = $columns($page);

    // 28 servers, and the page has the same columns as with three: no column belongs to a server.
    expect($after)->toBe($before)
        ->and(implode(' ', $after))->not->toContain('web-one')->not->toContain('node-')
        ->and($page->query('//tr[@data-server-row]')->length)->toBe(28)
        ->and($page->query('//tr[@data-key-server]', ($this->block)($page, $this->alice))->length)->toBe(4)
        // Every table is one that takes the width of the page; nothing scrolls sideways in a box of its own.
        ->and($page->query('//table[not(contains(@class, "list"))]')->length)->toBe(0)
        ->and($page->query('//*[contains(concat(" ", @class, " "), " scroll ")]')->length)->toBe(0)
        // The table of a key has two columns, whatever the number of servers.
        ->and($page->query('.//thead//th', ($this->block)($page, $this->alice))->length)->toBe(2);
});

test('a key with grants on two servers shows two rows with the right users and states', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $this->manager->grant($this->user, $this->alice, $this->server, 'root');
    $this->remote->unreachable = true;
    $this->manager->grant($this->user, $this->alice, $this->second, 'blog');
    $this->remote->unreachable = false;

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $rows = $page->query('.//tr[@data-key-server]', $block);

    expect($rows->length)->toBe(2)
        ->and($rows->item(0)->getAttribute('data-key-server'))->toBe((string) $this->server->id)
        ->and(($this->texts)($page, './/th[@scope="row"]/a', $rows->item(0)))->toBe(['web-one'])
        ->and($page->query('.//th[@scope="row"]/a', $rows->item(0))->item(0)->getAttribute('href'))->toBe(Urls::index(['server' => $this->server->id]))
        ->and(($this->texts)($page, './/div[contains(@class, "grant")]/code', $rows->item(0)))->toBe(['root', 'shop'])
        ->and(($this->texts)($page, './/span[contains(@class, "badge")]', $rows->item(0)))->toBe(['Active', 'Active'])
        ->and(($this->texts)($page, './/button', $rows->item(0)))->toBe(['Revoke', 'Revoke'])
        ->and(($this->texts)($page, './/th[@scope="row"]/a', $rows->item(1)))->toBe(['web-two'])
        ->and(($this->texts)($page, './/div[contains(@class, "grant")]/code', $rows->item(1)))->toBe(['blog'])
        ->and(($this->texts)($page, './/span[contains(@class, "badge")]', $rows->item(1)))->toBe(['Failed'])
        ->and(($this->texts)($page, './/span[contains(@class, "error-text")]', $rows->item(1))[0])->toContain('could not be reached')
        ->and(($this->texts)($page, './/button', $rows->item(1)))->toBe(['Revoke', 'Try again'])
        ->and(($this->texts)($page, './/*[@data-key-summary]', $block))->toBe(['Access to 3 accounts on 2 servers.'])
        ->and(($this->texts)($page, './/h3', $block))->toBe(['alice'])
        ->and($block->textContent)->toContain('Added here')->toContain('alice@laptop')->toContain($this->alice->fingerprint)->toContain('ssh-ed25519');
});

test('the states of a grant read as what they are: pending, missing, removal failed', function (): void {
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
    $rows = $page->query('.//tr[@data-key-server]', ($this->block)($page, $this->alice));
    $states = fn (int $row): array => array_combine(
        ($this->texts)($page, './/div[contains(@class, "grant")]/code', $rows->item($row)),
        ($this->texts)($page, './/span[contains(@class, "badge")]', $rows->item($row)),
    );

    expect($rows->length)->toBe(3)
        ->and($states(0))->toBe(['root' => 'Active', 'shop' => 'Missing'])
        ->and(($this->texts)($page, './/button', $rows->item(0)))->toBe(['Revoke', 'Put the key back', 'Revoke'])
        // web-three: on its way, nothing to press until the server answered.
        ->and($states(1))->toBe(['root' => 'Pending'])
        ->and(($this->texts)($page, './/button', $rows->item(1)))->toBe([])
        ->and($states(2))->toBe(['blog' => 'Removal failed'])
        ->and(($this->texts)($page, './/span[contains(@class, "error-text")]', $rows->item(2))[0])->toContain('could not be reached')
        ->and(($this->texts)($page, './/button', $rows->item(2)))->toBe(['Try again']);
});

test('a server on which the key has nothing is not a row, but is offered in the grant form with its own users only', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $notReady = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-new', 'status' => ServerStatus::INSTALLING]);
    $foreign = Server::factory()->create(['user_id' => User::factory()->create()->id, 'project_id' => Project::factory()->create()->id, 'name' => 'theirs']);

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $form = $page->query('.//form[@data-grant-form]', $block)->item(0);
    $options = fn (string $server): array => ($this->texts)($page, './/optgroup[@label="'.$server.'"]/option/@value', $form);

    expect(($this->texts)($page, './/tr[@data-key-server]/th/a', $block))->toBe(['web-one'])
        ->and($form->getAttribute('action'))->toBe(Urls::to("keys/{$this->alice->id}/grants"))
        ->and($form->getAttribute('method'))->toBe('POST')
        ->and(($this->texts)($page, './/label', $form))->toBe(['Grant access'])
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

test('a key with nothing anywhere still has its block with the grant form, and vito\'s own key is not offered for its server', function (): void {
    $vito = $this->manager->addKey($this->user, 'the panel', $this->server->sshKey()['public_key']);

    $page = ($this->document)();
    $alice = ($this->block)($page, $this->alice);
    $panel = ($this->block)($page, $vito);

    expect(($this->texts)($page, './/*[@data-key-summary]', $alice))->toBe(['No access anywhere.'])
        ->and($page->query('.//table', $alice)->length)->toBe(0)
        ->and(($this->texts)($page, './/form[@data-grant-form]//optgroup/@label', $alice))->toBe(['web-one', 'web-three', 'web-two'])
        ->and(($this->texts)($page, './/button', $alice))->toBe(['Delete key', 'Grant'])
        // The login key of Vito for web-one can be granted elsewhere, never there.
        ->and(($this->texts)($page, './/form[@data-grant-form]//optgroup/@label', $panel))->toBe(['web-three', 'web-two'])
        ->and($panel->textContent)->toContain('Not offered on web-one: there it is the key Vito itself logs in with');

    $this->post(Urls::to("keys/{$vito->id}/grants"), ['target' => "{$this->server->id}:root"])->assertSessionHas('ssh-access.error');
    expect(Grant::query()->count())->toBe(0);
});

test('what an inspection found without a grant is a row of the key, adopted one by one or for the whole key', function (): void {
    $bob = $this->manager->addKey($this->user, 'bob', sshaKey('bob'));
    $theirs = SshKey::query()->create(['user_id' => $this->user->id, 'name' => 'carol', 'public_key' => sshaKey('carol')]);
    DB::table('server_ssh_keys')->insert(['server_id' => $this->third->id, 'ssh_key_id' => $theirs->id, 'status' => 'added', 'user' => 'root', 'created_at' => now(), 'updated_at' => now()]);
    $this->remote->put($this->server, 'root', sshaKey('alice')."\n".sshaKey('bob')."\n".sshaKey('stranger')."\n");
    $this->remote->put($this->server, 'shop', sshaKey('alice')."\n");
    $this->remote->put($this->second, 'blog', sshaKey('alice')."\n");
    $this->manager->grant($this->user, $this->alice, $this->second, 'root');
    $this->get(Urls::index())->assertOk();

    $page = ($this->document)();
    $block = ($this->block)($page, $this->alice);
    $rows = $page->query('.//tr[@data-key-server]', $block);
    $carol = ($this->block)($page, AccessKey::query()->where('name', 'carol')->sole());

    expect(($this->texts)($page, './/*[@data-key-summary]', $block))->toBe(['Access to 1 account on 1 server, found without a grant in 3 accounts.'])
        ->and(($this->texts)($page, './/div[contains(@class, "found")]/code', $rows->item(0)))->toBe(['root', 'shop'])
        ->and(($this->texts)($page, './/span[contains(@class, "badge")]', $rows->item(0)))->toBe(['There, not granted here', 'There, not granted here'])
        ->and(($this->texts)($page, './/button', $rows->item(0)))->toBe(['Adopt', 'Adopt'])
        // On web-two: a grant, and beside it another account the key is in without one.
        ->and(($this->texts)($page, './/div[contains(@class, "grant")]/code', $rows->item(1)))->toBe(['root', 'blog'])
        ->and(($this->texts)($page, './/span[contains(@class, "badge")]', $rows->item(1)))->toBe(['Active', 'There, not granted here'])
        ->and(($this->texts)($page, './/header//button', $block))->toBe(['Adopt all found (3)', 'Revoke everywhere'])
        ->and(($this->texts)($page, './/header//button', ($this->block)($page, $bob)))->toBe(['Adopt all found (1)', 'Delete key'])
        ->and($this->get(Urls::index())->getContent())->toContain('Adopt all found (4)')
        // Vito's record alone makes a row with the hint, and nothing to adopt.
        ->and(($this->texts)($page, './/tr[@data-key-server]/th/a', $carol))->toBe(['web-three'])
        ->and($carol->textContent)->toContain("Vito's SSH Keys page lists it on this server.")->toContain('did not find it in any account')->toContain("From Vito's SSH keys of Olive Owner")
        ->and(($this->texts)($page, './/*[@data-key-summary]', $carol))->toBe(['No access anywhere.'])
        ->and(($this->texts)($page, './/header//button', $carol))->toBe([]);

    // The whole key: alice everywhere she was found, and nobody else.
    $this->post(Urls::to("keys/{$this->alice->id}/adopt-all"))->assertRedirect(Urls::index())->assertSessionHas('ssh-access.status', fn (string $text): bool => str_starts_with($text, '3 keys in accounts are taken over'));

    expect(Grant::query()->orderBy('server_id')->orderBy('linux_user')->get()->map(fn (Grant $grant): array => [$grant->key_id, $grant->server_id, $grant->linux_user, $grant->status])->all())->toBe([
        [$this->alice->id, $this->server->id, 'root', Grant::ACTIVE],
        [$this->alice->id, $this->server->id, 'shop', Grant::ACTIVE],
        [$this->alice->id, $this->second->id, 'blog', Grant::ACTIVE],
        [$this->alice->id, $this->second->id, 'root', Grant::ACTIVE],
    ])
        ->and($this->remote->content($this->server, 'root'))->toBe(sshaKey('alice')."\n".sshaKey('bob')."\n".sshaKey('stranger')."\n");

    $this->post(Urls::to('keys/999999/adopt-all'))->assertNotFound();
});

test('the servers have a list of their own with the state of their inspection, their unknown keys and their grants', function (): void {
    Queue::fake();
    $this->remote->put($this->server, 'root', sshaKey('stranger')."\n".sshaKey('another')."\n");
    $notReady = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'web-new', 'status' => ServerStatus::INSTALLING]);

    // Opening the page queues the first inspections. One of them gets through, one fails, one still waits.
    $this->get(Urls::index())->assertOk();
    $run = fn (Server $server) => app()->call([new RunOperationJob(Operation::query()->where('server_id', $server->id)->sole()->id), 'handle']);
    $run($this->server);
    $this->remote->unreachable = true;
    $run($this->second);
    $this->remote->unreachable = false;
    Grant::query()->create(['key_id' => $this->alice->id, 'server_id' => $this->server->id, 'linux_user' => 'shop', 'status' => Grant::ACTIVE]);

    $page = ($this->document)();
    $list = $page->query('//section[@data-server-list]')->item(0);
    $row = fn (Server $server): DOMNode => $page->query('.//tr[@data-server-row="'.$server->id.'"]', $list)->item(0);
    $cell = fn (Server $server, string $label): string => ($this->texts)($page, './/td[@data-label="'.$label.'"]', $row($server))[0];

    expect(($this->texts)($page, './/thead//th', $list))->toBe(['Server', 'Inspection', 'Unknown keys', 'Grants', 'Inspect'])
        // "Inspect all servers" is there once, at the head of the list.
        ->and(($this->texts)($page, '//button[normalize-space()="Inspect all servers"]'))->toHaveCount(1)
        ->and(($this->texts)($page, './/div[contains(@class, "section-head")]//button', $list))->toBe(['Inspect all servers'])
        ->and(($this->texts)($page, './/tbody//th/a', $list))->toBe(['web-new', 'web-one', 'web-three', 'web-two'])
        ->and($page->query('.//div[contains(@class, "section-head")]//form', $list)->item(0)->getAttribute('action'))->toBe(Urls::to('inspect'))
        ->and($cell($this->server, 'Inspection'))->toStartWith('Inspected ')
        ->and($cell($this->server, 'Unknown keys'))->toBe('2 unknown keys')
        ->and($page->query('.//td[@data-label="Unknown keys"]/a', $row($this->server))->item(0)->getAttribute('href'))->toBe(Urls::index(['server' => $this->server->id]))
        ->and($cell($this->server, 'Grants'))->toBe('1')
        ->and($page->query('.//form', $row($this->server))->item(0)->getAttribute('action'))->toBe(Urls::to("servers/{$this->server->id}/inspect"))
        ->and(($this->texts)($page, './/button', $row($this->server)))->toBe(['Inspect now'])
        ->and($cell($this->second, 'Inspection'))->toContain('Inspection failed')->toContain('Not inspected yet')->toContain('None of the 3 accounts could be read')
        ->and($cell($this->second, 'Unknown keys'))->toBe('–')
        ->and($cell($this->second, 'Grants'))->toBe('0')
        ->and($cell($this->third, 'Inspection'))->toContain('Inspection waits for its turn')
        ->and($page->query('.//button[@disabled]', $row($this->third))->length)->toBe(1)
        // Nothing can be asked of a server that is not ready.
        ->and($cell($notReady, 'Inspection'))->toBe('Not inspected yet')
        ->and($page->query('.//form', $row($notReady))->length)->toBe(0)
        // The line above the keys tells in short how the servers stand, and leads to the list.
        ->and(($this->texts)($page, '//*[@data-server-summary]')[0])->toContain('4 servers, 4 to look at')->toContain('last inspection')
        ->and($page->query('//*[@data-server-summary]/a[@href="#servers"]')->length)->toBe(1)
        ->and($page->query('//section[@data-server-list]//*[@id="servers"]')->length)->toBe(1);

    // "Inspect now" in the list comes back to the list.
    $this->post(Urls::to("servers/{$this->second->id}/inspect"))->assertRedirect(Urls::index());
    expect(Operation::query()->where('server_id', $this->second->id)->where('status', Operation::QUEUED)->count())->toBe(1);
});

test('the keys come first and the list of servers after them, with a line above the keys that leads there', function (): void {
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $html = (string) $this->get(Urls::index())->assertOk()->getContent();
    $page = ($this->document)();

    expect(strpos($html, 'data-server-summary'))->toBeLessThan(strpos($html, 'data-key-block'))
        ->and(strpos($html, 'data-key-block'))->toBeLessThan(strpos($html, 'data-server-list'))
        ->and(($this->texts)($page, '//*[@data-server-summary]')[0])->toContain('3 servers')->toContain('last inspection')->not->toContain('to look at')
        ->and(($this->texts)($page, '//h2'))->toBe(['Keys', 'Servers', 'Add a key']);
});

test('the filter narrows the blocks by key, owner, fingerprint or server, on the server and for the script', function (): void {
    $bob = $this->manager->addKey($this->user, 'bob', sshaKey('bob'));
    SshKey::query()->create(['user_id' => User::factory()->create(['name' => 'Carla Coder'])->id, 'name' => 'ci deploy', 'public_key' => sshaKey('deploy')]);
    $this->manager->grant($this->user, $this->alice, $this->server, 'shop');
    $this->manager->grant($this->user, $bob, $this->second, 'blog');

    $page = ($this->document)();
    $deploy = AccessKey::query()->where('name', 'ci deploy')->sole();
    $form = $page->query('//form[@data-filter-form]')->item(0);
    $shown = fn (array $query): array => ($this->texts)(($this->document)($query), '//article[@data-key-block]//h3');

    // What the script works on, and what the form sends where it does not run.
    expect($form->getAttribute('method'))->toBe('GET')
        ->and($form->getAttribute('role'))->toBe('search')
        ->and($page->query('.//input[@type="search" and @name="q" and @data-filter-input and @id="filter"]', $form)->length)->toBe(1)
        ->and(($this->texts)($page, './/label[@for="filter"]', $form))->toBe(['Filter keys by name, owner, fingerprint or server'])
        ->and($page->query('.//button[@type="submit" and @data-filter-submit]', $form)->length)->toBe(1)
        ->and($page->query('//*[@data-filter-count and @role="status"]')->length)->toBe(1)
        ->and($page->query('//*[@data-filter-empty and @hidden]')->length)->toBe(1)
        ->and($page->query('//article[@data-key-block and @data-search]')->length)->toBe(3)
        ->and(($this->block)($page, $this->alice)->getAttribute('data-search'))->toContain('alice')->toContain('web-one')->toContain(mb_strtolower($this->alice->fingerprint))->not->toContain('web-two')
        ->and(($this->block)($page, $deploy)->getAttribute('data-search'))->toContain('ci deploy')->toContain('carla coder')
        ->and(($this->texts)($page, '//*[@data-filter-count]'))->toBe(['3 keys.']);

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

    expect(($this->texts)($filtered, '//*[@data-filter-count]'))->toBe(['1 of 3 keys match "web-two".'])
        ->and($filtered->query('//input[@data-filter-input]')->item(0)->getAttribute('value'))->toBe('web-two')
        // What is done from a narrowed page comes back to it; the list of servers is not narrowed.
        ->and($filtered->query('//article[@data-key-block]//form[@data-grant-form]')->item(0)->getAttribute('action'))->toBe(Urls::to("keys/{$bob->id}/grants", ['q' => 'web-two']))
        ->and($filtered->query('//tr[@data-server-row]')->length)->toBe(3)
        ->and(($this->texts)(($this->document)(['q' => 'nobody']), '//*[@data-filter-empty and not(@hidden)]')[0])->toStartWith('No key matches.');

    $this->post(Urls::to("keys/{$bob->id}/grants", ['q' => 'web-two']), ['target' => "{$this->second->id}:root"])->assertRedirect(Urls::index(['q' => 'web-two']));

    expect(KeyBlocks::summary(4, 3, 2))->toBe('Access to 4 accounts on 3 servers, found without a grant in 2 accounts.')
        ->and(KeyBlocks::summary(0, 0, 1, 2))->toBe('Found without a grant in 1 account, 2 grants on servers you cannot see here.');
});
