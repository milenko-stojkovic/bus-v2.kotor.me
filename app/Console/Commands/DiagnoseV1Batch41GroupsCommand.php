<?php

namespace App\Console\Commands;

use App\Services\Reservation\HistoricalAttributionBatch4Diagnostics;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Read-only grouping of Batch 4.1 review candidates. Not scheduled. No write mode.
 */
class DiagnoseV1Batch41GroupsCommand extends Command
{
    protected $signature = 'reservations:diagnose-v1-batch41-groups
        {--report= : Optional private CSV outside this repository and the public document root}';

    protected $description = 'Read-only Batch 4.1 candidate groups. Writes nothing to the database.';

    public function handle(HistoricalAttributionBatch4Diagnostics $diagnostics): int
    {
        $reportPath = $this->option('report');
        $reportPath = is_string($reportPath) ? trim($reportPath) : '';
        if ($reportPath !== '' && ! $this->reportPathAllowed($reportPath)) {
            return self::FAILURE;
        }

        try {
            $result = $diagnostics->analyzeGroups();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->printResult($result);

        if ($reportPath === '') {
            return self::SUCCESS;
        }

        try {
            $this->writeReport($reportPath, $result);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('Report file: '.$reportPath);
        $this->line('The report is a review grouping, not an attribution file.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function printResult(array $result): void
    {
        $population = $result['population'];
        $concentration = $result['concentration'];
        $distinctions = $result['distinctions'];
        $this->line('V1 Batch 4.1 candidate groups, read-only.');
        $this->line('No reservation, user, vehicle, or audit row was written.');
        $this->line('This grouping is not approval and authorizes no attribution.');
        $this->line('Candidate reservations: '.$population['candidates']);
        $this->line('Expected from the prior snapshot: '.$result['expected_candidates']);
        $this->line('Candidate count matches that snapshot: '.($population['matches_expected'] ? 'yes' : 'no'));
        $this->line('B4-A and B4-C together: '.$population['ac_both']);
        $this->line('Same proposed user: '.$population['same_user']);
        $this->line('Different proposed users: '.$population['different_user']);
        $this->line('Same user with a conflict flag: '.$population['same_user_conflict']);
        $this->line('Same user without a conflict flag: '.$population['same_user_no_conflict']);
        $this->line('Excluded only by an ambiguity flag: '.$population['excluded_ambiguity_only']);
        $this->line('Ambiguity exclusion accounts for the no-conflict gap: '.($population['ambiguity_explains_gap_from_no_conflict'] ? 'yes' : 'no'));
        foreach ($population['ambiguity_flags'] as $flag => $count) {
            $this->line('Ambiguity exclusion '.$flag.': '.$count);
        }
        $this->line('Distinct registered users: '.$concentration['users']);
        $this->line('Distinct historical names: '.$concentration['names']);
        $this->line('Distinct agency/name groups: '.$concentration['groups']);
        foreach (['1' => '1 reservation', '2_4' => '2-4 reservations', '5_9' => '5-9 reservations', '10_plus' => '10 or more reservations'] as $key => $label) {
            $size = $concentration['sizes'][$key];
            $this->line('Groups with '.$label.': '.$size['groups'].' groups, '.$size['reservations'].' reservations');
        }
        $this->line('Size categories reconcile: '.($concentration['sizes_reconcile'] ? 'yes' : 'no'));
        $this->line('Groups with more than one email: '.$distinctions['multiple_emails_groups'].' groups, '.$distinctions['multiple_emails_reservations'].' reservations');
        $this->line('Groups with more than one plate: '.$distinctions['multiple_plates_groups'].' groups, '.$distinctions['multiple_plates_reservations'].' reservations');
        $this->line('Groups with a review warning: '.$distinctions['review_warning_groups'].' groups, '.$distinctions['review_warning_reservations'].' reservations');
        $this->line('Historical names shared by more than one registered user: '.$distinctions['shared_name_values'].' names, '.$distinctions['shared_name_groups'].' groups, '.$distinctions['shared_name_reservations'].' reservations');
        $this->line('Groups with consistent single-agency evidence: '.$distinctions['consistent_groups'].' groups, '.$distinctions['consistent_reservations'].' reservations');
        $this->line('Top groups:');
        foreach ($result['top_groups'] as $group) {
            $this->line($group['group_id'].' user '.$group['proposed_user_id'].' reservations '.$group['reservations']);
        }
        $this->line('Top users:');
        foreach ($result['top_users'] as $user) {
            $this->line('user '.$user['proposed_user_id'].' reservations '.$user['reservations']);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function writeReport(string $path, array $result): void
    {
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('The report file could not be created.');
        }

        $failed = null;
        try {
            $this->writeReportRows($handle, $result);
        } catch (Throwable $e) {
            $failed = $e;
        } finally {
            fclose($handle);
        }

        if ($failed === null) {
            return;
        }

        if (is_file($path)) {
            unlink($path);
        }

        throw new RuntimeException('The report file could not be written.', 0, $failed);
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $result
     */
    private function writeReportRows($handle, array $result): void
    {
        $this->writeCsvRow($handle, [
            'record_type',
            'group_id',
            'proposed_user_id',
            'registered_name',
            'historical_name',
            'reservations',
            'groups',
            'distinct_emails',
            'distinct_plates',
            'exclusive_registry_plate',
            'without_exclusive_registry_plate',
            'supporting',
            'provenance',
            'warnings',
            'earliest_created_at',
            'latest_created_at',
            'statuses',
            'multiple_emails',
            'multiple_plates',
            'needs_review',
            'shared_historical_name',
            'consistent_single_agency',
            'label',
        ]);
        $population = $result['population'];
        foreach ([
            'candidates' => $population['candidates'],
            'expected_prior_snapshot' => $result['expected_candidates'],
            'ac_both' => $population['ac_both'],
            'same_user' => $population['same_user'],
            'different_user' => $population['different_user'],
            'same_user_conflict' => $population['same_user_conflict'],
            'same_user_no_conflict' => $population['same_user_no_conflict'],
            'excluded_ambiguity_only' => $population['excluded_ambiguity_only'],
        ] as $label => $count) {
            $this->writeAggregate($handle, 'population', $label, $count, null);
        }
        foreach ($population['ambiguity_flags'] as $flag => $count) {
            $this->writeAggregate($handle, 'exclusion', $flag, $count, null);
        }
        foreach ($result['concentration']['sizes'] as $label => $size) {
            $this->writeCsvRow($handle, [
                'size', '', '', '', '', (string) $size['reservations'], (string) $size['groups'],
                '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $label,
            ]);
        }
        foreach ($result['users'] as $user) {
            $this->writeCsvRow($handle, [
                'user', '', (string) $user['proposed_user_id'], '', '', (string) $user['reservations'], (string) $user['groups'],
                '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', '',
            ]);
        }
        foreach ($result['groups'] as $group) {
            $registered = HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['registered_name_redacted']);
            $historical = HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['historical_name_redacted']);
            $this->writeCsvRow($handle, [
                'group',
                $group['group_id'],
                (string) $group['proposed_user_id'],
                $registered,
                $historical,
                (string) $group['reservations'],
                '1',
                (string) $group['distinct_emails'],
                (string) $group['distinct_plates'],
                (string) $group['exclusive_registry_plate'],
                (string) $group['without_exclusive_registry_plate'],
                implode('|', $group['supporting']),
                implode('|', $group['provenance']),
                $group['warnings'] === [] ? '' : implode('|', $group['warnings']),
                (string) $group['earliest_created_at'],
                (string) $group['latest_created_at'],
                implode('|', $group['statuses']),
                $group['multiple_emails'] ? 'yes' : 'no',
                $group['multiple_plates'] ? 'yes' : 'no',
                $group['needs_review'] ? 'yes' : 'no',
                $group['shared_historical_name'] ? 'yes' : 'no',
                $group['consistent_single_agency'] ? 'yes' : 'no',
                '',
            ]);
        }
        $shared = [];
        foreach ($result['groups'] as $group) {
            if (! $group['shared_historical_name']) {
                continue;
            }
            $name = HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['historical_name_redacted']);
            $shared[$name]['users'][$group['proposed_user_id']] = true;
            $shared[$name]['groups'] = ($shared[$name]['groups'] ?? 0) + 1;
            $shared[$name]['reservations'] = ($shared[$name]['reservations'] ?? 0) + $group['reservations'];
        }
        ksort($shared);
        foreach ($shared as $name => $totals) {
            $userIds = array_map('intval', array_keys($totals['users']));
            sort($userIds);
            $this->writeCsvRow($handle, [
                'shared_name', '', implode('|', $userIds), '', $name, (string) $totals['reservations'], (string) $totals['groups'],
                '', '', '', '', '', '', '', '', '', '', '', '', '', 'yes', '', '',
            ]);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function writeAggregate($handle, string $type, string $label, int $count, ?int $userId): void
    {
        $this->writeCsvRow($handle, [
            $type, '', $userId === null ? '' : (string) $userId, '', '', (string) $count, '',
            '', '', '', '', '', '', '', '', '', '', '', '', '', '', '', $label,
        ]);
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $fields
     */
    private function writeCsvRow($handle, array $fields): void
    {
        if (fputcsv($handle, $fields, ',', '"', '\\', "\n") === false) {
            throw new RuntimeException('The report file could not be written.');
        }
    }

    private function reportPathAllowed(string $path): bool
    {
        if (is_file($path)) {
            $this->error('The report file already exists and was not overwritten.');

            return false;
        }

        $directory = dirname($path);
        $realDirectory = realpath($directory);
        $root = realpath(base_path());
        $public = realpath(public_path());
        if ($realDirectory === false || $root === false || is_dir($path)) {
            $this->error('The report path must be a new file in an existing directory outside the repository and the public document root.');

            return false;
        }

        $realDirectory = $this->normalizePath($realDirectory);
        $root = $this->normalizePath($root);
        $public = $public === false ? '' : $this->normalizePath($public);
        if ($this->inside($realDirectory, $root) || ($public !== '' && $this->inside($realDirectory, $public))) {
            $this->error('The report path must be a new file in an existing directory outside the repository and the public document root.');

            return false;
        }

        return true;
    }

    private function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', strtolower($path)), '/');
    }

    private function inside(string $directory, string $root): bool
    {
        return $directory === $root || str_starts_with($directory, $root.'/');
    }
}
