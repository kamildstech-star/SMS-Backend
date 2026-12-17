<?php

namespace App\Console\Commands;

use App\Domain\Portal\PortalNotifications;
use Illuminate\Console\Command;

final class PublishPortalNotifications extends Command
{
    protected $signature = 'portal:publish-in-app {--limit=100}';

    protected $description = 'Publish queued notices to the authorized internal portal feed only';

    public function handle(PortalNotifications $notifications): int
    {
        $count = $notifications->publishInApp((int) $this->option('limit'));
        $this->info($count.' in-app event(s) became available. No external providers were contacted.');

        return self::SUCCESS;
    }
}
