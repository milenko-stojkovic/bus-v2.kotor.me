<?php

namespace App\Services\Reservation;

use RuntimeException;
use Throwable;

/**
 * Read-only freeze of warning-free Batch 4.1 groups.
 *
 * The live classifier and group analysis are the source. This class does not
 * approve a group, attribute a reservation, or write a database row. Expected
 * production counts are compared and reported. They are not selection limits.
 */
class HistoricalAttributionBatch41aPreparer
{
    public const FILE_GROUPS = 'groups.csv';

    public const FILE_CANDIDATES = 'candidates.csv';

    public const FILE_EXCLUSION = 'exclusion-summary.json';

    public const FILE_MANIFEST = 'manifest.json';

    public const FILE_CHECKSUMS = 'checksums.sha256';

    public function __construct(private readonly HistoricalAttributionBatch4Diagnostics $diagnostics) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(string $directory): array
    {
        $directory = $this->canonicalDirectory($directory);
        if (! $this->directoryIsEmpty($directory)) {
            throw new RuntimeException('The destination directory is not empty. Preparation will not replace a frozen package.');
        }

        $selection = $this->diagnostics->selectionForBatch41a();
        $package = $this->assemble($selection);
        $created = [];
        try {
            $this->writePackage($directory, $package, $created);
        } catch (Throwable $e) {
            $this->removeCreated($created);
            if ($e instanceof RuntimeException && str_contains($e->getMessage(), 'No candidate files were left')) {
                throw $e;
            }

            throw new RuntimeException('The package could not be written. No candidate files were left.', 0, $e);
        }

        return [
            'read_only' => true,
            'batch41_reservations' => $package['batch41_reservations'],
            'batch41_groups' => $package['batch41_groups'],
            'groups' => count($package['included']),
            'reservations' => count($package['candidates']),
            'deferred_groups' => count($package['deferred']),
            'deferred_reservations' => $package['deferred_reservations'],
            'distinct_users' => $package['distinct_users'],
            'baseline_matches' => $package['baseline_matches'],
            'manifest' => $directory.DIRECTORY_SEPARATOR.self::FILE_MANIFEST,
            'files' => $package['hashes'],
        ];
    }

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    private function assemble(array $selection): array
    {
        $analysis = $selection['analysis'];
        $included = [];
        $deferred = [];
        foreach ($analysis['groups'] as $group) {
            if (! isset($group['members']) || ! is_array($group['members'])) {
                throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
            }
            if ($group['warnings'] === []) {
                $included[] = $group;
            } else {
                $deferred[] = $group;
            }
        }
        $byIdentity = static function (array $left, array $right): int {
            if ($left['proposed_user_id'] !== $right['proposed_user_id']) {
                return $left['proposed_user_id'] <=> $right['proposed_user_id'];
            }

            return $left['historical_name'] <=> $right['historical_name'];
        };
        usort($included, $byIdentity);
        usort($deferred, $byIdentity);

        $candidates = [];
        $seen = [];
        $keys = [];
        foreach ($included as $index => $group) {
            $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey((int) $group['proposed_user_id'], (string) $group['historical_name']);
            if (isset($keys[$key]) || count($group['members']) < 1 || count($group['members']) !== (int) $group['reservations']) {
                throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
            }
            $keys[$key] = true;
            $included[$index]['group_key'] = $key;
            foreach ($group['members'] as $member) {
                $reservationId = (int) $member['reservation_id'];
                if (isset($seen[$reservationId])
                    || (int) $member['proposed_user_id'] !== (int) $group['proposed_user_id']
                    || $member['historical_cohort'] !== true
                    || $member['name_differs_from_registered_user'] !== true
                    || $member['email_owner_match'] !== true
                    || $member['alias_match'] !== true
                    || $member['conflicts'] !== []
                    || $member['ambiguity'] !== []
                    || ! in_array($member['registry_plate_support'], ['exclusive', 'not_exclusive'], true)) {
                    throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
                }
                $seen[$reservationId] = $key;
                $member['group_key'] = $key;
                $candidates[] = $member;
            }
        }
        usort($candidates, static fn (array $left, array $right): int => $left['reservation_id'] <=> $right['reservation_id']);

        $includedReservations = array_sum(array_column($included, 'reservations'));
        $deferredReservations = array_sum(array_column($deferred, 'reservations'));
        $population = (int) $analysis['population']['candidates'];
        if ($includedReservations !== count($candidates)
            || $population !== $includedReservations + $deferredReservations
            || count($analysis['groups']) !== count($included) + count($deferred)) {
            throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
        }
        foreach ($deferred as $index => $group) {
            $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey((int) $group['proposed_user_id'], (string) $group['historical_name']);
            if (isset($keys[$key])) {
                throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
            }
            $keys[$key] = true;
            $deferred[$index]['group_key'] = $key;
            foreach ($group['members'] as $member) {
                if (isset($seen[(int) $member['reservation_id']])) {
                    throw new RuntimeException('Package reconciliation failed. No candidate files were written.');
                }
            }
        }

        $users = [];
        foreach ($included as $group) {
            $users[(int) $group['proposed_user_id']] = true;
        }
        $live = $selection['live'];
        $comparison = [
            'historical' => (int) $live['historical'] === HistoricalAttributionBatch4Diagnostics::VERIFIED_HISTORICAL,
            'attributed' => (int) $live['attributed'] === HistoricalAttributionBatch4Diagnostics::VERIFIED_ATTRIBUTED,
            'unattributed' => (int) $live['unattributed'] === HistoricalAttributionBatch4Diagnostics::VERIFIED_UNATTRIBUTED,
            'batch41_reservations' => $population === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41_CANDIDATES,
            'batch41_groups' => count($analysis['groups']) === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41_GROUPS,
            'batch41a_groups' => count($included) === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41A_GROUPS,
            'batch41a_reservations' => count($candidates) === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41A_RESERVATIONS,
            'batch41b_groups' => count($deferred) === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41B_GROUPS,
            'batch41b_reservations' => $deferredReservations === HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41B_RESERVATIONS,
        ];

        return [
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'cohort_cutoff' => (string) $selection['cohort_cutoff'],
            'live' => [
                'historical' => (int) $live['historical'],
                'attributed' => (int) $live['attributed'],
                'unattributed' => (int) $live['unattributed'],
            ],
            'batch41_reservations' => $population,
            'batch41_groups' => count($analysis['groups']),
            'included' => $included,
            'deferred' => $deferred,
            'candidates' => $candidates,
            'deferred_reservations' => $deferredReservations,
            'distinct_users' => count($users),
            'baseline_matches' => ! in_array(false, $comparison, true),
            'comparison' => $comparison,
            'hashes' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  list<string>  $created
     */
    protected function writePackage(string $directory, array &$package, array &$created): void
    {
        $previousUmask = umask(0077);
        try {
            $this->assertCanonical($directory);
            $groupsPath = $directory.DIRECTORY_SEPARATOR.self::FILE_GROUPS;
            $candidatesPath = $directory.DIRECTORY_SEPARATOR.self::FILE_CANDIDATES;
            $exclusionPath = $directory.DIRECTORY_SEPARATOR.self::FILE_EXCLUSION;
            $manifestPath = $directory.DIRECTORY_SEPARATOR.self::FILE_MANIFEST;
            $checksumPath = $directory.DIRECTORY_SEPARATOR.self::FILE_CHECKSUMS;

            $this->writeGroups($groupsPath, $package['included'], $created);
            $this->writeCandidates($candidatesPath, $package['candidates'], $created);
            $this->writeJson($exclusionPath, $this->exclusionDocument($package), $created);

            $files = [
                self::FILE_GROUPS => $this->sha256($groupsPath),
                self::FILE_CANDIDATES => $this->sha256($candidatesPath),
                self::FILE_EXCLUSION => $this->sha256($exclusionPath),
            ];
            $this->writeJson($manifestPath, $this->manifestDocument($package, $files), $created);
            $files[self::FILE_MANIFEST] = $this->sha256($manifestPath);
            $this->writeChecksums($checksumPath, $files, $created);
            $package['hashes'] = $files;
            $package['hashes'][self::FILE_CHECKSUMS] = $this->sha256($checksumPath);
        } finally {
            umask($previousUmask);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  list<string>  $created
     */
    private function writeGroups(string $path, array $groups, array &$created): void
    {
        $handle = $this->openExclusive($path, $created);
        try {
            $this->putRow($handle, [
                'group_key',
                'proposed_user_id',
                'registered_name',
                'historical_name',
                'reservations',
                'distinct_emails',
                'distinct_plates',
                'exclusive_registry_plate',
                'without_exclusive_registry_plate',
                'supporting',
                'provenance',
                'earliest_created_at',
                'latest_created_at',
                'warnings',
                'review_status',
            ]);
            foreach ($groups as $group) {
                $this->putRow($handle, [
                    $this->spreadsheetText((string) $group['group_key']),
                    $this->spreadsheetText((string) $group['proposed_user_id']),
                    $this->spreadsheetText(HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['registered_name_redacted'])),
                    $this->spreadsheetText(HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['historical_name_redacted'])),
                    $this->spreadsheetText((string) $group['reservations']),
                    $this->spreadsheetText((string) $group['distinct_emails']),
                    $this->spreadsheetText((string) $group['distinct_plates']),
                    $this->spreadsheetText((string) $group['exclusive_registry_plate']),
                    $this->spreadsheetText((string) $group['without_exclusive_registry_plate']),
                    $this->spreadsheetText(implode('|', $group['supporting'])),
                    $this->spreadsheetText(implode('|', $group['provenance'])),
                    $this->spreadsheetText((string) $group['earliest_created_at']),
                    $this->spreadsheetText((string) $group['latest_created_at']),
                    '',
                    'pending_review',
                ]);
            }
        } catch (Throwable $e) {
            fclose($handle);
            throw $e;
        }
        fclose($handle);
        $this->restrict($path);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @param  list<string>  $created
     */
    private function writeCandidates(string $path, array $candidates, array &$created): void
    {
        $handle = $this->openExclusive($path, $created);
        try {
            $this->putRow($handle, [
                'reservation_id',
                'group_key',
                'proposed_user_id',
                'historical_cohort',
                'name_comparison',
                'email_owner_match',
                'alias_match',
                'registry_plate_support',
                'supporting',
                'provenance',
                'conflicts',
                'ambiguity',
                'group_warnings',
            ]);
            foreach ($candidates as $row) {
                $this->putRow($handle, [
                    $this->spreadsheetText((string) $row['reservation_id']),
                    $this->spreadsheetText((string) $row['group_key']),
                    $this->spreadsheetText((string) $row['proposed_user_id']),
                    'yes',
                    'differs_from_registered_name',
                    'yes',
                    'yes',
                    $this->spreadsheetText((string) $row['registry_plate_support']),
                    $this->spreadsheetText(implode('|', $row['supporting'])),
                    $this->spreadsheetText(implode('|', $row['provenance'])),
                    'none',
                    'none',
                    'none',
                ]);
            }
        } catch (Throwable $e) {
            fclose($handle);
            throw $e;
        }
        fclose($handle);
        $this->restrict($path);
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private function exclusionDocument(array $package): array
    {
        $deferred = [];
        foreach ($package['deferred'] as $group) {
            $deferred[] = [
                'group_key' => $group['group_key'],
                'proposed_user_id' => (int) $group['proposed_user_id'],
                'reservations' => (int) $group['reservations'],
                'warnings' => array_values($group['warnings']),
                'registered_name' => HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['registered_name_redacted']),
                'historical_name' => HistoricalAttributionBatch4Diagnostics::redactReviewText((string) $group['historical_name_redacted']),
            ];
        }

        return [
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'input' => [
                'population' => 'batch41',
                'reservations' => $package['batch41_reservations'],
                'groups' => $package['batch41_groups'],
                'rule' => 'Historical cohort, null user_id, no attribution audit, B4-A and B4-C propose the same user, no conflict flag, and no ambiguity flag.',
            ],
            'batch41a' => [
                'reservations' => count($package['candidates']),
                'groups' => count($package['included']),
                'rule' => 'The whole group has no review warning. Included in candidates.csv.',
            ],
            'batch41b' => [
                'reservations' => $package['deferred_reservations'],
                'groups' => count($package['deferred']),
                'rule' => 'The whole group has a review warning. Reserved for later investigation and omitted from candidates.csv.',
            ],
            'reconciles' => $package['batch41_reservations'] === count($package['candidates']) + $package['deferred_reservations']
                && $package['batch41_groups'] === count($package['included']) + count($package['deferred']),
            'deferred_groups' => $deferred,
        ];
    }

    /**
     * @param  array<string, mixed>  $package
     * @param  array<string, string>  $files
     * @return array<string, mixed>
     */
    private function manifestDocument(array $package, array $files): array
    {
        $listed = [];
        foreach ([self::FILE_GROUPS, self::FILE_CANDIDATES, self::FILE_EXCLUSION] as $name) {
            $listed[] = [
                'name' => $name,
                'sha256' => $files[$name],
                'rows' => match ($name) {
                    self::FILE_GROUPS => count($package['included']),
                    self::FILE_CANDIDATES => count($package['candidates']),
                    default => count($package['deferred']),
                },
            ];
        }

        return [
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'frozen' => true,
            'read_only' => true,
            'approval' => false,
            'attribution' => false,
            'generated_at' => $package['generated_at'],
            'cohort_cutoff' => $package['cohort_cutoff'],
            'algorithm' => [
                'id' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ALGORITHM,
                'classifier' => 'HistoricalAttributionBatch4Diagnostics::decide',
                'grouping' => 'proposed_user_id + canonical historical name',
                'group_key' => 'sha256(v1-batch41a + newline + proposed_user_id + newline + canonical historical name)',
                'display_group_ids_are_not_identity' => true,
            ],
            'counts' => [
                'candidate_reservations' => count($package['candidates']),
                'groups' => count($package['included']),
                'distinct_proposed_users' => $package['distinct_users'],
            ],
            'source' => [
                'historical' => $package['live']['historical'],
                'attributed' => $package['live']['attributed'],
                'unattributed' => $package['live']['unattributed'],
                'batch41_reservations' => $package['batch41_reservations'],
                'batch41_groups' => $package['batch41_groups'],
                'batch41b_reservations' => $package['deferred_reservations'],
                'batch41b_groups' => count($package['deferred']),
            ],
            'baseline' => [
                'historical' => HistoricalAttributionBatch4Diagnostics::VERIFIED_HISTORICAL,
                'attributed' => HistoricalAttributionBatch4Diagnostics::VERIFIED_ATTRIBUTED,
                'unattributed' => HistoricalAttributionBatch4Diagnostics::VERIFIED_UNATTRIBUTED,
                'batch41_reservations' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41_CANDIDATES,
                'batch41_groups' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41_GROUPS,
                'batch41a_reservations' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41A_RESERVATIONS,
                'batch41a_groups' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41A_GROUPS,
                'batch41b_reservations' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41B_RESERVATIONS,
                'batch41b_groups' => HistoricalAttributionBatch4Diagnostics::VERIFIED_BATCH41B_GROUPS,
            ],
            'baseline_comparison' => $package['comparison'],
            'baseline_matches' => $package['baseline_matches'],
            'selection_criteria' => [
                'historical cohort before the cutoff',
                'reservations.user_id is null',
                'no attribution audit record',
                'B4-A and B4-C both present',
                'both signals propose the same registered user',
                'no conflict flag',
                'no ambiguity flag',
                'every reservation in the group has no review warning',
            ],
            'exclusion_criteria' => [
                'a review warning on any reservation defers the whole group to batch 4.1b',
                'deferred groups are omitted from candidates.csv',
            ],
            'files' => $listed,
            'verification' => [
                'algorithm' => 'sha256',
                'rule' => 'Hash groups.csv, candidates.csv, and exclusion-summary.json and compare them with files. Then hash manifest.json and compare it with checksums.sha256. A mismatch means the package was changed after it was frozen.',
            ],
        ];
    }

    /**
     * @param  array<string, string>  $files
     */
    /**
     * @param  list<string>  $created
     */
    private function writeChecksums(string $path, array $files, array &$created): void
    {
        $lines = '';
        foreach ([self::FILE_GROUPS, self::FILE_CANDIDATES, self::FILE_EXCLUSION, self::FILE_MANIFEST] as $name) {
            $lines .= $files[$name].'  '.$name."\n";
        }
        $handle = $this->openExclusive($path, $created);
        if (fwrite($handle, $lines) === false) {
            fclose($handle);
            throw new RuntimeException('The checksum file could not be written.');
        }
        fclose($handle);
        $this->restrict($path);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $created
     */
    private function writeJson(string $path, array $document, array &$created): void
    {
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $handle = $this->openExclusive($path, $created);
        if (fwrite($handle, $json."\n") === false) {
            fclose($handle);
            throw new RuntimeException('The JSON file could not be written.');
        }
        fclose($handle);
        $this->restrict($path);
    }

    /**
     * A leading apostrophe is an Excel text marker. It is not part of the value,
     * the canonical name, or the group key. Ordinary text is left unchanged.
     */
    private function spreadsheetText(string $value): string
    {
        if (preg_match('/^\s*[=+\-@\t\r]/u', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  list<string>  $created
     * @return resource
     */
    private function openExclusive(string $path, array &$created)
    {
        $this->assertCanonical(dirname($path));
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('A package file could not be created.');
        }
        $created[] = $path;
        $this->restrict($path);

        return $handle;
    }

    private function restrict(string $path): void
    {
        if (! chmod($path, 0600)) {
            throw new RuntimeException('The package file could not be restricted.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0777) !== 0600) {
            throw new RuntimeException('The package file could not be restricted.');
        }
    }

    private function canonicalDirectory(string $directory): string
    {
        if (! $this->directoryAllowed($directory)) {
            throw new RuntimeException('The destination directory must already exist outside the repository and the public document root.');
        }
        $realDirectory = realpath($directory);
        if ($realDirectory === false) {
            throw new RuntimeException('The destination directory must already exist outside the repository and the public document root.');
        }

        return $realDirectory;
    }

    private function assertCanonical(string $directory): void
    {
        $realDirectory = realpath($directory);
        if ($realDirectory === false || $this->normalizePath($realDirectory) !== $this->normalizePath($directory) || ! $this->directoryAllowed($realDirectory)) {
            throw new RuntimeException('The destination directory must already exist outside the repository and the public document root.');
        }
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $fields
     */
    private function putRow($handle, array $fields): void
    {
        if (fputcsv($handle, $fields, ',', '"', '\\', "\n") === false) {
            throw new RuntimeException('A package file could not be written.');
        }
    }

    private function sha256(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if (! is_string($hash)) {
            throw new RuntimeException('A package file could not be hashed.');
        }

        return $hash;
    }

    private function directoryAllowed(string $directory): bool
    {
        $realDirectory = realpath($directory);
        $root = realpath(base_path());
        $public = realpath(public_path());
        if ($realDirectory === false || $root === false || ! is_dir($realDirectory)) {
            return false;
        }
        $realDirectory = $this->normalizePath($realDirectory);
        $root = $this->normalizePath($root);
        $public = $public === false ? '' : $this->normalizePath($public);

        return ! $this->inside($realDirectory, $root) && ($public === '' || ! $this->inside($realDirectory, $public));
    }

    private function directoryIsEmpty(string $directory): bool
    {
        $entries = scandir($directory);
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $created
     */
    private function removeCreated(array $created): void
    {
        foreach (array_reverse($created) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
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
