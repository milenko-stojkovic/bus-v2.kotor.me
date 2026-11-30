<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Services\Reservation\HistoricalAttributionBatch41aCatalog;
use App\Services\Reservation\HistoricalAttributionBatch41aReport;
use App\Services\Reservation\HistoricalAttributionBatch41aWriter;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Preflight or apply one approved Batch 4.1a artifact. A normal invocation does not write.
 * Not scheduled.
 */
class ApplyV1Batch41aCommand extends Command
{
    protected $signature = 'reservations:apply-v1-batch41a
        {approval : Approval artifact with its .sha256 sidecar}
        {--report= : Outcome CSV written outside this repository and the frozen package}
        {--execute : Attribute or reverse. Refused unless --confirm matches the operation.}
        {--confirm= : APPLY-V1-BATCH-41A or ROLLBACK-V1-BATCH-41A}
        {--admin-id= : admins.id with admin_access, and the admin recorded on the approval}
        {--limit= : Maximum new attributions or reversals for this invocation, from 1 to 50}
        {--attempts= : Maximum classification reads for a write, from 1 to 50. Defaults to --limit}
        {--rollback : Reverse active Batch 4.1a audits whose reservation ids are in this approval}';

    protected $description = 'Preflight or apply one approved V1 batch 4.1a file. Does not write unless --execute and the matching confirm value are both present.';

    public function handle(HistoricalAttributionBatch41aWriter $writer, HistoricalAttributionBatch41aReport $reportWriter): int
    {
        $approval = $this->argument('approval');
        $report = $this->option('report');
        if (! is_string($approval) || ! is_file($approval)) {
            $this->error('The approval artifact was not found.');

            return self::FAILURE;
        }
        $packageDirectory = '';
        $decoded = json_decode((string) file_get_contents($approval), true);
        if (is_array($decoded)) {
            $packageDirectory = (string) ($decoded['package_directory'] ?? '');
        }
        if (! is_string($report) || trim($report) === '' || ! HistoricalAttributionBatch41aCatalog::newPrivateFile(trim($report), $packageDirectory)) {
            $this->error('The report path must be a new file in an existing directory outside the repository, the public document root, and the frozen package.');

            return self::FAILURE;
        }
        $report = trim($report);
        if (HistoricalAttributionBatch41aCatalog::normalize($approval) === HistoricalAttributionBatch41aCatalog::normalize($report)) {
            $this->error('The report path must not be the approval artifact.');

            return self::FAILURE;
        }

        try {
            $limit = $this->boundedOption('limit');
            $attempts = $this->boundedOption('attempts');
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('rollback')) {
            return $this->runRollback($writer, $reportWriter, $approval, $report, $limit);
        }
        if ((bool) $this->option('execute')) {
            return $this->runExecute($writer, $reportWriter, $approval, $report, $limit, $attempts ?? $limit);
        }

        return $this->runPreflight($writer, $reportWriter, $approval, $report);
    }

