<?php

namespace App\Services\Reservation;

use Illuminate\Support\Facades\DB;

/**
 * Read-only comparison of one Batch 4.1a approval with live attribution rows.
 * It does not approve, attribute, or reverse anything.
 */
final class HistoricalAttributionBatch41aReconcile
{
    public function __construct(
        private readonly HistoricalAttributionBatch41aApproval $approval,
        private readonly HistoricalAttributionBatch41aWriter $writer,
    ) {}

    /**
     * @return array<string, int>
     */
    public function compare(string $approvalPath): array
    {
        $verified = $this->approval->verify($approvalPath);
        $preflight = $this->writer->preflight($approvalPath);
        $approvedIds = [];
        foreach ($verified['rows'] as $row) {
            $approvedIds[$row['reservation_id']] = true;
        }
        $active = DB::table('reservation_attributions')
            ->where('evidence', 'like', HistoricalAttributionBatch41aCatalog::EVIDENCE.':%')
            ->whereNotNull('active_reservation_id')
            ->get(['reservation_id', 'evidence', 'agency_user_id']);
        $activeApproved = 0;
        $problems = 0;
        foreach ($active as $audit) {
            if (! isset($approvedIds[(int) $audit->reservation_id])) {
                $problems++;
                continue;
            }
            $activeApproved++;
        }
        $deferredReservations = 0;
        foreach ($verified['record']['deferred'] ?? [] as $group) {
            if (is_array($group)) {
                $deferredReservations += (int) ($group['reservations'] ?? 0);
            }
        }

        return [
            'frozen_candidates' => count($approvedIds) + $deferredReservations,
            'approved' => count($approvedIds),
            'active_batch41a' => $activeApproved,
            'pending' => $preflight['eligible'],
            'already_done' => $preflight['already_done'],
            'rejected' => $preflight['rejected'],
            'manual_review' => $preflight['manual_review'],
            'changed_since_freeze' => $preflight['changed_since_freeze'],
            'problems' => $problems,
            'deferred_reservations' => $deferredReservations,
            'batch1_active' => $this->activeCount([HistoricalAttributionBatchWriter::EVIDENCE]),
            'batch2_active' => $this->activeCount(array_values(HistoricalAttributionBatch2Preflight::EVIDENCE_BY_CATEGORY)),
            'batch3_active' => $this->activeCount([
                HistoricalAttributionBatch3Catalog::EVIDENCE,
                HistoricalAttributionBatch3Catalog::EVIDENCE_REVIEWED,
            ]),
        ];
    }

    /**
     * @param  list<string>  $evidence
     */
    private function activeCount(array $evidence): int
    {
        return DB::table('reservation_attributions')
            ->whereIn('evidence', $evidence)
            ->whereNotNull('active_reservation_id')
            ->count();
    }
}
