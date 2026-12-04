<?php

namespace App\Console\Commands;

use App\Services\Billing\AccessLevelService;
use Illuminate\Console\Command;

class ReevaluateAccessLevelsCommand extends Command
{
    protected $signature = 'billing:reevaluate';

    protected $description = 'Reavalia o nível de acesso de cada workspace pela inadimplência e avisa a renovação (spec 025)';

    public function handle(AccessLevelService $service): int
    {
        $count = $service->reevaluateAll();

        $this->info("Workspaces reavaliados: {$count}.");

        return self::SUCCESS;
    }
}
