<?php

namespace App\Services\Reservation;

use RuntimeException;
use Throwable;

/**
 * Private Batch 4.1a outcome file.
 *
 * The file is created before the first attribution or reversal. A later write
 * failure does not remove a report after database rows have committed, and it
 * does not claim those rows were rolled back.
 */
final class HistoricalAttributionBatch41aReport
{
    public function begin(string $path): void
    {
        $previous = umask(0077);
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            umask($previous);
            throw new RuntimeException('The report file could not be created.');
        }
        try {
            $this->putRow($handle, HistoricalAttributionBatch41aCatalog::REPORT_HEADER);
        } catch (Throwable $e) {
            fclose($handle);
            $this->discard($path);
            umask($previous);
            throw $e;
        }
        fclose($handle);
        umask($previous);
        chmod($path, 0600);
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    public function append(string $path, array $rows, bool $databaseCommitted): void
    {
        if (! is_file($path)) {
            throw new RuntimeException($this->failureMessage($databaseCommitted));
        }
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            throw new RuntimeException($this->failureMessage($databaseCommitted));
        }
        try {
            foreach ($rows as $row) {
                $line = [];
                foreach (HistoricalAttributionBatch41aCatalog::REPORT_HEADER as $column) {
                    $line[] = (string) ($row[$column] ?? '');
                }
                $this->putRow($handle, $line);
            }
        } catch (Throwable $e) {
            fclose($handle);
            if (! $databaseCommitted) {
                $this->discard($path);
            }
            throw new RuntimeException($this->failureMessage($databaseCommitted), 0, $e);
        }
        fclose($handle);
        chmod($path, 0600);
    }

    public function discard(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    private function failureMessage(bool $databaseCommitted): string
    {
        if ($databaseCommitted) {
            return 'The execution report could not be finished. Database rows committed by this invocation were not rolled back. Reconcile before retrying. A retry does not duplicate an exact completed attribution.';
        }

        return 'The report file could not be written.';
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $fields
     */
    private function putRow($handle, array $fields): void
    {
        if (fputcsv($handle, $fields, ',', '"', '\\', "\n") === false) {
            throw new RuntimeException('The report file could not be written.');
        }
    }
}
