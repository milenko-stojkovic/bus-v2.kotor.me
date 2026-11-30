<?php

namespace App\Services\Reservation;

use RuntimeException;

/**
 * Constants and file guards for the Batch 4.1a attribution workflow.
 *
 * These values do not classify reservations and do not change Batch 1, Batch 2,
 * Batch 3, or Batch 4 discovery.
 */
final class HistoricalAttributionBatch41aCatalog
{
    public const MAX_LIMIT = 50;

    public const DEFERRED_USER_ID = 60;

    public const EXPECTED_APPROVED_GROUPS = 75;

    public const EXPECTED_APPROVED_RESERVATIONS = 427;

    public const EXPECTED_PROPOSED_USERS = 53;

    public const EXPECTED_DEFERRED_GROUPS = 5;

    public const EXPECTED_DEFERRED_RESERVATIONS = 17;

    public const PRODUCTION_MANIFEST_SHA256 = '22eb415db5cd8e889442c39dd69bb27437ef359dc8ef408181a410b3b5f60b9c';

    public const PRODUCTION_DECISION_SHA256 = '0a7d5e063aefd2d7eec0fe65e90a79da90a9f2b1c0e3d760166577a9a5a9069f';

    public const PRODUCTION_PACKAGE_DIRECTORY = '/var/www/vhosts/kotor.me/tmp/v1-batch41a-20261130';

    public const DECISION_DOCUMENT_TYPE = 'batch41a_owner_scope_decision';

    public const DECISION_STATUS = 'approved_for_controlled_attribution_workflow_not_execution';

    public const EVIDENCE = 'v1-phase2-batch41a:registered_email_alias_same_user';

    public const ROLLBACK_EVIDENCE = 'rollback:v1-phase2-batch41a';

    public const CONFIRM_APPROVE = 'APPROVE-V1-BATCH-41A';

    public const CONFIRM_APPLY = 'APPLY-V1-BATCH-41A';

    public const CONFIRM_ROLLBACK = 'ROLLBACK-V1-BATCH-41A';

    /** @var list<string> */
    public const PACKAGE_FILES = [
        'manifest.json',
        'groups.csv',
        'candidates.csv',
        'exclusion-summary.json',
        'checksums.sha256',
    ];

    /** @var list<string> */
    public const REPORT_HEADER = [
        'reservation_id',
        'proposed_user_id',
        'group_key',
        'outcome',
        'reason',
        'evidence',
    ];

    public static function evidenceFor(string $groupKey): string
    {
        return self::EVIDENCE.':'.$groupKey;
    }

    public static function sha256(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if (! is_string($hash)) {
            throw new RuntimeException('The file hash could not be read.');
        }

        return $hash;
    }

    /**
     * @return array<string, mixed>
     */
    public static function readJson(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('The JSON file was not found.');
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('The JSON file is not an object.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public static function writeJson(string $path, array $document): string
    {
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $previous = umask(0077);
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            umask($previous);
            throw new RuntimeException('The JSON file could not be created.');
        }
        try {
            if (fwrite($handle, $json) === false) {
                throw new RuntimeException('The JSON file could not be written.');
            }
        } catch (\Throwable $e) {
            fclose($handle);
            if (is_file($path)) {
                unlink($path);
            }
            umask($previous);
            throw $e;
        }
        fclose($handle);
        umask($previous);
        if (! chmod($path, 0600) && PHP_OS_FAMILY !== 'Windows') {
            throw new RuntimeException('The JSON file could not be restricted.');
        }

        return self::sha256($path);
    }

    public static function directoryAllowed(string $directory): bool
    {
        $realDirectory = realpath($directory);
        $root = realpath(base_path());
        $public = realpath(public_path());
        if ($realDirectory === false || $root === false || ! is_dir($realDirectory)) {
            return false;
        }
        $realDirectory = self::normalize($realDirectory);
        $root = self::normalize($root);
        $public = $public === false ? '' : self::normalize($public);

        return ! self::inside($realDirectory, $root) && ($public === '' || ! self::inside($realDirectory, $public));
    }

    public static function newPrivateFile(string $path, string $awayFrom = ''): bool
    {
        $directory = dirname($path);
        if (! self::directoryAllowed($directory) || is_file($path) || is_dir($path)) {
            return false;
        }
        if ($awayFrom !== '') {
            $away = realpath($awayFrom);
            $realDirectory = realpath($directory);
            if ($away !== false && $realDirectory !== false && self::normalize($away) === self::normalize($realDirectory)) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', strtolower($path)), '/');
    }

    public static function inside(string $directory, string $root): bool
    {
        return $directory === $root || str_starts_with($directory, $root.'/');
    }
}
