<?php

namespace App\Console\Commands;

use App\Services\Payments\NomodGateway;
use App\Services\Payments\PaymentException;
use Illuminate\Console\Command;

/** Shows why Nomod accepts or rejects checkouts. Never prints the API key. */
class DiagnosePayments extends Command
{
    protected $signature = 'payments:diagnose';

    protected $description = 'Create and delete a test Nomod checkout (no charge) and show the gateway answer';

    public function handle(NomodGateway $nomod): int
    {
        $this->line('Active provider: ' . config('payments.provider'));

        try {
            $r = $nomod->diagnose();
        } catch (PaymentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (!$r['ok']) {
            $this->error("Nomod rejected the checkout. HTTP {$r['http_status']} | {$r['error_code']} | {$r['error_message']}");

            return self::FAILURE;
        }

        $this->info('OK: Nomod accepted the checkout. Payments are working.');
        if (!$r['deleted']) {
            $this->warn('The test checkout could not be deleted; it expires on its own and nobody was charged.');
        }

        return self::SUCCESS;
    }
}
