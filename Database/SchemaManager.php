<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The plugin's own tables. A plugin has no migrations Vito would run, so they are created where they are missing.
 *
 * Nothing here touches Vito's `ssh_keys` and `server_ssh_keys`: the plugin keeps its own books, with one row per
 * key, server and Linux user, which is what Vito's table cannot hold.
 */
class SchemaManager
{
    public const string KEYS = 'ssh_access_keys';

    public const string GRANTS = 'ssh_access_grants';

    public const string OPERATIONS = 'ssh_access_operations';

    public const string INSPECTIONS = 'ssh_access_inspections';

    public const string EVENTS = 'ssh_access_events';

    /** Checked once per process: this runs on every request of the plugin. */
    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (! Schema::hasTable(self::KEYS)) {
            Schema::create(self::KEYS, function (Blueprint $table): void {
                $table->id();
                // Whose key it is or what it is for: "alice", "deploy from CI".
                $table->string('name');
                $table->string('type');
                $table->text('material');
                $table->string('comment')->default('');
                // A key is the same key whatever it is called, so it can be there only once.
                $table->string('fingerprint')->unique();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable(self::GRANTS)) {
            Schema::create(self::GRANTS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('key_id');
                $table->unsignedBigInteger('server_id')->index();
                $table->string('linux_user');
                // pending, active, failed, removing
                $table->string('status')->default('pending')->index();
                $table->text('last_error')->nullable();
                $table->unsignedBigInteger('granted_by')->nullable();
                // When the server last confirmed that the key is in the account.
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();
                $table->unique(['key_id', 'server_id', 'linux_user']);
            });
        }

        if (! Schema::hasTable(self::OPERATIONS)) {
            Schema::create(self::OPERATIONS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('server_id');
                // grant, revoke, remove (a key that has no grant), inspect
                $table->string('type');
                $table->unsignedBigInteger('grant_id')->nullable()->index();
                $table->unsignedBigInteger('key_id')->nullable();
                $table->string('linux_user')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                // queued, running, done, failed
                $table->string('status')->default('queued');
                $table->text('result')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['server_id', 'status']);
            });
        }

        if (! Schema::hasTable(self::INSPECTIONS)) {
            Schema::create(self::INSPECTIONS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('server_id')->unique();
                // Per account what its authorized_keys holds.
                $table->longText('accounts')->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable(self::EVENTS)) {
            Schema::create(self::EVENTS, function (Blueprint $table): void {
                $table->id();
                // Who asked for it. Names are written down as they were: the trail has to stay readable after a
                // user, a key or a server is gone.
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->string('action')->index();
                $table->unsignedBigInteger('key_id')->nullable();
                $table->string('key_name')->nullable();
                $table->string('fingerprint')->nullable();
                $table->unsignedBigInteger('server_id')->nullable()->index();
                $table->string('server_name')->nullable();
                $table->unsignedBigInteger('project_id')->nullable()->index();
                $table->string('linux_user')->nullable();
                $table->text('detail')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }

        // Columns that came with later versions. A plugin has no migrations Vito would run on an update, so the
        // tables are brought up to date here.
        if (! Schema::hasColumn(self::KEYS, 'vito_key_id')) {
            Schema::table(self::KEYS, function (Blueprint $table): void {
                // The row of Vito's own `ssh_keys` this key is taken over from, while that row exists.
                $table->unsignedBigInteger('vito_key_id')->nullable()->index();
                // What Vito calls the key and who it belongs to there, as last seen.
                $table->string('vito_name')->nullable();
                $table->string('vito_owner')->nullable();
            });
        }

        if (! Schema::hasColumn(self::KEYS, 'default_since')) {
            Schema::table(self::KEYS, function (Blueprint $table): void {
                // A default key is given to new servers and sites by itself, on behalf of this person.
                $table->timestamp('default_since')->nullable();
                $table->unsignedBigInteger('default_by')->nullable();
            });
        }

        if (! Schema::hasColumn(self::INSPECTIONS, 'vito_keys')) {
            Schema::table(self::INSPECTIONS, function (Blueprint $table): void {
                // What Vito's own keys for the server were at the look; when they change, the server is looked at again.
                $table->string('vito_keys', 40)->nullable();
            });
        }

        self::$ready = true;
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        // The books say which keys the plugin put on which server. They are only dropped when that is asked for;
        // the keys on the servers stay where they are either way.
        if ((bool) config('ssh-access.drop_tables_on_uninstall', false)) {
            foreach ([self::KEYS, self::GRANTS, self::OPERATIONS, self::INSPECTIONS, self::EVENTS] as $table) {
                Schema::dropIfExists($table);
            }

            self::$ready = false;
        }
    }
}