    private function runPreflight(HistoricalAttributionBatch41aWriter $writer, HistoricalAttributionBatch41aReport $reportWriter, string $approval, string $report): int
    {
        try {
            $reportWriter->begin($report);
            $result = $writer->preflight($approval);
            $reportWriter->append($report, $result['rows'], false);
        } catch (Throwable $e) {
            $reportWriter->discard($report);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Mode: preflight');
        $this->line('Eligible: '.$result['eligible']);
        $this->line('Already done: '.$result['already_done']);
        $this->line('Rejected: '.$result['rejected']);
        $this->line('Manual review: '.$result['manual_review']);
        $this->line('Changed since freeze: '.$result['changed_since_freeze']);
        $this->line('No reservation or audit row was written.');
        $this->line('Report: '.$report);

        return self::SUCCESS;
    }

    private function runExecute(HistoricalAttributionBatch41aWriter $writer, HistoricalAttributionBatch41aReport $reportWriter, string $approval, string $report, ?int $limit, ?int $attempts): int
    {
        if ($limit === null || $attempts === null) {
            $this->error('Refusing to write. Pass --limit from 1 to '.HistoricalAttributionBatch41aCatalog::MAX_LIMIT.'.');

            return self::FAILURE;
        }
        $actor = $this->actor();
        $confirm = $this->option('confirm');
        if ($actor === null || ! is_string($confirm)) {
            $this->error('Refusing to write. Pass --confirm and --admin-id for an existing admin with admin_access.');

            return self::FAILURE;
        }
        try {
            $reportWriter->begin($report);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        try {
            $result = $writer->execute($approval, $actor, $confirm, $limit, $attempts);
        } catch (Throwable $e) {
            $reportWriter->discard($report);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        try {
            $reportWriter->append($report, $result['rows'], $result['wrote'] > 0);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Mode: execute');
        $this->line('Evidence: '.$result['evidence']);
        $this->line('Limit: '.$limit);
        $this->line('Wrote: '.$result['wrote']);
        $this->line('Already done: '.$result['already_done']);
        $this->line('Rejected: '.$result['rejected']);
        $this->line('Manual review: '.$result['manual_review']);
        $this->line('Changed since freeze: '.$result['changed_since_freeze']);
        $this->line('Beyond limit: '.$result['beyond_limit']);
        $this->line('Beyond attempts: '.$result['beyond_attempts']);
        if ($result['stopped']) {
            $this->error('Stopped ('.$result['stop_reason'].'). Earlier rows in this invocation stay written. This row was not written.');
        }
        $this->line('Report: '.$report);

        return $result['stopped'] ? self::FAILURE : self::SUCCESS;
    }

    private function runRollback(HistoricalAttributionBatch41aWriter $writer, HistoricalAttributionBatch41aReport $reportWriter, string $approval, string $report, ?int $limit): int
    {
        if (! (bool) $this->option('execute')) {
            try {
                $reportWriter->begin($report);
                $preview = $writer->previewRollback($approval);
                $reportWriter->append($report, $preview['rows'], false);
            } catch (Throwable $e) {
                $reportWriter->discard($report);
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->line('Mode: rollback-preflight');
            $this->line('Reversible: '.$preview['reversible']);
            $this->line('Reversed: 0');
            $this->line('Audits outside this approval are not reversed.');
            $this->line('No reservation or audit row was written.');
            $this->line('Report: '.$report);

            return self::SUCCESS;
        }
        if ($limit === null) {
            $this->error('Refusing to write. Pass --limit from 1 to '.HistoricalAttributionBatch41aCatalog::MAX_LIMIT.'.');

            return self::FAILURE;
        }
        $actor = $this->actor();
        $confirm = $this->option('confirm');
        if ($actor === null || ! is_string($confirm)) {
            $this->error('Refusing to write. Pass --confirm and --admin-id for an existing admin with admin_access.');

            return self::FAILURE;
        }
        try {
            $reportWriter->begin($report);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        try {
            $result = $writer->rollback($approval, $actor, $confirm, $limit);
        } catch (Throwable $e) {
            $reportWriter->discard($report);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        try {
            $reportWriter->append($report, $result['rows'], $result['reversed'] > 0);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Mode: rollback');
        $this->line('Reversible: '.$result['reversible']);
        $this->line('Reversed: '.$result['reversed']);
        $this->line('Audits outside this approval are not reversed.');
        if ($result['stopped']) {
            $this->error('Rollback stopped ('.$result['stop_reason'].').');
        }
        $this->line('Report: '.$report);

        return $result['stopped'] ? self::FAILURE : self::SUCCESS;
    }

    private function boundedOption(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null || $value === false || $value === '') {
            return null;
        }
        if ((! is_string($value) && ! is_int($value)) || preg_match('/^[1-9][0-9]*$/', (string) $value) !== 1) {
            throw new RuntimeException('Pass --'.$name.' as an integer from 1 to '.HistoricalAttributionBatch41aCatalog::MAX_LIMIT.'.');
        }
        $number = (int) $value;
        if ($number > HistoricalAttributionBatch41aCatalog::MAX_LIMIT) {
            throw new RuntimeException('Pass --'.$name.' as an integer from 1 to '.HistoricalAttributionBatch41aCatalog::MAX_LIMIT.'.');
        }

        return $number;
    }

    private function actor(): ?Admin
    {
        $id = $this->option('admin-id');
        if ((! is_string($id) && ! is_int($id)) || preg_match('/^[1-9][0-9]*$/', (string) $id) !== 1) {
            return null;
        }
        $admin = Admin::query()->find((int) $id);

        return $admin instanceof Admin && $admin->admin_access === true ? $admin : null;
    }
}
