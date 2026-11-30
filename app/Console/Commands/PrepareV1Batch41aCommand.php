<?php

namespace App\Console\Commands;

use App\Services\Reservation\HistoricalAttributionBatch41aPreparer;
use Illuminate\Console\Command;
use Throwable;

/**
 * Freeze warning-free Batch 4.1 groups for later human review.
 * Not scheduled. No approval, execute, rollback, or database write.
 */
class PrepareV1Batch41aCommand extends Command
{
    protected $signature = 'reservations:prepare-v1-batch41a
        {--out= : Empty existing directory outside this repository and the public document root}';

    protected $description = 'Prepare a frozen, read-only V1 batch 4.1a candidate package. Writes nothing to the database.';

    public function handle(HistoricalAttributionBatch41aPreparer $preparer): int
    {
        $out = $this->option('out');
        if (! is_string($out) || trim($out) === '') {
            $this->error('Pass --out with an empty directory outside the repository and the public document root.');

            return self::FAILURE;
        }

        try {
            $result = $preparer->prepare(trim($out));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('V1 Batch 4.1a candidate package, read-only.');
        $this->line('No reservation, user, vehicle, or audit row was written.');
        $this->line('This package is not approval and authorizes no attribution.');
        $this->line('Batch 4.1 reservations: '.$result['batch41_reservations']);
        $this->line('Batch 4.1 groups: '.$result['batch41_groups']);
        $this->line('Batch 4.1a groups: '.$result['groups']);
        $this->line('Batch 4.1a reservations: '.$result['reservations']);
        $this->line('Batch 4.1b groups: '.$result['deferred_groups']);
        $this->line('Batch 4.1b reservations: '.$result['deferred_reservations']);
        $this->line('Distinct proposed users: '.$result['distinct_users']);
        $this->line('Batch 4.1a counts match the prior snapshot: '.($result['baseline_matches'] ? 'yes' : 'no'));
        $this->line('Manifest: '.$result['manifest']);
        foreach ($result['files'] as $name => $hash) {
            $this->line($name.' sha256: '.$hash);
        }

        return self::SUCCESS;
    }
}
