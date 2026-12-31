<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Console;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Manager;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Console\Command;

class KeepUpCommand extends Command
{
    protected $signature = 'ssh-access:keep-up';

    protected $description = 'Give the default SSH keys access to servers and sites that were added, end access to accounts that are gone, and look at servers again whose Vito keys changed';

    public function handle(Everywhere $everywhere, Manager $manager): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $this->info("{$everywhere->forgetGone()} accesses to accounts that are gone are being ended.");
        $this->info("Default keys are on their way to {$everywhere->keepUp()} new accounts.");
        $this->info("{$manager->inspectWhereVitoKeysChanged()} servers are looked at again because Vito changed its own keys for them.");

        return self::SUCCESS;
    }
}
