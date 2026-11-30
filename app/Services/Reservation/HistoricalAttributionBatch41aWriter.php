<?php

namespace App\Services\Reservation;

use App\Exceptions\HistoricalAttributionException;
use App\Models\Admin;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\ReservationOrigin;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Preflight, attribution, and rollback for one approved Batch 4.1a scope.
 *
 * A normal preflight reads. Execution and rollback require the confirmation
 * token, the approving administrator, and a limit of at most 50 rows.
 * The reservation and its audit rows are locked before the decision is trusted.
 * The proposed agency and that agency's current vehicles are locked next, in
 * id order, before the classification snapshot starts. Those locks are current
 * reads. The snapshot is the first plain SELECT inside this same transaction,
 * so it is not a snapshot taken by an earlier preflight.
 *
 * InnoDB REPEATABLE READ still hides a commit that arrives after that first
 * plain SELECT. The locked reservation, the proposed agency, and that agency's
 * existing vehicle rows cannot change underneath those locks. This does not
 * serialize every relevant change. Other users are not locked, so a later
 * commit can add or remove an alias collision that this snapshot does not see.
 * A vehicle inserted after the snapshot starts is also invisible, because the
 * vehicle lock covers only rows that already exist for the proposed agency.
 * Either change can alter eligibility, and this attempt will not see it. The
 * next attempt reads a new snapshot. SQLite tests use one connection and do
 * not prove that MariaDB behavior. A listener on the test connection can see
 * its own uncommitted writes.
 *
 * Rollback reverses only an active audit whose evidence is the approved
 * Batch 4.1a evidence for that reservation's group key. Batch 1, Batch 2,
 * Batch 3, and reservations outside this approval are not reversed.
 */
final class HistoricalAttributionBatch41aWriter
{
    public function __construct(
        private readonly HistoricalAttributionBatch41aApproval $approval,
        private readonly HistoricalAttributionBatch4Diagnostics $diagnostics,
        private readonly HistoricalReservationAttributionService $attributions,
    ) {}

    /**
     * @return array{rows: list<array<string, string>>, eligible: int, already_done: int, rejected: int, manual_review: int, changed_since_freeze: int}
     */
    public function preflight(string $approvalPath): array
    {
        $verified = $this->approval->verify($approvalPath);
        $current = $this->currentCandidates();
        $rows = [];
        $counts = $this->emptyCounts();
        foreach ($verified['rows'] as $row) {
            $reservation = Reservation::query()->find($row['reservation_id']);
            $audits = DB::table('reservation_attributions')->where('reservation_id', $row['reservation_id'])->get()->all();
            $decided = $this->decide($row, $reservation, $audits, $current);
            $rows[] = $decided;
            $counts[$decided['outcome']] = ($counts[$decided['outcome']] ?? 0) + 1;
        }

        return [
            'rows' => $rows,
            'eligible' => $counts['eligible'] ?? 0,
            'already_done' => $counts['already_done'] ?? 0,
            'rejected' => $counts['rejected'] ?? 0,
            'manual_review' => $counts['manual_review'] ?? 0,
            'changed_since_freeze' => $counts['changed_since_freeze'] ?? 0,
        ];
    }

