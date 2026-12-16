<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\Console;

use App\Vito\Plugins\Wrklst\VitoSshAccess\Access\Everywhere;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Database\SchemaManager;
use Illuminate\Console\Command;

class KeepUpCommand extends Command
{
    protected $signature = 'ssh-access:keep-up';

    protected $description = 'Give the default SSH keys access to servers and sites that were added, and end access to accounts that are gone';

    public function handle(Everywhere $everywhere): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $this->info("{$everywhere->forgetGone()} accesses to accounts that are gone are being ended.");
        $this->info("Default keys are on their way to {$everywhere->keepUp()} new accounts.");

        return self::SUCCESS;
    }
}
