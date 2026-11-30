<?php

namespace App\Services\Reservation;

use App\Models\Admin;
use RuntimeException;

/**
 * Writes and re-reads the Batch 4.1a approval artifact.
 *
 * Approval does not insert a reservation or attribution row. The artifact is
 * immutable: an existing file is not replaced, and the frozen package is not
 * modified.
 */
final class HistoricalAttributionBatch41aApproval
{
    public function __construct(private readonly HistoricalAttributionBatch41aScope $scope) {}

    /**
     * @return array{path: string, sha256: string, groups: int, reservations: int}
     */
    public function approve(string $packageDirectory, string $decisionPath, string $outPath, string $confirm, Admin $actor, bool $production = true): array
    {
        if ($confirm !== HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE) {
            throw new RuntimeException('Pass --confirm='.HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE.' exactly.');
        }
        if ($actor->admin_access !== true) {
            throw new RuntimeException('The admin id does not have admin access.');
        }
        if (! HistoricalAttributionBatch41aCatalog::newPrivateFile($outPath, $packageDirectory)) {
            throw new RuntimeException('The approval artifact must be a new file outside the repository, the public document root, and the frozen package.');
        }
        $verified = $this->scope->verify($packageDirectory, $decisionPath, $production);
        $document = [
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'confirm' => HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE,
            'package_directory' => $verified['package_directory'],
            'decision_path' => $verified['decision_path'],
            'manifest_sha256' => $verified['manifest_sha256'],
            'decision_sha256' => $verified['decision_sha256'],
            'approved_group_keys' => $verified['group_keys'],
            'rows' => $verified['rows'],
            'evidence' => HistoricalAttributionBatch41aCatalog::EVIDENCE,
            'admin_id' => (int) $actor->id,
            'approved_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'distinct_proposed_users' => $verified['distinct_users'],
            'deferred' => $verified['deferred'],
        ];
        $hash = HistoricalAttributionBatch41aCatalog::writeJson($outPath, $document);
        $sidecar = $outPath.'.sha256';
        $previous = umask(0077);
        $handle = fopen($sidecar, 'xb');
        if ($handle === false) {
            umask($previous);
            if (is_file($outPath)) {
                unlink($outPath);
            }
            throw new RuntimeException('The approval hash could not be created.');
        }
        $written = fwrite($handle, $hash."\n");
        fclose($handle);
        umask($previous);
        if ($written === false) {
            if (is_file($sidecar)) {
                unlink($sidecar);
            }
            if (is_file($outPath)) {
                unlink($outPath);
            }
            throw new RuntimeException('The approval hash could not be written.');
        }
        chmod($sidecar, 0600);

        return [
            'path' => $outPath,
            'sha256' => $hash,
            'groups' => count($verified['group_keys']),
            'reservations' => count($verified['rows']),
        ];
    }

    /**
     * @return array{
     *     record: array<string, mixed>,
     *     rows: list<array{reservation_id: int, proposed_user_id: int, group_key: string}>,
     *     sha256: string
     * }
     */
    public function verify(string $approvalPath): array
    {
        if (! is_file($approvalPath) || ! is_file($approvalPath.'.sha256')) {
            throw new RuntimeException('The approval artifact was not found.');
        }
        $hash = HistoricalAttributionBatch41aCatalog::sha256($approvalPath);
        $recorded = trim((string) file_get_contents($approvalPath.'.sha256'));
        if (! hash_equals($hash, $recorded)) {
            throw new RuntimeException('The approval artifact hash does not match.');
        }
        $record = HistoricalAttributionBatch41aCatalog::readJson($approvalPath);
        if (($record['confirm'] ?? null) !== HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE
            || ($record['batch'] ?? null) !== HistoricalAttributionBatch4Diagnostics::BATCH41A_ID
            || ($record['evidence'] ?? null) !== HistoricalAttributionBatch41aCatalog::EVIDENCE) {
            throw new RuntimeException('The approval artifact is not a Batch 4.1a approval.');
        }
        $verified = $this->scope->verify(
            (string) ($record['package_directory'] ?? ''),
            (string) ($record['decision_path'] ?? ''),
            $this->productionRecord($record)
        );
        if (! hash_equals($verified['manifest_sha256'], (string) ($record['manifest_sha256'] ?? ''))
            || ! hash_equals($verified['decision_sha256'], (string) ($record['decision_sha256'] ?? ''))) {
            throw new RuntimeException('The frozen package or owner decision changed after approval.');
        }
        $recordedRows = $record['rows'] ?? null;
        if ($recordedRows !== $verified['rows'] || ($record['approved_group_keys'] ?? null) !== $verified['group_keys']) {
            throw new RuntimeException('The approval artifact does not match the owner decision.');
        }

        return [
            'record' => $record,
            'rows' => $verified['rows'],
            'sha256' => $hash,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function productionRecord(array $record): bool
    {
        return ($record['manifest_sha256'] ?? null) === HistoricalAttributionBatch41aCatalog::PRODUCTION_MANIFEST_SHA256
            || ($record['decision_sha256'] ?? null) === HistoricalAttributionBatch41aCatalog::PRODUCTION_DECISION_SHA256;
    }
}