    /**
     * @return array{rows: list<array<string, string>>, wrote: int, already_done: int, rejected: int, manual_review: int, changed_since_freeze: int, beyond_limit: int, beyond_attempts: int, attempts: int, stopped: bool, stop_reason: ?string, evidence: string}
     */
    public function execute(string $approvalPath, Admin $actor, string $confirm, int $limit, int $attemptLimit): array
    {
        $verified = $this->guard($approvalPath, $actor, $confirm, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, $limit, $attemptLimit);
        $approvalHash = $verified['sha256'];
        $rows = [];
        $counts = $this->emptyCounts();
        $wrote = 0;
        $attempts = 0;
        $stopped = false;
        $stopReason = null;

        foreach ($verified['rows'] as $row) {
            $attempt = $this->attributeOne($approvalPath, $approvalHash, $row, $actor, $wrote, $limit, $attempts, $attemptLimit);
            $rows[] = $attempt['row'];
            if ($attempt['expensive']) {
                $attempts++;
            }
            $outcome = $attempt['row']['outcome'];
            if ($outcome === 'written') {
                $wrote++;
            } elseif ($outcome === 'stopped') {
                $stopped = true;
                $stopReason = $attempt['row']['reason'];
                $counts['stopped'] = ($counts['stopped'] ?? 0) + 1;
                break;
            } else {
                $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            }
        }

        return [
            'rows' => $rows,
            'wrote' => $wrote,
            'already_done' => $counts['already_done'] ?? 0,
            'rejected' => $counts['rejected'] ?? 0,
            'manual_review' => $counts['manual_review'] ?? 0,
            'changed_since_freeze' => $counts['changed_since_freeze'] ?? 0,
            'beyond_limit' => $counts['beyond_limit'] ?? 0,
            'beyond_attempts' => $counts['beyond_attempts'] ?? 0,
            'attempts' => $attempts,
            'stopped' => $stopped,
            'stop_reason' => $stopReason,
            'evidence' => HistoricalAttributionBatch41aCatalog::EVIDENCE,
        ];
    }

    /**
     * @return array{reversible: int, rows: list<array{reservation_id: string, outcome: string, reason: string}>}
     */
    public function previewRollback(string $approvalPath): array
    {
        $verified = $this->approval->verify($approvalPath);
        $plan = $this->rollbackPlan($verified['rows']);

        return [
            'reversible' => $plan['reversible'],
            'rows' => $plan['rows'],
        ];
    }

