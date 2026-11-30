<?php

namespace App\Services\Reservation;

use RuntimeException;

/**
 * Read-only verification of one frozen Batch 4.1a package and one owner decision.
 *
 * The decision file's explicit group keys and reservation ids are authoritative.
 * User 60 is not a matching rule. Groups for that user must be listed as deferred
 * and cannot be approved. The frozen package is never rewritten.
 */
final class HistoricalAttributionBatch41aScope
{
    /**
     * @return array{
     *     manifest_sha256: string,
     *     decision_sha256: string,
     *     package_directory: string,
     *     decision_path: string,
     *     rows: list<array{reservation_id: int, proposed_user_id: int, group_key: string}>,
     *     group_keys: list<string>,
     *     deferred: list<array{group_key: string, proposed_user_id: int, reservations: int}>,
     *     distinct_users: int
     * }
     */
    public function verify(string $packageDirectory, string $decisionPath, bool $production): array
    {
        $packageDirectory = realpath($packageDirectory);
        if ($packageDirectory === false || ! HistoricalAttributionBatch41aCatalog::directoryAllowed($packageDirectory)) {
            throw new RuntimeException('The frozen package directory must exist outside the repository and the public document root.');
        }
        if (! is_file($decisionPath)) {
            throw new RuntimeException('The owner decision file was not found.');
        }
        $decisionReal = realpath($decisionPath);
        if ($decisionReal === false || HistoricalAttributionBatch41aCatalog::normalize(dirname($decisionReal)) === HistoricalAttributionBatch41aCatalog::normalize($packageDirectory)) {
            throw new RuntimeException('The owner decision file must not be inside the frozen package.');
        }

        $paths = $this->packagePaths($packageDirectory);
        $checksums = $this->readChecksums($paths['checksums.sha256']);
        foreach (['groups.csv', 'candidates.csv', 'exclusion-summary.json', 'manifest.json'] as $name) {
            if (! isset($checksums[$name]) || ! hash_equals($checksums[$name], HistoricalAttributionBatch41aCatalog::sha256($paths[$name]))) {
                throw new RuntimeException('The frozen package checksum does not match '.$name.'.');
            }
        }
        $manifestHash = $checksums['manifest.json'];
        $manifest = HistoricalAttributionBatch41aCatalog::readJson($paths['manifest.json']);
        if (($manifest['batch'] ?? null) !== HistoricalAttributionBatch4Diagnostics::BATCH41A_ID || ($manifest['frozen'] ?? null) !== true || ($manifest['approval'] ?? null) !== false) {
            throw new RuntimeException('The frozen manifest is not a Batch 4.1a package.');
        }
        foreach ($manifest['files'] ?? [] as $file) {
            $name = (string) ($file['name'] ?? '');
            if (! isset($checksums[$name]) || ! hash_equals($checksums[$name], (string) ($file['sha256'] ?? ''))) {
                throw new RuntimeException('The frozen manifest hash does not match '.$name.'.');
            }
        }

        $groups = $this->readGroups($paths['groups.csv']);
        $candidates = $this->readCandidates($paths['candidates.csv']);
        $this->reconcilePackage($groups, $candidates);
        $exclusion = HistoricalAttributionBatch41aCatalog::readJson($paths['exclusion-summary.json']);
        $this->readExcluded($exclusion, $groups, $candidates);
        $decisionHash = HistoricalAttributionBatch41aCatalog::sha256($decisionReal);
        $decision = HistoricalAttributionBatch41aCatalog::readJson($decisionReal);
        $parsed = $this->parseDecision($decision, $groups, $candidates, $paths, $manifestHash);
        $approvedKeys = $parsed['group_keys'];
        $decisionDeferred = $parsed['deferred'];
        $rows = $parsed['rows'];
        $users = $parsed['users'];

        if ($production) {
            if (! hash_equals(HistoricalAttributionBatch41aCatalog::PRODUCTION_MANIFEST_SHA256, $manifestHash)) {
                throw new RuntimeException('The frozen manifest hash is not the approved production package.');
            }
            if (! hash_equals(HistoricalAttributionBatch41aCatalog::PRODUCTION_DECISION_SHA256, $decisionHash)) {
                throw new RuntimeException('The owner decision hash is not the approved production scope.');
            }
            if ((string) ($decision['source_package']['production_directory'] ?? '') !== HistoricalAttributionBatch41aCatalog::PRODUCTION_PACKAGE_DIRECTORY) {
                throw new RuntimeException('The owner decision file does not name the approved production package.');
            }
            if (count($approvedKeys) !== HistoricalAttributionBatch41aCatalog::EXPECTED_APPROVED_GROUPS
                || count($rows) !== HistoricalAttributionBatch41aCatalog::EXPECTED_APPROVED_RESERVATIONS
                || count($users) !== HistoricalAttributionBatch41aCatalog::EXPECTED_PROPOSED_USERS
                || count($decisionDeferred) !== HistoricalAttributionBatch41aCatalog::EXPECTED_DEFERRED_GROUPS
                || array_sum(array_column($decisionDeferred, 'reservations')) !== HistoricalAttributionBatch41aCatalog::EXPECTED_DEFERRED_RESERVATIONS) {
                throw new RuntimeException('The owner decision does not contain the approved 75 groups and 427 reservations.');
            }
        }

        return [
            'manifest_sha256' => $manifestHash,
            'decision_sha256' => $decisionHash,
            'package_directory' => $packageDirectory,
            'decision_path' => $decisionReal,
            'rows' => $rows,
            'group_keys' => $approvedKeys,
            'deferred' => $decisionDeferred,
            'distinct_users' => count($users),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function packagePaths(string $directory): array
    {
        $paths = [];
        foreach (HistoricalAttributionBatch41aCatalog::PACKAGE_FILES as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;
            if (! is_file($path)) {
                throw new RuntimeException('The frozen package is missing '.$name.'.');
            }
            $paths[$name] = $path;
        }

        return $paths;
    }

    /**
     * @return array<string, string>
     */
    private function readChecksums(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false || $lines === []) {
            throw new RuntimeException('The frozen checksum file could not be read.');
        }
        $checksums = [];
        foreach ($lines as $line) {
            if (preg_match('/^([a-f0-9]{64})  (\S+)$/', $line, $matches) !== 1) {
                throw new RuntimeException('The frozen checksum file has an invalid line.');
            }
            if (isset($checksums[$matches[2]])) {
                throw new RuntimeException('The frozen checksum file repeats '.$matches[2].'.');
            }
            $checksums[$matches[2]] = $matches[1];
        }

        return $checksums;
    }

    /**
     * @return array<string, array{proposed_user_id: int, reservations: int}>
     */
    private function readGroups(string $path): array
    {
        $rows = $this->readCsv($path);
        $groups = [];
        foreach ($rows as $row) {
            $key = $this->groupKey($row['group_key'] ?? '');
            $userId = $this->positiveInt($row['proposed_user_id'] ?? '', 'proposed_user_id');
            $count = $this->positiveInt($row['reservations'] ?? '', 'reservations');
            if (isset($groups[$key])) {
                throw new RuntimeException('The frozen group file repeats a group key.');
            }
            $groups[$key] = ['proposed_user_id' => $userId, 'reservations' => $count];
        }
        if ($groups === []) {
            throw new RuntimeException('The frozen group file has no groups.');
        }

        return $groups;
    }

    /**
     * @return list<array{reservation_id: int, proposed_user_id: int, group_key: string}>
     */
    private function readCandidates(string $path): array
    {
        $rows = $this->readCsv($path);
        $candidates = [];
        $seen = [];
        foreach ($rows as $row) {
            $id = $this->positiveInt($row['reservation_id'] ?? '', 'reservation_id');
            if (isset($seen[$id])) {
                throw new RuntimeException('The frozen candidate file repeats reservation '.$id.'.');
            }
            $seen[$id] = true;
            $candidates[] = [
                'reservation_id' => $id,
                'proposed_user_id' => $this->positiveInt($row['proposed_user_id'] ?? '', 'proposed_user_id'),
                'group_key' => $this->groupKey($row['group_key'] ?? ''),
            ];
        }

        return $candidates;
    }

    /**
     * @param  array<string, array{proposed_user_id: int, reservations: int}>  $groups
     * @param  list<array{reservation_id: int, proposed_user_id: int, group_key: string}>  $candidates
     */
    private function reconcilePackage(array $groups, array $candidates): void
    {
        $counts = [];
        foreach ($candidates as $row) {
            if (! isset($groups[$row['group_key']])) {
                throw new RuntimeException('A frozen candidate uses a group key that is not in the group file.');
            }
            if ($groups[$row['group_key']]['proposed_user_id'] !== $row['proposed_user_id']) {
                throw new RuntimeException('A frozen candidate proposes a different user than its group.');
            }
            $counts[$row['group_key']] = ($counts[$row['group_key']] ?? 0) + 1;
        }
        foreach ($groups as $key => $group) {
            if (($counts[$key] ?? 0) !== $group['reservations']) {
                throw new RuntimeException('A frozen group count does not match its candidates.');
            }
        }
    }

    /**
     * Batch 4.1b groups are listed in the exclusion summary and are absent from the frozen candidate files.
     *
     * @param  array<string, mixed>  $exclusion
     * @param  array<string, array{proposed_user_id: int, reservations: int}>  $groups
     * @param  list<array{reservation_id: int, proposed_user_id: int, group_key: string}>  $candidates
     */
    private function readExcluded(array $exclusion, array $groups, array $candidates): void
    {
        if (! isset($exclusion['deferred_groups']) || ! is_array($exclusion['deferred_groups'])) {
            throw new RuntimeException('The exclusion summary has no deferred group list.');
        }
        $candidateKeys = [];
        foreach ($candidates as $row) {
            $candidateKeys[$row['group_key']] = true;
        }
        $seen = [];
        foreach ($exclusion['deferred_groups'] as $group) {
            if (! is_array($group)) {
                throw new RuntimeException('The exclusion summary has a malformed deferred group.');
            }
            $key = $this->groupKey((string) ($group['group_key'] ?? ''));
            if (isset($seen[$key]) || isset($groups[$key]) || isset($candidateKeys[$key])) {
                throw new RuntimeException('The exclusion summary repeats a group or lists a frozen candidate.');
            }
            $seen[$key] = true;
            $this->positiveInt((string) ($group['proposed_user_id'] ?? ''), 'proposed_user_id');
            $this->positiveInt((string) ($group['reservations'] ?? ''), 'reservations');
        }
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, array{proposed_user_id: int, reservations: int}>  $groups
     * @param  list<array{reservation_id: int, proposed_user_id: int, group_key: string}>  $candidates
     * @param  array<string, string>  $paths
     * @return array{rows: list<array{reservation_id: int, proposed_user_id: int, group_key: string}>, group_keys: list<string>, deferred: list<array{group_key: string, proposed_user_id: int, reservations: int}>, users: array<int, true>}
     */
    private function parseDecision(array $decision, array $groups, array $candidates, array $paths, string $manifestHash): array
    {
        $this->exactKeys($decision, [
            'document_type',
            'decision_status',
            'batch',
            'source_package',
            'approval_scope',
            'constraints',
            'approved_groups',
            'deferred_groups',
        ], 'owner decision');
        if (($decision['document_type'] ?? null) !== HistoricalAttributionBatch41aCatalog::DECISION_DOCUMENT_TYPE
            || ($decision['decision_status'] ?? null) !== HistoricalAttributionBatch41aCatalog::DECISION_STATUS
            || ($decision['batch'] ?? null) !== HistoricalAttributionBatch4Diagnostics::BATCH41A_ID) {
            throw new RuntimeException('The owner decision file is not an approved Batch 4.1a scope.');
        }
        if (! is_array($decision['constraints']) || $decision['constraints'] === []) {
            throw new RuntimeException('The owner decision file has no constraints.');
        }
        foreach ($decision['constraints'] as $constraint) {
            if (! is_string($constraint) || trim($constraint) === '') {
                throw new RuntimeException('The owner decision file has a malformed constraint.');
            }
        }
        $source = $decision['source_package'];
        if (! is_array($source)) {
            throw new RuntimeException('The owner decision file has no source package.');
        }
        $this->exactKeys($source, [
            'production_directory',
            'manifest_sha256',
            'groups_csv_sha256',
            'candidates_csv_sha256',
            'exclusion_summary_sha256',
            'checksums_file_sha256',
        ], 'source package');
        if (! is_string($source['production_directory']) || trim($source['production_directory']) === '') {
            throw new RuntimeException('The owner decision file does not name its frozen package.');
        }
        $this->assertSourceHash($source['manifest_sha256'], $manifestHash, 'manifest');
        $this->assertSourceHash($source['groups_csv_sha256'], HistoricalAttributionBatch41aCatalog::sha256($paths['groups.csv']), 'groups.csv');
        $this->assertSourceHash($source['candidates_csv_sha256'], HistoricalAttributionBatch41aCatalog::sha256($paths['candidates.csv']), 'candidates.csv');
        $this->assertSourceHash($source['exclusion_summary_sha256'], HistoricalAttributionBatch41aCatalog::sha256($paths['exclusion-summary.json']), 'exclusion-summary.json');
        $this->assertSourceHash($source['checksums_file_sha256'], HistoricalAttributionBatch41aCatalog::sha256($paths['checksums.sha256']), 'checksums.sha256');

        $byId = [];
        $idsByGroup = [];
        foreach ($candidates as $row) {
            $byId[$row['reservation_id']] = $row;
            $idsByGroup[$row['group_key']][] = $row['reservation_id'];
        }
        $approved = $this->decisionGroups($decision['approved_groups'], false);
        $deferred = $this->decisionGroups($decision['deferred_groups'], true);
        $approvedKeys = array_column($approved, 'group_key');
        $deferredKeys = array_column($deferred, 'group_key');
        if (array_intersect($approvedKeys, $deferredKeys) !== []) {
            throw new RuntimeException('The owner decision file lists a group as both approved and deferred.');
        }
        $rows = [];
        $seenIds = [];
        foreach ($approved as $group) {
            $rows = array_merge($rows, $this->expandGroup($group, $byId, $idsByGroup, $groups, $seenIds));
        }
        $deferredRows = [];
        foreach ($deferred as $group) {
            if ($group['proposed_user_id'] !== HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID) {
                throw new RuntimeException('A deferred group does not belong to user 60.');
            }
            $expanded = $this->expandGroup($group, $byId, $idsByGroup, $groups, $seenIds);
            $deferredRows[] = [
                'group_key' => $group['group_key'],
                'proposed_user_id' => $group['proposed_user_id'],
                'reservations' => count($expanded),
            ];
        }
        $covered = array_merge($approvedKeys, $deferredKeys);
        sort($covered);
        $allKeys = array_keys($groups);
        sort($allKeys);
        if ($covered !== $allKeys || count($seenIds) !== count($byId)) {
            throw new RuntimeException('The owner decision does not cover every frozen group and reservation exactly once.');
        }
        $this->assertUser60Excluded($groups, $approvedKeys, $deferredRows);
        $users = [];
        foreach ($rows as $row) {
            $users[$row['proposed_user_id']] = true;
        }
        $this->assertApprovalScope($decision['approval_scope'] ?? null, count($approvedKeys), count($rows), count($users), $deferredRows);

        return [
            'rows' => $rows,
            'group_keys' => $approvedKeys,
            'deferred' => $deferredRows,
            'users' => $users,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $allowed
     */
    private function exactKeys(array $value, array $allowed, string $label): void
    {
        $unknown = array_diff(array_keys($value), $allowed);
        $missing = array_diff($allowed, array_keys($value));
        if ($unknown !== [] || $missing !== []) {
            throw new RuntimeException('The '.$label.' has an unexpected or missing field.');
        }
    }

    private function assertSourceHash(mixed $recorded, string $actual, string $label): void
    {
        if (! is_string($recorded) || preg_match('/^[a-f0-9]{64}$/', $recorded) !== 1 || ! hash_equals($actual, $recorded)) {
            throw new RuntimeException('The owner decision hash does not match '.$label.'.');
        }
    }

    /**
     * @return list<array{group_key: string, proposed_user_id: int, reservation_ids: list<int>}>
     */
    private function decisionGroups(mixed $value, bool $deferred): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('The owner decision file has no ' . ($deferred ? 'deferred' : 'approved') . ' group list.');
        }
        $allowed = $deferred
            ? ['group_key', 'proposed_user_id', 'reservation_ids', 'reason']
            : ['group_key', 'proposed_user_id', 'reservation_ids'];
        $groups = [];
        $seen = [];
        foreach ($value as $group) {
            if (! is_array($group)) {
                throw new RuntimeException('The owner decision file has a malformed group.');
            }
            $this->exactKeys($group, $allowed, $deferred ? 'deferred group' : 'approved group');
            if ($deferred && (! is_string($group['reason']) || trim($group['reason']) === '')) {
                throw new RuntimeException('A deferred group has no reason.');
            }
            $key = $this->groupKey((string) $group['group_key']);
            if (isset($seen[$key])) {
                throw new RuntimeException('The owner decision file repeats a group key.');
            }
            $seen[$key] = true;
            if (! is_array($group['reservation_ids']) || $group['reservation_ids'] === []) {
                throw new RuntimeException('A decision group has no reservations.');
            }
            $ids = [];
            foreach ($group['reservation_ids'] as $id) {
                $ids[] = $this->positiveInt((string) $id, 'reservation_id');
            }
            if (count($ids) !== count(array_unique($ids))) {
                throw new RuntimeException('A decision group repeats a reservation.');
            }
            $groups[] = [
                'group_key' => $key,
                'proposed_user_id' => $this->positiveInt((string) $group['proposed_user_id'], 'proposed_user_id'),
                'reservation_ids' => $ids,
            ];
        }

        return $groups;
    }

    /**
     * @param  array{group_key: string, proposed_user_id: int, reservation_ids: list<int>}  $group
     * @param  array<int, array{reservation_id: int, proposed_user_id: int, group_key: string}>  $byId
     * @param  array<string, list<int>>  $idsByGroup
     * @param  array<string, array{proposed_user_id: int, reservations: int}>  $groups
     * @param  array<int, true>  $seenIds
     * @return list<array{reservation_id: int, proposed_user_id: int, group_key: string}>
     */
    private function expandGroup(array $group, array $byId, array $idsByGroup, array $groups, array &$seenIds): array
    {
        if (! isset($groups[$group['group_key']])) {
            throw new RuntimeException('The owner decision file invents a group.');
        }
        if ($groups[$group['group_key']]['proposed_user_id'] !== $group['proposed_user_id']) {
            throw new RuntimeException('Approved reservation '.$group['reservation_ids'][0].' does not match the frozen candidate.');
        }
        $expected = $idsByGroup[$group['group_key']] ?? [];
        $actual = $group['reservation_ids'];
        $sortedExpected = $expected;
        $sortedActual = $actual;
        sort($sortedExpected);
        sort($sortedActual);
        if ($sortedExpected !== $sortedActual) {
            throw new RuntimeException('A decision group does not list every frozen reservation in that group.');
        }
        $rows = [];
        foreach ($actual as $id) {
            if (isset($seenIds[$id]) || ! isset($byId[$id]) || $byId[$id]['group_key'] !== $group['group_key'] || $byId[$id]['proposed_user_id'] !== $group['proposed_user_id']) {
                throw new RuntimeException('Approved reservation '.$id.' does not match the frozen candidate.');
            }
            $seenIds[$id] = true;
            $rows[] = $byId[$id];
        }

        return $rows;
    }

    /**
     * @param  list<array{group_key: string, proposed_user_id: int, reservations: int}>  $deferred
     */
    private function assertApprovalScope(mixed $scope, int $approvedGroups, int $approvedRows, int $users, array $deferred): void
    {
        if (! is_array($scope)) {
            throw new RuntimeException('The owner decision file has no approval scope.');
        }
        $this->exactKeys($scope, [
            'approved_groups',
            'approved_reservations',
            'approved_distinct_agencies',
            'deferred_groups',
            'deferred_reservations',
            'deferred_user_id',
            'review_basis',
        ], 'approval scope');
        if (! is_string($scope['review_basis']) || trim($scope['review_basis']) === '') {
            throw new RuntimeException('The owner decision file has no review basis.');
        }
        $deferredReservations = array_sum(array_column($deferred, 'reservations'));
        if ((int) $scope['approved_groups'] !== $approvedGroups
            || (int) $scope['approved_reservations'] !== $approvedRows
            || (int) $scope['approved_distinct_agencies'] !== $users
            || (int) $scope['deferred_groups'] !== count($deferred)
            || (int) $scope['deferred_reservations'] !== $deferredReservations
            || (int) $scope['deferred_user_id'] !== HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID) {
            throw new RuntimeException('The approval scope counts do not match the enumerated groups.');
        }
    }

    /**
     * @param  array<string, array{proposed_user_id: int, reservations: int}>  $groups
     * @param  list<string>  $approvedKeys
     * @param  list<array{group_key: string, proposed_user_id: int, reservations: int}>  $deferred
     */
    private function assertUser60Excluded(array $groups, array $approvedKeys, array $deferred): void
    {
        $deferredKeys = array_fill_keys(array_column($deferred, 'group_key'), true);
        $approved = array_fill_keys($approvedKeys, true);
        foreach ($groups as $key => $group) {
            if ($group['proposed_user_id'] !== HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID) {
                continue;
            }
            if (isset($approved[$key]) || ! isset($deferredKeys[$key])) {
                throw new RuntimeException('A group for user 60 is not excluded from the approved scope.');
            }
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('A frozen CSV could not be read.');
        }
        $header = fgetcsv($handle, 0, ',', '"', '\\');
        if (! is_array($header)) {
            fclose($handle);
            throw new RuntimeException('A frozen CSV has no header.');
        }
        $rows = [];
        while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (count($data) !== count($header)) {
                fclose($handle);
                throw new RuntimeException('A frozen CSV has a malformed row.');
            }
            $row = [];
            foreach ($header as $index => $column) {
                $row[(string) $column] = (string) $data[$index];
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    private function groupKey(string $value): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            throw new RuntimeException('A group key is not the frozen canonical key.');
        }

        return $value;
    }

    private function positiveInt(string $value, string $label): int
    {
        if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            throw new RuntimeException('A frozen '.$label.' is not a positive integer.');
        }

        return (int) $value;
    }
}
