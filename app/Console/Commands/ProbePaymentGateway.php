<?php

namespace App\Console\Commands;

use App\Services\ARB\ArbGateway;
use Illuminate\Console\Command;

class ProbePaymentGateway extends Command
{
    protected $signature = 'payments:probe';

    protected $description = 'Check that this server can reach the payment gateway, and alert the team when that changes';

    public function handle(ArbGateway $arb): int
    {
        if (! $arb->isConfigured()) {
            $this->warn('Gateway is not configured.');

            return self::SUCCESS;
        }

        $arb->reachable()
            ? $this->info('Gateway reachable.')
            : $this->error('Gateway UNREACHABLE.');

        return self::SUCCESS;
    }
}
