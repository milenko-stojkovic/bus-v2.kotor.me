<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Services\Reservation\HistoricalAttributionBatch41aApproval;
use Illuminate\Console\Command;
use Throwable;

/**
 * Record the owner-approved Batch 4.1a scope. Not scheduled. Writes no database rows.
 */
class ApproveV1Batch41aCommand extends Command
{
    protected $signature = 'reservations:approve-v1-batch41a
        {--package= : Frozen package directory outside this repository}
        {--decision= : Owner scope JSON outside the frozen package}
        {--confirm= : APPROVE-V1-BATCH-41A}
        {--admin-id= : admins.id with admin_access}
        {--out= : New approval artifact outside the repository and the package}';

    protected $description = 'Approve the explicit Batch 4.1a scope. Writes nothing to the database.';

    public function handle(HistoricalAttributionBatch41aApproval $approval): int
    {
        $package = $this->option('package');
        $decision = $this->option('decision');
        $out = $this->option('out');
        $confirm = $this->option('confirm');
        if (! is_string($package) || trim($package) === '' || ! is_string($decision) || trim($decision) === '' || ! is_string($out) || trim($out) === '' || ! is_string($confirm)) {
            $this->error('Pass --package, --decision, --confirm, --admin-id, and --out.');

            return self::FAILURE;
        }
        $actor = $this->actor();
        if ($actor === null) {
            $this->error('Pass --admin-id for an existing admin with admin_access.');

            return self::FAILURE;
        }

        try {
            $result = $approval->approve(trim($package), trim($decision), trim($out), $confirm, $actor, true);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('Mode: approve');
        $this->line('Groups: '.$result['groups']);
        $this->line('Reservations: '.$result['reservations']);
        $this->line('Approval: '.$result['path']);
        $this->line('SHA-256: '.$result['sha256']);
        $this->line('No reservation or audit row was written.');

        return self::SUCCESS;
    }

    private function actor(): ?Admin
    {
        $id = $this->option('admin-id');
        if (! is_string($id) && ! is_int($id)) {
            return null;
        }
        if (preg_match('/^[1-9][0-9]*$/', (string) $id) !== 1) {
            return null;
        }
        $admin = Admin::query()->find((int) $id);

        return $admin instanceof Admin && $admin->admin_access === true ? $admin : null;
    }
}
