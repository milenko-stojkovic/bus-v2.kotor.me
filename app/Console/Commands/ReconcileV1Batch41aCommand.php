<?php

namespace App\Console\Commands;

use App\Services\Reservation\HistoricalAttributionBatch41aReconcile;
use Illuminate\Console\Command;
use Throwable;

/**
 * Read-only reconciliation of one Batch 4.1a approval. Not scheduled. No write mode.
 */
class ReconcileV1Batch41aCommand extends Command
{
    protected $signature = 'reservations:reconcile-v1-batch41a
        {approval : Approval artifact with its .sha256 sidecar}';

    protected $description = 'Read-only reconciliation of one approved V1 batch 4.1a scope. Writes nothing to the database.';

    public function handle(HistoricalAttributionBatch41aReconcile $reconcile): int
    {
        $approval = $this->argument('approval');
        if (! is_string($approval) || ! is_file($approval)) {
            $this->error('The approval artifact was not found.');

            return self::FAILURE;
        }

        try {
            $result = $reconcile->compare($approval);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('Mode: reconcile');
        $this->line('Frozen candidates in this approval and its deferred groups: '.$result['frozen_candidates']);
        $this->line('Approved: '.$result['approved']);
        $this->line('Active Batch 4.1a: '.$result['active_batch41a']);
        $this->line('Pending: '.$result['pending']);
        $this->line('Already done: '.$result['already_done']);
        $this->line('Rejected: '.$result['rejected']);
        $this->line('Manual review: '.$result['manual_review']);
        $this->line('Changed since freeze: '.$result['changed_since_freeze']);
        $this->line('Problems: '.$result['problems']);
        $this->line('Deferred reservations: '.$result['deferred_reservations']);
        $this->line('Active Batch 1: '.$result['batch1_active']);
        $this->line('Active Batch 2: '.$result['batch2_active']);
        $this->line('Active Batch 3: '.$result['batch3_active']);
        $this->line('No reservation or audit row was written.');

        return self::SUCCESS;
    }
}