    /**
     * @return array{reversed: int, reversible: int, stopped: bool, stop_reason: ?string, rows: list<array{reservation_id: string, outcome: string, reason: string}>}
     */
    public function rollback(string $approvalPath, Admin $actor, string $confirm, int $limit): array
    {
        $verified = $this->guard($approvalPath, $actor, $confirm, HistoricalAttributionBatch41aCatalog::CONFIRM_ROLLBACK, $limit, $limit);
        $plan = $this->rollbackPlan($verified['rows']);
        $rows = [];
        $reversed = 0;
        $stopped = false;
        $stopReason = null;
        foreach ($plan['targets'] as $target) {
            if ($target['outcome'] !== 'reversible') {
                $rows[] = [
                    'reservation_id' => (string) $target['reservation_id'],
                    'outcome' => 'not_reversed',
                    'reason' => $target['reason'],
                ];
                continue;
            }
            if ($reversed >= $limit) {
                $rows[] = [
                    'reservation_id' => (string) $target['reservation_id'],
                    'outcome' => 'beyond_limit',
                    'reason' => 'limit',
                ];
                continue;
            }
            try {
                DB::transaction(function () use ($target, $actor, $approvalPath, $verified): void {
                    $this->assertApprovalUnchanged($approvalPath, $verified['sha256']);
                    $reservationId = (int) $target['reservation_id'];
                    $reservation = Reservation::query()->whereKey($reservationId)->lockForUpdate()->first();
                    $audit = DB::table('reservation_attributions')
                        ->where('reservation_id', $reservationId)
                        ->whereNotNull('active_reservation_id')
                        ->lockForUpdate()
                        ->first();
                    $expected = HistoricalAttributionBatch41aCatalog::evidenceFor((string) $target['group_key']);
                    if (! $reservation instanceof Reservation || $audit === null
                        || (string) $audit->evidence !== $expected
                        || (int) $audit->agency_user_id !== (int) $target['proposed_user_id']
                        || (int) $reservation->user_id !== (int) $target['proposed_user_id']) {
                        throw new HistoricalAttributionException('not_active', 'The active Batch 4.1a audit is no longer present.');
                    }
                    $agency = User::query()->find((int) $target['proposed_user_id']);
                    if (! $agency instanceof User) {
                        throw new HistoricalAttributionException('agency_missing', 'The agency is missing.');
                    }
                    $this->attributions->reverse($reservation, $agency, $actor, HistoricalAttributionBatch41aCatalog::ROLLBACK_EVIDENCE);
                });
                $reversed++;
                $rows[] = [
                    'reservation_id' => (string) $target['reservation_id'],
                    'outcome' => 'reversed',
                    'reason' => '',
                ];
            } catch (Throwable $e) {
                $stopped = true;
                $stopReason = $e instanceof HistoricalAttributionException ? $e->getMessage() : 'unexpected_failure';
                $rows[] = [
                    'reservation_id' => (string) $target['reservation_id'],
                    'outcome' => 'stopped',
                    'reason' => $stopReason,
                ];
                break;
            }
        }

        return [
            'reversed' => $reversed,
            'reversible' => $plan['reversible'],
            'stopped' => $stopped,
            'stop_reason' => $stopReason,
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<array{reservation_id: int, proposed_user_id: int, group_key: string}>  $rows
     * @return array{record: array<string, mixed>, rows: list<array{reservation_id: int, proposed_user_id: int, group_key: string}>, sha256: string}
     */
    private function guard(string $approvalPath, Admin $actor, string $confirm, string $expectedConfirm, int $limit, int $attemptLimit): array
    {
        if ($limit < 1 || $limit > HistoricalAttributionBatch41aCatalog::MAX_LIMIT || $attemptLimit < 1 || $attemptLimit > HistoricalAttributionBatch41aCatalog::MAX_LIMIT) {
            throw new RuntimeException('Refusing to write. Pass a limit from 1 to '.HistoricalAttributionBatch41aCatalog::MAX_LIMIT.'.');
        }
        if ($confirm !== $expectedConfirm) {
            throw new RuntimeException('Refusing to write. Pass --confirm='.$expectedConfirm.' exactly.');
        }
        $verified = $this->approval->verify($approvalPath);
        if ((int) ($verified['record']['admin_id'] ?? 0) !== (int) $actor->id || $actor->admin_access !== true) {
            throw new RuntimeException('Refusing to write. The admin id does not match the approval record.');
        }

        return $verified;
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     * @return array{row: array<string, string>, expensive: bool}
     */
    private function attributeOne(string $approvalPath, string $approvalHash, array $row, Admin $actor, int $wrote, int $limit, int $attempts, int $attemptLimit): array
    {
        try {
            return DB::transaction(function () use ($approvalPath, $approvalHash, $row, $actor, $wrote, $limit, $attempts, $attemptLimit): array {
                $this->assertApprovalUnchanged($approvalPath, $approvalHash);
                $reservation = Reservation::query()->whereKey($row['reservation_id'])->lockForUpdate()->first();
                $audits = DB::table('reservation_attributions')->where('reservation_id', $row['reservation_id'])->lockForUpdate()->get()->all();
                $cheap = $this->auditVerdict($row, $reservation, $audits);
                if ($cheap !== null) {
                    return ['row' => $cheap, 'expensive' => false];
                }
                if ($wrote >= $limit) {
                    return ['row' => $this->line($row, 'beyond_limit', 'limit', ''), 'expensive' => false];
                }
                if ($attempts >= $attemptLimit) {
                    return ['row' => $this->line($row, 'beyond_attempts', 'attempt_limit', ''), 'expensive' => false];
                }
                $agency = $this->lockProposedAgency($row['proposed_user_id']);
                if (! $agency instanceof User) {
                    return ['row' => $this->line($row, 'rejected', 'agency_missing', ''), 'expensive' => true];
                }
                $current = $this->currentCandidates();
                $classified = $this->classificationVerdict($row, $current);
                if ($classified !== null) {
                    return ['row' => $classified, 'expensive' => true];
                }
                if (! $this->lockedIdentityMatches($reservation, $agency, $row)) {
                    return ['row' => $this->line($row, 'changed_since_freeze', 'identity_changed', ''), 'expensive' => true];
                }
                $audits = DB::table('reservation_attributions')->where('reservation_id', $row['reservation_id'])->lockForUpdate()->get()->all();
                $again = $this->auditVerdict($row, $reservation, $audits);
                if ($again !== null) {
                    return ['row' => $again, 'expensive' => true];
                }
                $evidence = HistoricalAttributionBatch41aCatalog::evidenceFor($row['group_key']);
                try {
                    $this->attributions->attribute(
                        $reservation,
                        $agency,
                        $evidence,
                        $actor,
                        function (Reservation $locked) use ($row): void {
                            if ($locked->user_id !== null) {
                                throw new HistoricalAttributionException('changed', 'The reservation link changed before attribution.');
                            }
                            $fresh = DB::table('reservation_attributions')->where('reservation_id', $locked->id)->lockForUpdate()->get();
                            foreach ($fresh as $audit) {
                                if ($audit->active_reservation_id !== null || $audit->reversed_at !== null) {
                                    throw new HistoricalAttributionException('changed', 'An attribution audit appeared before attribution.');
                                }
                            }
                        }
                    );
                } catch (HistoricalAttributionException $e) {
                    return ['row' => $this->line($row, 'rejected', $e->reason, ''), 'expensive' => true];
                }

                return ['row' => $this->line($row, 'written', '', $evidence), 'expensive' => true];
            });
        } catch (Throwable $e) {
            $reason = $e instanceof RuntimeException && $e->getMessage() === 'approval_changed' ? 'approval_changed' : 'unexpected_failure';

            return ['row' => $this->line($row, 'stopped', $reason, ''), 'expensive' => true];
        }
    }

    private function lockProposedAgency(int $userId): ?User
    {
        $agency = User::query()->whereKey($userId)->lockForUpdate()->first();
        Vehicle::query()->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();

        return $agency instanceof User ? $agency : null;
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     */
    private function lockedIdentityMatches(Reservation $reservation, User $agency, array $row): bool
    {
        $name = HistoricalAttributionBatchDryRun::normalizeAgencyName((string) $reservation->user_name);
        $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey($row['proposed_user_id'], $name);
        $reservationEmail = HistoricalAttributionBatchDryRun::normalizeEmail((string) $reservation->email);
        $agencyEmail = HistoricalAttributionBatchDryRun::normalizeEmail((string) $agency->email);

        return hash_equals($key, $row['group_key'])
            && $reservationEmail !== ''
            && hash_equals($reservationEmail, $agencyEmail);
    }

    private function assertApprovalUnchanged(string $approvalPath, string $expectedHash): void
    {
        $current = HistoricalAttributionBatch41aCatalog::sha256($approvalPath);
        $sidecar = trim((string) file_get_contents($approvalPath.'.sha256'));
        if (! hash_equals($expectedHash, $current) || ! hash_equals($expectedHash, $sidecar)) {
            throw new RuntimeException('approval_changed');
        }
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     * @param  list<object>  $audits
     * @param  array<int, array{proposed_user_id: int, group_key: string, warnings: list<string>}>  $current
     * @return array<string, string>
     */
    private function decide(array $row, ?object $reservation, array $audits, array $current): array
    {
        $cheap = $this->auditVerdict($row, $reservation, $audits);
        if ($cheap !== null) {
            return $cheap;
        }
        $classified = $this->classificationVerdict($row, $current);
        if ($classified !== null) {
            return $classified;
        }
        if (! User::query()->whereKey($row['proposed_user_id'])->exists()) {
            return $this->line($row, 'rejected', 'agency_missing', '');
        }

        return $this->line($row, 'eligible', '', '');
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     * @param  list<object>  $audits
     * @return array<string, string>|null
     */
    private function auditVerdict(array $row, ?object $reservation, array $audits): ?array
    {
        if (! $reservation instanceof Reservation) {
            return $this->line($row, 'rejected', 'reservation_missing', '');
        }
        if (! ReservationOrigin::isImportedV1($reservation->created_at)) {
            return $this->line($row, 'rejected', 'not_imported_v1', '');
        }
        $userId = $reservation->user_id === null || $reservation->user_id === '' ? null : (int) $reservation->user_id;
        $active = null;
        $closed = false;
        foreach ($audits as $audit) {
            if ($audit->active_reservation_id !== null) {
                $active = $audit;
            } elseif ($audit->reversed_at !== null) {
                $closed = true;
            }
        }
        $expected = HistoricalAttributionBatch41aCatalog::evidenceFor($row['group_key']);
        if ($active !== null) {
            $same = (string) $active->evidence === $expected
                && (int) $active->agency_user_id === $row['proposed_user_id']
                && $userId === $row['proposed_user_id'];
            if ($same) {
                return $this->line($row, 'already_done', $expected, $expected);
            }

            return $this->line($row, 'rejected', 'active_audit_conflict', '');
        }
        if ($userId !== null) {
            return $this->line($row, 'rejected', 'user_id_conflict', '');
        }
        if ($closed) {
            return $this->line($row, 'manual_review', 'closed_audit', '');
        }

        return null;
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     * @param  array<int, array{proposed_user_id: int, group_key: string, warnings: list<string>}>  $current
     * @return array<string, string>|null
     */
    private function classificationVerdict(array $row, array $current): ?array
    {
        $live = $current[$row['reservation_id']] ?? null;
        if ($live === null) {
            return $this->line($row, 'changed_since_freeze', 'no_longer_candidate', '');
        }
        if ($live['warnings'] !== []) {
            return $this->line($row, 'rejected', 'group_warning', '');
        }
        if ($live['group_key'] !== $row['group_key'] || $live['proposed_user_id'] !== $row['proposed_user_id']) {
            return $this->line($row, 'changed_since_freeze', 'identity_changed', '');
        }

        return null;
    }

    /**
     * @return array<int, array{proposed_user_id: int, group_key: string, warnings: list<string>}>
     */
    private function currentCandidates(): array
    {
        $selection = $this->diagnostics->selectionForBatch41a();
        $map = [];
        foreach ($selection['analysis']['groups'] as $group) {
            $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey((int) $group['proposed_user_id'], (string) $group['historical_name']);
            foreach ($group['members'] ?? [] as $member) {
                $map[(int) $member['reservation_id']] = [
                    'proposed_user_id' => (int) $group['proposed_user_id'],
                    'group_key' => $key,
                    'warnings' => array_values($group['warnings']),
                ];
            }
        }

        return $map;
    }

    /**
     * @param  list<array{reservation_id: int, proposed_user_id: int, group_key: string}>  $rows
     * @return array{reversible: int, rows: list<array{reservation_id: string, outcome: string, reason: string}>, targets: list<array{reservation_id: int, proposed_user_id: int, group_key: string, outcome: string, reason: string}>}
     */
    private function rollbackPlan(array $rows): array
    {
        $planRows = [];
        $targets = [];
        $reversible = 0;
        foreach ($rows as $row) {
            $audit = DB::table('reservation_attributions')
                ->where('reservation_id', $row['reservation_id'])
                ->whereNotNull('active_reservation_id')
                ->first();
            $expected = HistoricalAttributionBatch41aCatalog::evidenceFor($row['group_key']);
            if ($audit !== null && (string) $audit->evidence === $expected && (int) $audit->agency_user_id === $row['proposed_user_id']) {
                $reversible++;
                $target = $row + ['outcome' => 'reversible', 'reason' => ''];
            } else {
                $target = $row + ['outcome' => 'not_reversible', 'reason' => 'not_this_batch41a_audit'];
            }
            $targets[] = $target;
            $planRows[] = [
                'reservation_id' => (string) $row['reservation_id'],
                'outcome' => $target['outcome'],
                'reason' => $target['reason'],
            ];
        }

        return [
            'reversible' => $reversible,
            'rows' => $planRows,
            'targets' => $targets,
        ];
    }

    /**
     * @param  array{reservation_id: int, proposed_user_id: int, group_key: string}  $row
     * @return array<string, string>
     */
    private function line(array $row, string $outcome, string $reason, string $evidence): array
    {
        return [
            'reservation_id' => (string) $row['reservation_id'],
            'proposed_user_id' => (string) $row['proposed_user_id'],
            'group_key' => $row['group_key'],
            'outcome' => $outcome,
            'reason' => $reason,
            'evidence' => $evidence,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return [];
    }
}
