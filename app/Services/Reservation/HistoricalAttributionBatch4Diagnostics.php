<?php

namespace App\Services\Reservation;

use App\Support\ReservationOrigin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only profile of the remaining historical V1 reservations.
 *
 * Discovery labels are not attribution rules. Nothing in this class writes,
 * approves, or calls an attribution writer. A Batch 3 name heuristic is not
 * used as evidence for another reservation. A reservation linked to a user
 * without an attribution audit is uncertain provenance, not proof of native
 * account creation.
 *
 * The reads share one transaction. This repository does not set an isolation
 * level. MariaDB's default REPEATABLE READ is the assumed snapshot.
 * SQLite tests run on one connection and do not prove MariaDB isolation.
 */
final class HistoricalAttributionBatch4Diagnostics
{
    public const SAMPLE_LIMIT = 5;

    private const CHUNK = 500;

    /**
     * Conflict flags grouped for reporting. Ambiguity flags are not conflicts.
     * A reservation is counted once per family even when it carries two flags
     * from that family.
     *
     * @var array<string, list<string>>
     */
    private const CONFLICT_FAMILIES = [
        'competing_proposals' => ['proposals_disagree'],
        'ambiguous_or_shared_contact' => ['alias_ambiguous', 'trusted_email_multi_agency', 'email_multi_user'],
        'vehicle_ownership' => ['vehicle_fk_other_user'],
        'plate_sharing' => ['trusted_plate_multi_agency', 'registry_plate_other_agency'],
    ];

    /** Last owner-verified production snapshot. Not a live query. */
    public const VERIFIED_HISTORICAL = 21342;

    public const VERIFIED_ATTRIBUTED = 9361;

    public const VERIFIED_UNATTRIBUTED = 11981;

    public const VERIFIED_BATCH1_ACTIVE = 4609;

    public const VERIFIED_BATCH2_ACTIVE = 2696;

    public const VERIFIED_BATCH3_ACTIVE = 2056;

    public const VERIFIED_BATCH3_REGULAR = 2052;

    public const VERIFIED_BATCH3_REVIEWED = 4;

    /**
     * Prior production snapshot of B4-A with B4-C, minus rows that carried a
     * conflict flag (1,276 - 190). This population also requires an empty
     * ambiguity list, so a live count may be lower. The comparison is reported.
     * It does not change classification.
     */
    public const VERIFIED_BATCH41_CANDIDATES = 1086;

    /** Prior production snapshot of Batch 4.1 groups. Not a selection limit. */
    public const VERIFIED_BATCH41_GROUPS = 98;

    public const VERIFIED_BATCH41A_GROUPS = 80;

    public const VERIFIED_BATCH41A_RESERVATIONS = 444;

    public const VERIFIED_BATCH41B_GROUPS = 18;

    public const VERIFIED_BATCH41B_RESERVATIONS = 642;

    public const BATCH41A_ID = 'v1-batch41a';

    /**
     * Identity of this freeze. It does not change B4-A through B4-E.
     * The group key is sha256 of this prefix, the user id, and the canonical name.
     */
    public const BATCH41A_ALGORITHM = 'v1-batch41a:warning_free_same_user_b4a_b4c:1';

    /**
     * @return array<string, mixed>
     */
    public function collect(?int $reservationId = null): array
    {
        if (! Schema::hasTable('reservation_attributions')) {
            throw new RuntimeException('The reservation_attributions table is missing. This diagnostic does not migrate.');
        }

        return DB::transaction(function () use ($reservationId): array {
            return $this->collectFromSnapshot($reservationId);
        });
    }

    /**
     * Read-only groups of B4-A/B4-C rows that propose one user and carry no
     * conflict or ambiguity flag. Grouping is not approval.
     *
     * @return array<string, mixed>
     */
    public function analyzeGroups(): array
    {
        if (! Schema::hasTable('reservation_attributions')) {
            throw new RuntimeException('The reservation_attributions table is missing. This diagnostic does not migrate.');
        }

        return DB::transaction(function (): array {
            return $this->groupsFromSnapshot($this->discoverySnapshot());
        });
    }

    /**
     * One snapshot of the Batch 4.1 groups, including the reservation rows that
     * formed each group. This is not approval and it does not write.
     *
     * @return array<string, mixed>
     */
    public function selectionForBatch41a(): array
    {
        if (! Schema::hasTable('reservation_attributions')) {
            throw new RuntimeException('The reservation_attributions table is missing. This diagnostic does not migrate.');
        }

        return DB::transaction(function (): array {
            $snapshot = $this->discoverySnapshot();

            return [
                'read_only' => true,
                'cohort_cutoff' => ReservationOrigin::IMPORTED_BEFORE,
                'live' => $snapshot['live'],
                'analysis' => $this->groupsFromSnapshot($snapshot, true),
            ];
        });
    }

    /**
     * Stable identity from the canonical user id and historical name.
     * Redacted display text is not an input.
     */
    public static function batch41GroupKey(int $userId, string $canonicalName): string
    {
        return hash('sha256', self::BATCH41A_ID."\n".$userId."\n".$canonicalName);
    }

    /**
     * @return array<string, mixed>
     */
    private function collectFromSnapshot(?int $focusId = null): array
    {
        $snapshot = $this->discoverySnapshot();
        $users = $snapshot['users'];
        $registryPlates = $snapshot['registryPlates'];
        $vehicleUsers = $snapshot['vehicleUsers'];
        $audits = $snapshot['audits'];
        $rows = $snapshot['rows'];
        $trustedEmail = $snapshot['trustedEmail'];
        $trustedPlate = $snapshot['trustedPlate'];
        $batch3Email = $snapshot['batch3Email'];
        $reviewedEmail = $snapshot['reviewedEmail'];
        $batch3Plate = $snapshot['batch3Plate'];
        $live = $snapshot['live'];
        $reference = $snapshot['reference'];
        $inconsistent = $snapshot['inconsistent'];

        $quality = $this->emptyQuality();
        $categories = [
            'b4a' => [],
            'b4b' => [],
            'b4c' => [],
            'b4d' => [],
            'b4e' => [],
        ];
        $agencies = [
            'b4a' => [],
            'b4b' => [],
            'b4c' => [],
            'b4d' => [],
        ];
        $pairs = [
            'b4a_b4b' => 0,
            'b4a_b4c' => 0,
            'b4a_b4d' => 0,
            'b4b_b4c' => 0,
            'b4b_b4d' => 0,
            'b4c_b4d' => 0,
        ];
        $any = [];
        $multiple = 0;
        $contradictory = 0;
        $threeOrMore = 0;
        $weak = [
            'batch3_email_only' => 0,
            'reviewed_email_only' => 0,
            'uncertain_post_cutoff_email_only' => 0,
            'alias_without_support' => 0,
        ];
        $samples = [
            'b4a' => [],
            'b4b' => [],
            'b4c' => [],
            'b4d' => [],
            'b4e' => [],
        ];
        $open = 0;
        $excluded = 0;

        $uncertainEmail = $this->uncertainEmailCounts($rows);
        $evidence = $this->emptyEvidence();
        $focus = $focusId === null || isset($rows[$focusId]) ? null : [
            'id' => $focusId,
            'status' => 'missing',
        ];

        foreach ($rows as $id => $row) {
            $isFocus = $focusId !== null && $id === $focusId;
            if ($isFocus) {
                $focus = $this->focusShell($row, $audits[$id] ?? []);
            }
            if (! $row['historical'] || $row['user_id'] !== null) {
                continue;
            }

            $this->accumulateQuality($quality, $row, $users, $registryPlates, $trustedPlate);
            $auditRows = $audits[$id] ?? [];
            if ($auditRows !== []) {
                $excluded++;

                continue;
            }

            $open++;
            $decision = $this->decide(
                $row,
                $users,
                $registryPlates,
                $vehicleUsers,
                $trustedEmail,
                $trustedPlate,
                $batch3Email,
                $reviewedEmail,
                $uncertainEmail
            );
            $bucket = null;
            foreach (['b4a', 'b4b', 'b4c', 'b4d'] as $signal) {
                if (! isset($decision['proposals'][$signal])) {
                    continue;
                }
                $categories[$signal][$id] = true;
                $agencies[$signal][$decision['proposals'][$signal]] = true;
                if (count($samples[$signal]) < self::SAMPLE_LIMIT) {
                    $samples[$signal][] = $decision['sample'];
                }
            }
            $signalCount = count($decision['proposals']);
            if ($signalCount === 0) {
                $categories['b4e'][$id] = true;
                if (count($samples['b4e']) < self::SAMPLE_LIMIT) {
                    $samples['b4e'][] = $decision['sample'];
                }
            } else {
                $any[$id] = true;
            }
            if ($signalCount >= 2) {
                $threeOrMore += $signalCount >= 3 ? 1 : 0;
                foreach (array_keys($pairs) as $pair) {
                    [$left, $right] = explode('_', $pair);
                    if (isset($decision['proposals'][$left], $decision['proposals'][$right])) {
                        $pairs[$pair]++;
                    }
                }
            }
            $proposedIds = array_values(array_unique(array_map('intval', $decision['proposals'])));
            if (count($proposedIds) > 1) {
                $multiple++;
            }
            if ($decision['contradictory']) {
                $contradictory++;
                $this->tallyConflict($evidence, $decision['sample']['conflicting']);
            }
            foreach ($weak as $key => $unused) {
                if (in_array($key, $decision['weak'], true)) {
                    $weak[$key]++;
                }
            }
            $cell = $this->overlapCell($decision['proposals']);
            if ($cell !== null) {
                $evidence['overlap_cells'][$cell]++;
                if ($cell === 'three_or_more') {
                    foreach (['b4a', 'b4b', 'b4c', 'b4d'] as $signal) {
                        if (isset($decision['proposals'][$signal])) {
                            $evidence['three_with'][$signal]++;
                        }
                    }
                }
            }
            if (isset($decision['proposals']['b4a'])) {
                $emailOwner = (int) $decision['proposals']['b4a'];
                $bucket = $this->b4aBucket($row, $users, $emailOwner);
                $evidence['b4a_buckets'][$bucket]++;
                $evidence['by_agency'][$emailOwner] = ($evidence['by_agency'][$emailOwner] ?? 0) + 1;
                $name = $row['name'];
                $evidence['by_name'][$name] = ($evidence['by_name'][$name] ?? 0) + 1;
                $evidence['by_agency_name'][$emailOwner][$name] = ($evidence['by_agency_name'][$emailOwner][$name] ?? 0) + 1;
                if (! isset($decision['proposals']['b4c']) && ! isset($decision['proposals']['b4d'])) {
                    $evidence['a_without_c_or_d']['reservations']++;
                    $reason = $this->aOnlyAliasFailure($row, $users, $emailOwner);
                    $evidence['a_without_c_or_d'][$reason]++;
                }
            }
            if (isset($decision['proposals']['b4a'], $decision['proposals']['b4c'])) {
                $this->tallyAc($evidence, $decision, $registryPlates[$row['plate']] ?? []);
            }
            if ($isFocus) {
                $focus = $this->focusCandidate($row, $decision, $bucket, $cell);
            }
        }

        ksort($quality['status']);
        $quality = $this->finishQuality($quality);

        return [
            'read_only' => true,
            'baseline' => $this->baseline($live),
            'live' => $live,
            'reference' => $reference,
            'inconsistencies' => $this->packInconsistencies($inconsistent),
            'discovery_population' => $open,
            'excluded_from_discovery' => $excluded,
            'quality' => $quality,
            'categories' => [
                'b4a' => ['reservations' => count($categories['b4a']), 'distinct_agencies' => count($agencies['b4a'])],
                'b4b' => ['reservations' => count($categories['b4b']), 'distinct_agencies' => count($agencies['b4b'])],
                'b4c' => ['reservations' => count($categories['b4c']), 'distinct_agencies' => count($agencies['b4c'])],
                'b4d' => ['reservations' => count($categories['b4d']), 'distinct_agencies' => count($agencies['b4d'])],
                'b4e' => ['reservations' => count($categories['b4e']), 'distinct_agencies' => 0],
            ],
            'overlap' => [
                'pairs' => $pairs,
                'three_or_more' => $threeOrMore,
                'any_of_abcd' => count($any),
                'multiple_proposed_agencies' => $multiple,
                'contradictory' => $contradictory,
                'no_credible_candidate' => count($categories['b4e']),
            ],
            'weak' => $weak,
            'samples' => $samples,
            'batch3_plate_groups' => count($batch3Plate),
            'evidence' => $this->finishEvidence($evidence, count($categories['b4a']), count($categories['b4c']), count($categories['b4d']), count($any), $threeOrMore, $pairs['b4a_b4c'], $contradictory),
            'reservation' => $focus,
        ];
    }

    /**
     * One primary name bucket per B4-A row. Earlier checks win.
     * Email-owner alias compatibility is first, then a unique other agency,
     * then an ambiguous alias, then an exact canonical name of another agency.
     *
     * @param  array<string, mixed>  $row
     * @param  array{by_id: array<int, array{email: string, name: string, alias: string}>, emails: array<string, list<int>>, names: array<string, list<int>>, aliases: array<string, list<int>>}  $users
     */
    private function b4aBucket(array $row, array $users, int $emailOwner): string
    {
        $alias = (string) $row['alias'];
        $ownerAlias = (string) ($users['by_id'][$emailOwner]['alias'] ?? '');
        if ($alias !== '' && $ownerAlias !== '' && $alias === $ownerAlias) {
            return 'alias_matches_email_owner';
        }
        $aliasUser = $this->uniqueAliasUser((string) $row['name'], $alias, $users);
        if ($aliasUser > 0 && $aliasUser !== $emailOwner) {
            return 'alias_matches_other_agency';
        }
        if ($aliasUser === -1) {
            return 'ambiguous_alias';
        }
        foreach ($users['names'][(string) $row['name']] ?? [] as $nameOwner) {
            if ($nameOwner !== $emailOwner) {
                return 'canonical_name_matches_other_agency';
            }
        }

        return 'unresolved_name';
    }

    /**
     * Why a B4-A row that is neither B4-C nor B4-D failed the current alias rule.
     *
     * @param  array<string, mixed>  $row
     * @param  array{by_id: array<int, array{email: string, name: string, alias: string}>, emails: array<string, list<int>>, names: array<string, list<int>>, aliases: array<string, list<int>>}  $users
     */
    private function aOnlyAliasFailure(array $row, array $users, int $emailOwner): string
    {
        if ((string) $row['alias'] === '') {
            return 'no_alias_key';
        }
        $aliasUser = $this->uniqueAliasUser((string) $row['name'], (string) $row['alias'], $users);
        if ($aliasUser === -1) {
            return 'ambiguous_alias';
        }
        if ($aliasUser === 0) {
            return 'alias_matches_no_user';
        }
        if ($aliasUser === $emailOwner) {
            return 'alias_email_owner_blocked';
        }

        return 'other_alias_without_support';
    }

    /**
     * @param  array<string, int>  $proposals
     */
    private function overlapCell(array $proposals): ?string
    {
        $present = [];
        foreach (['b4a' => 'a', 'b4b' => 'b', 'b4c' => 'c', 'b4d' => 'd'] as $key => $letter) {
            if (isset($proposals[$key])) {
                $present[] = $letter;
            }
        }
        if ($present === []) {
            return null;
        }
        if (count($present) >= 3) {
            return 'three_or_more';
        }

        return [
            'a' => 'a_only',
            'b' => 'b_only',
            'c' => 'c_only',
            'd' => 'd_only',
            'a,b' => 'ab_only',
            'a,c' => 'ac_only',
            'a,d' => 'ad_only',
            'b,c' => 'bc_only',
            'b,d' => 'bd_only',
            'c,d' => 'cd_only',
        ][implode(',', $present)];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $decision
     * @param  list<int>  $registryOwners
     */
    private function tallyAc(array &$evidence, array $decision, array $registryOwners): void
    {
        $emailOwner = (int) $decision['proposals']['b4a'];
        $aliasOwner = (int) $decision['proposals']['b4c'];
        if ($emailOwner === $aliasOwner) {
            if ($registryOwners === [$emailOwner]) {
                $evidence['ac']['same_user_exclusive_plate']++;
            } else {
                $evidence['ac']['same_user_without_exclusive_plate']++;
            }
        } else {
            $evidence['ac']['different_user']++;
        }
        if ($decision['sample']['conflicting'] !== []) {
            $evidence['ac']['with_conflict']++;
        }
        foreach ($decision['sample']['ambiguity'] as $flag) {
            if ($flag !== 'no_signal') {
                $evidence['ac']['with_ambiguity']++;
                break;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  list<string>  $flags
     */
    private function tallyConflict(array &$evidence, array $flags): void
    {
        $sorted = $flags;
        sort($sorted);
        foreach ($sorted as $flag) {
            $evidence['conflict_flags'][$flag] = ($evidence['conflict_flags'][$flag] ?? 0) + 1;
        }
        $combo = implode('|', $sorted);
        $evidence['conflict_combinations'][$combo] = ($evidence['conflict_combinations'][$combo] ?? 0) + 1;
        $known = [];
        foreach (self::CONFLICT_FAMILIES as $family => $members) {
            $known = array_merge($known, $members);
            if (array_intersect($sorted, $members) !== []) {
                $evidence['conflict_families'][$family]++;
            }
        }
        if (array_diff($sorted, $known) !== []) {
            $evidence['conflict_families']['other_conflict']++;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyEvidence(): array
    {
        return [
            'b4a_buckets' => [
                'alias_matches_email_owner' => 0,
                'alias_matches_other_agency' => 0,
                'ambiguous_alias' => 0,
                'canonical_name_matches_other_agency' => 0,
                'unresolved_name' => 0,
            ],
            'ac' => [
                'same_user_exclusive_plate' => 0,
                'same_user_without_exclusive_plate' => 0,
                'different_user' => 0,
                'with_conflict' => 0,
                'with_ambiguity' => 0,
            ],
            'a_without_c_or_d' => [
                'reservations' => 0,
                'no_alias_key' => 0,
                'alias_matches_no_user' => 0,
                'ambiguous_alias' => 0,
                'other_alias_without_support' => 0,
                'alias_email_owner_blocked' => 0,
            ],
            'conflict_flags' => [],
            'conflict_combinations' => [],
            'conflict_families' => [
                'competing_proposals' => 0,
                'ambiguous_or_shared_contact' => 0,
                'vehicle_ownership' => 0,
                'plate_sharing' => 0,
                'other_conflict' => 0,
            ],
            'overlap_cells' => [
                'a_only' => 0,
                'ac_only' => 0,
                'ad_only' => 0,
                'c_only' => 0,
                'cd_only' => 0,
                'd_only' => 0,
                'b_only' => 0,
                'ab_only' => 0,
                'bc_only' => 0,
                'bd_only' => 0,
                'three_or_more' => 0,
            ],
            'three_with' => ['b4a' => 0, 'b4b' => 0, 'b4c' => 0, 'b4d' => 0],
            'by_agency' => [],
            'by_name' => [],
            'by_agency_name' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, int>  $acPair
     * @return array<string, mixed>
     */
    private function finishEvidence(array $evidence, int $b4a, int $b4c, int $b4d, int $unique, int $threeOrMore, int $acPair, int $contradictory): array
    {
        ksort($evidence['conflict_flags']);
        ksort($evidence['conflict_combinations']);
        ksort($evidence['by_agency']);
        ksort($evidence['by_name']);
        ksort($evidence['by_agency_name']);
        $cells = $evidence['overlap_cells'];
        $three = $evidence['three_with'];
        $aFromCells = $cells['a_only'] + $cells['ab_only'] + $cells['ac_only'] + $cells['ad_only'] + $three['b4a'];
        $cFromCells = $cells['c_only'] + $cells['ac_only'] + $cells['bc_only'] + $cells['cd_only'] + $three['b4c'];
        $dFromCells = $cells['d_only'] + $cells['ad_only'] + $cells['bd_only'] + $cells['cd_only'] + $three['b4d'];
        $cellSum = array_sum($cells);
        $bucketSum = array_sum($evidence['b4a_buckets']);
        $without = $evidence['a_without_c_or_d'];
        $reasonSum = $without['no_alias_key']
            + $without['alias_matches_no_user']
            + $without['ambiguous_alias']
            + $without['other_alias_without_support']
            + $without['alias_email_owner_blocked'];
        $acSum = $evidence['ac']['same_user_exclusive_plate']
            + $evidence['ac']['same_user_without_exclusive_plate']
            + $evidence['ac']['different_user'];
        $comboSum = array_sum($evidence['conflict_combinations']);
        $evidence['reconciliation_agrees'] = $cellSum === $unique
            && $cells['three_or_more'] === $threeOrMore
            && $aFromCells === $b4a
            && $cFromCells === $b4c
            && $dFromCells === $b4d
            && $bucketSum === $b4a
            && $reasonSum === $without['reservations']
            && $acSum === $acPair
            && $comboSum === $contradictory;
        $largestId = null;
        $largestCount = 0;
        foreach ($evidence['by_agency'] as $agencyId => $count) {
            if ($count > $largestCount || ($count === $largestCount && ($largestId === null || (int) $agencyId < $largestId))) {
                $largestId = (int) $agencyId;
                $largestCount = (int) $count;
            }
        }
        $evidence['distinct_agencies'] = count($evidence['by_agency']);
        $evidence['distinct_names'] = count($evidence['by_name']);
        $evidence['largest_agency_id'] = $largestId;
        $evidence['largest_agency_count'] = $largestCount;

        return $evidence;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{active: bool, agency: int, family: string}>  $auditRows
     * @return array<string, mixed>
     */
    private function focusShell(array $row, array $auditRows): array
    {
        $shell = [
            'id' => $row['id'],
            'status' => 'pending',
            'masked_email' => self::maskEmail((string) $row['email']),
            'normalized_name' => $row['name'],
            'signals' => [],
            'proposed_user_id' => null,
            'proposed_user_ids' => [],
            'supporting' => [],
            'conflicting' => [],
            'provenance' => [],
            'ambiguity' => [],
            'b4a_bucket' => null,
            'overlap_cell' => null,
            'weak_reviewed_name' => false,
            'weak_batch3_email' => false,
        ];
        if (! $row['historical']) {
            $shell['status'] = 'outside_cohort';
        } elseif ($row['user_id'] !== null) {
            $shell['status'] = 'attributed';
            $shell['linked_user_id'] = $row['user_id'];
        } elseif ($auditRows !== []) {
            $shell['status'] = 'excluded_by_audit';
        }

        return $shell;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function focusCandidate(array $row, array $decision, ?string $bucket, ?string $cell): array
    {
        $sample = $decision['sample'];

        return [
            'id' => $row['id'],
            'status' => $decision['proposals'] === [] ? 'no_credible_candidate' : 'candidate',
            'masked_email' => $sample['masked_email'],
            'normalized_name' => $row['name'],
            'signals' => $sample['signals'],
            'proposed_user_id' => $sample['proposed_user_id'],
            'proposed_user_ids' => $sample['proposed_user_ids'],
            'supporting' => $sample['supporting'],
            'conflicting' => $sample['conflicting'],
            'provenance' => $sample['anchor_provenance'],
            'ambiguity' => $sample['ambiguity'],
            'b4a_bucket' => $bucket,
            'overlap_cell' => $cell,
            'weak_reviewed_name' => in_array('reviewed_name_email_seen', $sample['ambiguity'], true),
            'weak_batch3_email' => in_array('batch3_email_seen', $sample['ambiguity'], true),
        ];
    }

    /**
     * @param  array<string, int>  $live
     * @return array{matches: bool, deviations: list<string>}
     */
    private function baseline(array $live): array
    {
        $expected = [
            'historical' => self::VERIFIED_HISTORICAL,
            'attributed' => self::VERIFIED_ATTRIBUTED,
            'unattributed' => self::VERIFIED_UNATTRIBUTED,
            'batch1_active' => self::VERIFIED_BATCH1_ACTIVE,
            'batch2_active' => self::VERIFIED_BATCH2_ACTIVE,
            'batch3_active' => self::VERIFIED_BATCH3_ACTIVE,
            'batch3_regular_active' => self::VERIFIED_BATCH3_REGULAR,
            'batch3_reviewed_active' => self::VERIFIED_BATCH3_REVIEWED,
        ];
        $deviations = [];
        foreach ($expected as $key => $verified) {
            if ($live[$key] !== $verified) {
                $deviations[] = $key.': live '.$live[$key].', verified '.$verified;
            }
        }

        return [
            'matches' => $deviations === [],
            'deviations' => $deviations,
        ];
    }

    /**
     * @param  array<string, list<int>>  $groups
     * @return array<string, mixed>
     */
    private function packInconsistencies(array $groups): array
    {
        $packed = ['total' => 0];
        foreach ($groups as $key => $ids) {
            $ids = array_values(array_unique($ids));
            sort($ids);
            $packed[$key] = count($ids);
            $packed['ids'][$key] = array_slice($ids, 0, 20);
            $packed['total'] += count($ids);
        }

        return $packed;
    }

    /**
     * @return array<string, mixed>
     */
    private function discoverySnapshot(): array
    {
        $users = $this->loadUsers();
        $registryPlates = $this->loadRegistryPlates();
        $vehicleUsers = $this->loadVehicleUsers();
        $audits = $this->loadAudits();
        $rows = $this->loadReservations();

        $trustedEmail = [];
        $trustedPlate = [];
        $batch3Email = [];
        $reviewedEmail = [];
        $batch3Plate = [];

        $live = [
            'historical' => 0,
            'attributed' => 0,
            'unattributed' => 0,
            'batch1_active' => 0,
            'batch2_active' => 0,
            'batch3_active' => 0,
            'batch3_regular_active' => 0,
            'batch3_reviewed_active' => 0,
            'other_active' => 0,
        ];
        $reference = [
            'post_cutoff' => 0,
            'post_cutoff_user_linked' => 0,
            'post_cutoff_guest' => 0,
            'created_at_null' => 0,
        ];
        $inconsistent = [
            'unattributed_with_active_audit' => [],
            'unattributed_with_closed_audit' => [],
            'attributed_without_active_audit' => [],
            'user_id_disagrees_with_active_audit' => [],
            'active_audit_outside_cohort' => [],
        ];

        foreach ($audits as $reservationId => $auditRows) {
            if (! isset($rows[$reservationId])) {
                foreach ($auditRows as $audit) {
                    if ($audit['active']) {
                        $inconsistent['active_audit_outside_cohort'][] = $reservationId;
                        break;
                    }
                }
            }
        }

        foreach ($rows as $id => $row) {
            if (! $row['historical']) {
                if ($row['created_at'] === null) {
                    $reference['created_at_null']++;
                } else {
                    $reference['post_cutoff']++;
                    if ($row['user_id'] === null) {
                        $reference['post_cutoff_guest']++;
                    } else {
                        $reference['post_cutoff_user_linked']++;
                    }
                }
                if ($this->activeAudit($audits[$id] ?? []) !== null) {
                    $inconsistent['active_audit_outside_cohort'][] = $id;
                }

                continue;
            }

            $live['historical']++;
            $active = $this->activeAudit($audits[$id] ?? []);
            if ($row['user_id'] === null) {
                $live['unattributed']++;
            } else {
                $live['attributed']++;
            }

            if ($active === null) {
                if ($row['user_id'] !== null) {
                    $inconsistent['attributed_without_active_audit'][] = $id;
                } elseif (($audits[$id] ?? []) !== []) {
                    $inconsistent['unattributed_with_closed_audit'][] = $id;
                }

                continue;
            }

            if ($active['family'] === 'batch1') {
                $live['batch1_active']++;
            } elseif ($active['family'] === 'batch2') {
                $live['batch2_active']++;
            } elseif ($active['family'] === 'batch3' || $active['family'] === 'batch3_reviewed') {
                $live['batch3_active']++;
                if ($active['family'] === 'batch3_reviewed') {
                    $live['batch3_reviewed_active']++;
                } else {
                    $live['batch3_regular_active']++;
                }
            } else {
                $live['other_active']++;
            }

            if ($row['user_id'] === null) {
                $inconsistent['unattributed_with_active_audit'][] = $id;

                continue;
            }
            if ($row['user_id'] !== $active['agency']) {
                $inconsistent['user_id_disagrees_with_active_audit'][] = $id;

                continue;
            }

            if ($row['email'] !== '') {
                if ($active['family'] === 'batch1' || $active['family'] === 'batch2') {
                    $trustedEmail[$row['email']][$active['agency']][$id] = $active['family'];
                } elseif ($active['family'] === 'batch3') {
                    $batch3Email[$row['email']][$active['agency']][$id] = true;
                } elseif ($active['family'] === 'batch3_reviewed') {
                    $reviewedEmail[$row['email']][$active['agency']][$id] = true;
                }
            }
            if ($row['plate'] !== '') {
                if ($active['family'] === 'batch1' || $active['family'] === 'batch2') {
                    $trustedPlate[$row['plate']][$active['agency']][$id] = $active['family'];
                } elseif ($active['family'] === 'batch3' || $active['family'] === 'batch3_reviewed') {
                    $batch3Plate[$row['plate']][$active['agency']][$id] = true;
                }
            }
        }

        return [
            'users' => $users,
            'registryPlates' => $registryPlates,
            'vehicleUsers' => $vehicleUsers,
            'audits' => $audits,
            'rows' => $rows,
            'trustedEmail' => $trustedEmail,
            'trustedPlate' => $trustedPlate,
            'batch3Email' => $batch3Email,
            'reviewedEmail' => $reviewedEmail,
            'batch3Plate' => $batch3Plate,
            'live' => $live,
            'reference' => $reference,
            'inconsistent' => $inconsistent,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function groupsFromSnapshot(array $snapshot, bool $withMembers = false): array
    {
        $users = $snapshot['users'];
        $registryPlates = $snapshot['registryPlates'];
        $rows = $snapshot['rows'];
        $audits = $snapshot['audits'];
        $uncertainEmail = $this->uncertainEmailCounts($rows);
        $funnel = [
            'ac_both' => 0,
            'same_user' => 0,
            'different_user' => 0,
            'same_user_conflict' => 0,
            'same_user_no_conflict' => 0,
            'excluded_ambiguity_only' => 0,
            'ambiguity_flags' => [],
        ];
        $grouped = [];

        foreach ($rows as $id => $row) {
            if (! $row['historical'] || $row['user_id'] !== null || ($audits[$id] ?? []) !== []) {
                continue;
            }
            $decision = $this->decide(
                $row,
                $users,
                $registryPlates,
                $snapshot['vehicleUsers'],
                $snapshot['trustedEmail'],
                $snapshot['trustedPlate'],
                $snapshot['batch3Email'],
                $snapshot['reviewedEmail'],
                $uncertainEmail
            );
            if (! isset($decision['proposals']['b4a'], $decision['proposals']['b4c'])) {
                continue;
            }
            $funnel['ac_both']++;
            $userId = (int) $decision['proposals']['b4a'];
            if ($userId !== (int) $decision['proposals']['b4c']) {
                $funnel['different_user']++;

                continue;
            }
            $funnel['same_user']++;
            if ($decision['sample']['conflicting'] !== []) {
                $funnel['same_user_conflict']++;

                continue;
            }
            $funnel['same_user_no_conflict']++;
            if ($decision['sample']['ambiguity'] !== []) {
                $funnel['excluded_ambiguity_only']++;
                foreach ($decision['sample']['ambiguity'] as $flag) {
                    $funnel['ambiguity_flags'][$flag] = ($funnel['ambiguity_flags'][$flag] ?? 0) + 1;
                }

                continue;
            }

            $name = (string) $row['name'];
            $key = $userId."\0".$name;
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'proposed_user_id' => $userId,
                    'registered_name' => (string) ($users['by_id'][$userId]['name'] ?? ''),
                    'historical_name' => $name,
                    'reservations' => 0,
                    'emails' => [],
                    'plates' => [],
                    'exclusive_registry_plate' => 0,
                    'without_exclusive_registry_plate' => 0,
                    'supporting' => [],
                    'provenance' => [],
                    'warnings' => [],
                    'earliest_created_at' => null,
                    'latest_created_at' => null,
                    'statuses' => [],
                    'members' => [],
                ];
            }
            $owners = $row['plate'] === '' ? [] : ($registryPlates[$row['plate']] ?? []);
            if ($owners === [$userId]) {
                $grouped[$key]['exclusive_registry_plate']++;
            } else {
                $grouped[$key]['without_exclusive_registry_plate']++;
            }
            if (count($owners) > 1) {
                $grouped[$key]['warnings']['registry_plate_shared'] = true;
            }
            $grouped[$key]['reservations']++;
            if ($row['email'] !== '') {
                $grouped[$key]['emails'][$row['email']] = true;
            }
            if ($row['plate'] !== '') {
                $grouped[$key]['plates'][$row['plate']] = true;
            }
            foreach ($decision['sample']['supporting'] as $token) {
                $grouped[$key]['supporting'][$token] = true;
            }
            foreach ($decision['sample']['anchor_provenance'] as $token) {
                $grouped[$key]['provenance'][$token] = true;
            }
            $createdAt = $row['created_at'];
            if (is_string($createdAt) && $createdAt !== '') {
                if ($grouped[$key]['earliest_created_at'] === null || $createdAt < $grouped[$key]['earliest_created_at']) {
                    $grouped[$key]['earliest_created_at'] = $createdAt;
                }
                if ($grouped[$key]['latest_created_at'] === null || $createdAt > $grouped[$key]['latest_created_at']) {
                    $grouped[$key]['latest_created_at'] = $createdAt;
                }
            }
            $status = $row['status'] === '' ? '(empty)' : (string) $row['status'];
            $grouped[$key]['statuses'][$status] = true;
            $grouped[$key]['members'][] = [
                'reservation_id' => (int) $id,
                'proposed_user_id' => $userId,
                'historical_cohort' => $row['historical'] === true,
                'name_differs_from_registered_user' => $name !== (string) ($users['by_id'][$userId]['name'] ?? ''),
                'email_owner_match' => true,
                'alias_match' => in_array('users.name_variation', $decision['sample']['supporting'], true),
                'registry_plate_support' => $owners === [$userId] ? 'exclusive' : 'not_exclusive',
                'supporting' => $decision['sample']['supporting'],
                'provenance' => $decision['sample']['anchor_provenance'],
                'conflicts' => $decision['sample']['conflicting'],
                'ambiguity' => $decision['sample']['ambiguity'],
            ];
        }

        $groups = [];
        foreach ($grouped as $group) {
            $emails = count($group['emails']);
            $plates = count($group['plates']);
            $warnings = array_keys($group['warnings']);
            sort($warnings, SORT_STRING);
            $supporting = array_keys($group['supporting']);
            sort($supporting, SORT_STRING);
            $provenance = array_keys($group['provenance']);
            sort($provenance, SORT_STRING);
            $statuses = array_keys($group['statuses']);
            sort($statuses, SORT_STRING);
            $groups[] = [
                'proposed_user_id' => $group['proposed_user_id'],
                'registered_name_redacted' => self::redactReviewText($group['registered_name']),
                'historical_name' => $group['historical_name'],
                'historical_name_redacted' => self::redactReviewText($group['historical_name']),
                'reservations' => $group['reservations'],
                'distinct_emails' => $emails,
                'distinct_plates' => $plates,
                'exclusive_registry_plate' => $group['exclusive_registry_plate'],
                'without_exclusive_registry_plate' => $group['without_exclusive_registry_plate'],
                'supporting' => $supporting,
                'provenance' => $provenance,
                'warnings' => $warnings,
                'earliest_created_at' => $group['earliest_created_at'] ?? '',
                'latest_created_at' => $group['latest_created_at'] ?? '',
                'statuses' => $statuses,
                'multiple_emails' => $emails > 1,
                'multiple_plates' => $plates > 1,
                'needs_review' => $warnings !== [],
                'consistent_single_agency' => true,
                'shared_historical_name' => false,
            ];
            if ($withMembers) {
                $groups[array_key_last($groups)]['members'] = $group['members'];
            }
        }

        usort($groups, static function (array $left, array $right): int {
            if ($left['reservations'] !== $right['reservations']) {
                return $right['reservations'] <=> $left['reservations'];
            }
            if ($left['proposed_user_id'] !== $right['proposed_user_id']) {
                return $left['proposed_user_id'] <=> $right['proposed_user_id'];
            }

            return $left['historical_name'] <=> $right['historical_name'];
        });

        $nameUsers = [];
        foreach ($groups as $index => $group) {
            $groups[$index]['group_id'] = 'g'.($index + 1);
            $nameUsers[$group['historical_name']][$group['proposed_user_id']] = true;
        }
        $sharedNames = 0;
        $sharedGroups = 0;
        $sharedReservations = 0;
        foreach ($groups as $index => $group) {
            if (count($nameUsers[$group['historical_name']]) < 2) {
                continue;
            }
            $groups[$index]['shared_historical_name'] = true;
            $sharedGroups++;
            $sharedReservations += $group['reservations'];
        }
        foreach ($nameUsers as $userIds) {
            if (count($userIds) > 1) {
                $sharedNames++;
            }
        }

        ksort($funnel['ambiguity_flags']);
        $candidates = count($rows) === 0 ? 0 : array_sum(array_column($groups, 'reservations'));
        $sizes = [
            '1' => ['groups' => 0, 'reservations' => 0],
            '2_4' => ['groups' => 0, 'reservations' => 0],
            '5_9' => ['groups' => 0, 'reservations' => 0],
            '10_plus' => ['groups' => 0, 'reservations' => 0],
        ];
        $distinctions = [
            'multiple_emails_groups' => 0,
            'multiple_emails_reservations' => 0,
            'multiple_plates_groups' => 0,
            'multiple_plates_reservations' => 0,
            'review_warning_groups' => 0,
            'review_warning_reservations' => 0,
            'consistent_groups' => 0,
            'consistent_reservations' => 0,
        ];
        $byUser = [];
        foreach ($groups as $group) {
            $bucket = $this->groupSizeBucket($group['reservations']);
            $sizes[$bucket]['groups']++;
            $sizes[$bucket]['reservations'] += $group['reservations'];
            $byUser[$group['proposed_user_id']]['reservations'] = ($byUser[$group['proposed_user_id']]['reservations'] ?? 0) + $group['reservations'];
            $byUser[$group['proposed_user_id']]['groups'] = ($byUser[$group['proposed_user_id']]['groups'] ?? 0) + 1;
            foreach ([
                'multiple_emails' => 'multiple_emails',
                'multiple_plates' => 'multiple_plates',
                'needs_review' => 'review_warning',
                'consistent_single_agency' => 'consistent',
            ] as $flag => $prefix) {
                if (! $group[$flag]) {
                    continue;
                }
                $distinctions[$prefix.'_groups']++;
                $distinctions[$prefix.'_reservations'] += $group['reservations'];
            }
        }
        $sizeGroups = $sizes['1']['groups'] + $sizes['2_4']['groups'] + $sizes['5_9']['groups'] + $sizes['10_plus']['groups'];
        $sizeReservations = $sizes['1']['reservations'] + $sizes['2_4']['reservations'] + $sizes['5_9']['reservations'] + $sizes['10_plus']['reservations'];
        $userRows = [];
        foreach ($byUser as $userId => $totals) {
            $userRows[] = [
                'proposed_user_id' => $userId,
                'reservations' => $totals['reservations'],
                'groups' => $totals['groups'],
            ];
        }
        usort($userRows, static function (array $left, array $right): int {
            if ($left['reservations'] !== $right['reservations']) {
                return $right['reservations'] <=> $left['reservations'];
            }

            return $left['proposed_user_id'] <=> $right['proposed_user_id'];
        });

        $topGroups = [];
        foreach (array_slice($groups, 0, 20) as $group) {
            $topGroups[] = [
                'group_id' => $group['group_id'],
                'proposed_user_id' => $group['proposed_user_id'],
                'reservations' => $group['reservations'],
            ];
        }
        $topUsers = [];
        foreach (array_slice($userRows, 0, 20) as $user) {
            $topUsers[] = [
                'proposed_user_id' => $user['proposed_user_id'],
                'reservations' => $user['reservations'],
            ];
        }

        return [
            'read_only' => true,
            'expected_candidates' => self::VERIFIED_BATCH41_CANDIDATES,
            'population' => [
                'candidates' => $candidates,
                'ac_both' => $funnel['ac_both'],
                'same_user' => $funnel['same_user'],
                'different_user' => $funnel['different_user'],
                'same_user_conflict' => $funnel['same_user_conflict'],
                'same_user_no_conflict' => $funnel['same_user_no_conflict'],
                'excluded_ambiguity_only' => $funnel['excluded_ambiguity_only'],
                'ambiguity_flags' => $funnel['ambiguity_flags'],
                'matches_expected' => $candidates === self::VERIFIED_BATCH41_CANDIDATES,
                'ambiguity_explains_gap_from_no_conflict' => $candidates + $funnel['excluded_ambiguity_only'] === $funnel['same_user_no_conflict'],
            ],
            'concentration' => [
                'reservations' => $candidates,
                'users' => count($byUser),
                'names' => count($nameUsers),
                'groups' => count($groups),
                'sizes' => $sizes,
                'sizes_reconcile' => $sizeGroups === count($groups) && $sizeReservations === $candidates,
            ],
            'distinctions' => $distinctions + [
                'shared_name_values' => $sharedNames,
                'shared_name_groups' => $sharedGroups,
                'shared_name_reservations' => $sharedReservations,
            ],
            'top_groups' => $topGroups,
            'top_users' => $topUsers,
            'users' => $userRows,
            'groups' => $groups,
        ];
    }

    private function groupSizeBucket(int $reservations): string
    {
        if ($reservations <= 1) {
            return '1';
        }
        if ($reservations <= 4) {
            return '2_4';
        }
        if ($reservations <= 9) {
            return '5_9';
        }

        return '10_plus';
    }

    /**
     * Redact contact and identifier text embedded in a review name.
     * A name column is not assumed to be free of personal data.
     */
    public static function redactReviewText(string $value): string
    {
        $value = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', '[email]', $value) ?? $value;

        return preg_replace_callback(
            '/(?<![\p{L}\p{N}])\+?\d(?:[\s().\/-]*\d){5,}(?![\p{L}\p{N}])/u',
            static function (array $match): string {
                $token = $match[0];
                $digits = preg_replace('/\D+/', '', $token) ?? '';
                if (strlen($digits) < 6) {
                    return $token;
                }
                $bare = ltrim($token, '+');
                if ($bare !== '' && preg_match('/^\d+$/', $bare) === 1) {
                    return '[number]';
                }

                return '[phone]';
            },
            $value
        ) ?? $value;
    }

    /**
     * @param  array<int, array{email: string, name: string, alias: string}>  $users
     * @param  array<string, list<int>>  $registryPlates
     * @param  array<int, int>  $vehicleUsers
     * @param  array<string, array<int, array<int, string>>>  $trustedEmail
     * @param  array<string, array<int, array<int, string>>>  $trustedPlate
     * @param  array<string, array<int, array<int, true>>>  $batch3Email
     * @param  array<string, array<int, array<int, true>>>  $reviewedEmail
     * @param  array<string, int>  $uncertainEmail
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function decide(
        array $row,
        array $users,
        array $registryPlates,
        array $vehicleUsers,
        array $trustedEmail,
        array $trustedPlate,
        array $batch3Email,
        array $reviewedEmail,
        array $uncertainEmail
    ): array {
        $proposals = [];
        $supporting = [];
        $conflicting = [];
        $provenance = [];
        $ambiguity = [];
        $weak = [];
        $anchorIds = [];

        $emailOwners = $row['email'] === '' ? [] : ($users['emails'][$row['email']] ?? []);
        $registryOwners = $row['plate'] === '' ? [] : ($registryPlates[$row['plate']] ?? []);
        $trustedEmailAgencies = array_map('intval', array_keys($trustedEmail[$row['email']] ?? []));
        $trustedPlateAgencies = array_map('intval', array_keys($trustedPlate[$row['plate']] ?? []));
        $batch3Agencies = array_map('intval', array_keys($batch3Email[$row['email']] ?? []));
        $reviewedAgencies = array_map('intval', array_keys($reviewedEmail[$row['email']] ?? []));

        if ($row['email'] === '') {
            $ambiguity[] = 'email_missing';
        } elseif ($this->emailShapeIsInvalid($row['email'])) {
            $ambiguity[] = 'email_invalid_shape';
        }
        if ($row['name'] === '') {
            $ambiguity[] = 'name_missing';
        }
        if ($row['plate'] === '') {
            $ambiguity[] = 'plate_missing';
        }
        if (count($emailOwners) > 1) {
            $conflicting[] = 'email_multi_user';
        }
        if (count($trustedEmailAgencies) > 1) {
            $conflicting[] = 'trusted_email_multi_agency';
        }
        if (count($trustedPlateAgencies) > 1) {
            $conflicting[] = 'trusted_plate_multi_agency';
        }

        if (count($emailOwners) === 1) {
            $owner = $emailOwners[0];
            $ownerName = $users['by_id'][$owner]['name'] ?? '';
            if ($row['name'] !== $ownerName) {
                $proposals['b4a'] = $owner;
                $supporting[] = 'users.email';
                $provenance[] = 'users.email';
            } else {
                $ambiguity[] = 'registered_email_exact_name';
            }
        }

        if ($emailOwners === [] && $row['email'] !== '' && count($trustedEmailAgencies) === 1) {
            $agency = $trustedEmailAgencies[0];
            $proposals['b4b'] = $agency;
            foreach ($trustedEmail[$row['email']][$agency] as $anchorId => $family) {
                $anchorIds[$anchorId] = true;
                $supporting[] = $family === 'batch1' ? 'batch1_email' : 'batch2_email';
                $provenance[] = $family === 'batch1' ? 'batch1' : 'batch2';
            }
        }

        if ($emailOwners === [] && $row['email'] !== '' && $trustedEmailAgencies === []) {
            if (count($batch3Agencies) === 1) {
                $weak[] = 'batch3_email_only';
                $ambiguity[] = 'batch3_email_seen';
            } elseif ($reviewedAgencies !== []) {
                $weak[] = 'reviewed_email_only';
                $ambiguity[] = 'reviewed_name_email_seen';
            } elseif (($uncertainEmail[$row['email']] ?? 0) > 0) {
                $weak[] = 'uncertain_post_cutoff_email_only';
                $ambiguity[] = 'uncertain_post_cutoff_seen';
            }
        }
        if ($batch3Agencies !== [] && ! in_array('batch3_email_seen', $ambiguity, true)) {
            $ambiguity[] = 'batch3_email_seen';
        }

        $aliasUser = $this->uniqueAliasUser($row['name'], $row['alias'], $users);
        if ($aliasUser === -1) {
            $conflicting[] = 'alias_ambiguous';
        } elseif ($aliasUser > 0 && $this->aliasHasIndependentSupport($aliasUser, $row, $emailOwners, $trustedEmailAgencies, $registryOwners)) {
            $proposals['b4c'] = $aliasUser;
            $supporting[] = 'users.name_variation';
            $provenance[] = 'exploratory_alias';
            if (count($emailOwners) === 1 && $emailOwners[0] === $aliasUser) {
                $supporting[] = 'users.email';
            }
            if ($emailOwners === [] && $trustedEmailAgencies === [$aliasUser]) {
                $supporting[] = 'trusted_email_history';
            }
            if ($registryOwners === [$aliasUser]) {
                $supporting[] = 'vehicle_registry_plate';
                $provenance[] = 'vehicles';
            }
        } elseif ($aliasUser > 0) {
            $weak[] = 'alias_without_support';
            $ambiguity[] = 'alias_without_support';
        }

        if ($row['plate'] !== '' && count($trustedPlateAgencies) === 1) {
            $agency = $trustedPlateAgencies[0];
            $agencyName = $users['by_id'][$agency]['name'] ?? '';
            $agencyEmail = $users['by_id'][$agency]['email'] ?? '';
            $compatible = $row['name'] !== '' && $row['name'] === $agencyName;
            if (! $compatible && $aliasUser === $agency) {
                $compatible = true;
            }
            if ($compatible && $row['email'] !== $agencyEmail) {
                $proposals['b4d'] = $agency;
                $batch1Plate = 0;
                $batch2Plate = 0;
                foreach ($trustedPlate[$row['plate']][$agency] as $anchorId => $family) {
                    $anchorIds[$anchorId] = true;
                    if ($family === 'batch1') {
                        $batch1Plate++;
                        $supporting[] = 'batch1_plate';
                        $provenance[] = 'batch1';
                    } else {
                        $batch2Plate++;
                        $supporting[] = 'batch2_plate_label';
                        $provenance[] = 'batch2_plate_label';
                    }
                }
                if ($batch1Plate === 0 && $batch2Plate > 0) {
                    $ambiguity[] = 'batch2_plate_label_only';
                }
            }
        }

        $proposedIds = array_values(array_unique(array_map('intval', $proposals)));
        $vehicleUser = $row['vehicle_id'] !== null ? ($vehicleUsers[$row['vehicle_id']] ?? null) : null;
        if ($vehicleUser !== null && $vehicleUser > 0 && count($proposedIds) === 1 && $vehicleUser !== $proposedIds[0]) {
            $conflicting[] = 'vehicle_fk_other_user';
        } elseif ($vehicleUser !== null && $vehicleUser > 0 && count($proposedIds) === 1 && $vehicleUser === $proposedIds[0]) {
            $supporting[] = 'vehicle_fk';
        }
        if (count($registryOwners) === 1 && count($proposedIds) === 1 && $registryOwners[0] !== $proposedIds[0]) {
            $conflicting[] = 'registry_plate_other_agency';
        }
        if (count($proposedIds) > 1) {
            $conflicting[] = 'proposals_disagree';
        }

        $contradictory = $proposals !== [] && $conflicting !== [];
        if ($proposals === []) {
            $ambiguity[] = 'no_signal';
        }

        $references = count($anchorIds);
        if (count($proposedIds) === 1) {
            $proposed = $proposedIds[0];
            if (count($emailOwners) === 1 && $emailOwners[0] === $proposed) {
                $references++;
            }
            if ($registryOwners === [$proposed]) {
                $references++;
            }
            if ($vehicleUser !== null && $vehicleUser === $proposed) {
                $references++;
            }
        }

        $sample = [
            'reservation_id' => $row['id'],
            'proposed_user_id' => count($proposedIds) === 1 ? $proposedIds[0] : null,
            'proposed_user_ids' => $proposedIds,
            'signals' => array_keys($proposals) === [] ? ['b4e'] : array_keys($proposals),
            'supporting' => array_values(array_unique($supporting)),
            'conflicting' => array_values(array_unique($conflicting)),
            'anchor_provenance' => array_values(array_unique($provenance)),
            'independent_references' => $references,
            'ambiguity' => array_values(array_unique($ambiguity)),
            'masked_email' => self::maskEmail($row['email']),
        ];

        return [
            'proposals' => $proposals,
            'sample' => $sample,
            'contradictory' => $contradictory,
            'weak' => $weak,
        ];
    }

    /**
     * @param  array<int, array{email: string, name: string, alias: string}>  $byId
     * @param  array{by_id: array<int, array{email: string, name: string, alias: string}>, emails: array<string, list<int>>, aliases: array<string, list<int>>}  $users
     */
    private function uniqueAliasUser(string $canonical, string $alias, array $users): int
    {
        if ($alias === '') {
            return 0;
        }
        $owners = $users['aliases'][$alias] ?? [];
        $variations = [];
        foreach ($owners as $owner) {
            if (($users['by_id'][$owner]['name'] ?? '') !== $canonical) {
                $variations[] = $owner;
            }
        }
        if ($variations === []) {
            return 0;
        }
        if (count($variations) > 1) {
            return -1;
        }

        return $variations[0];
    }

    /**
     * @param  list<int>  $emailOwners
     * @param  list<int>  $trustedEmailAgencies
     * @param  list<int>  $registryOwners
     * @param  array<string, mixed>  $row
     */
    private function aliasHasIndependentSupport(int $userId, array $row, array $emailOwners, array $trustedEmailAgencies, array $registryOwners): bool
    {
        if ($emailOwners === [$userId]) {
            return true;
        }
        if ($row['email'] !== '' && $emailOwners === [] && $trustedEmailAgencies === [$userId]) {
            return true;
        }

        return $row['plate'] !== '' && $registryOwners === [$userId];
    }

    /**
     * @param  array<string, mixed>  $quality
     * @param  array<string, mixed>  $row
     * @param  array{by_id: array<int, array{email: string, name: string, alias: string}>, emails: array<string, list<int>>, names: array<string, list<int>>, aliases: array<string, list<int>>}  $users
     * @param  array<string, list<int>>  $registryPlates
     * @param  array<string, array<int, array<int, string>>>  $trustedPlate
     */
    private function accumulateQuality(array &$quality, array $row, array $users, array $registryPlates, array $trustedPlate): void
    {
        $status = $row['status'] === '' ? '(empty)' : $row['status'];
        $quality['status'][$status] = ($quality['status'][$status] ?? 0) + 1;
        if ($row['email'] === '') {
            $quality['email_empty']++;
        } else {
            $quality['email_nonempty']++;
            $quality['email_counts'][$row['email']] = ($quality['email_counts'][$row['email']] ?? 0) + 1;
            if ($this->emailShapeIsInvalid($row['email'])) {
                $quality['email_invalid_shape']++;
            }
            $owners = $users['emails'][$row['email']] ?? [];
            if (count($owners) > 1) {
                $quality['email_multi_user']++;
            }
        }
        if ($row['name'] === '') {
            $quality['name_empty']++;
        } else {
            $quality['name_nonempty']++;
            $quality['name_counts'][$row['name']] = ($quality['name_counts'][$row['name']] ?? 0) + 1;
            if (count($users['names'][$row['name']] ?? []) > 1) {
                $quality['name_multi_user']++;
            }
        }
        if ($row['alias'] !== '' && count($users['aliases'][$row['alias']] ?? []) > 1) {
            $quality['alias_multi_user']++;
        }
        if ($row['plate'] === '') {
            $quality['plate_empty']++;
        } else {
            $quality['plate_nonempty']++;
            $quality['plate_counts'][$row['plate']] = ($quality['plate_counts'][$row['plate']] ?? 0) + 1;
            if (count($registryPlates[$row['plate']] ?? []) > 1) {
                $quality['plate_multi_registry_user']++;
            }
            if (count($trustedPlate[$row['plate']] ?? []) > 1) {
                $quality['plate_multi_trusted_agency']++;
            }
        }
        if ($row['vehicle_id'] !== null) {
            $quality['vehicle_id_set']++;
        }
        if ($row['free_reservation_request_id'] !== null) {
            $quality['free_request_id_set']++;
        }
    }

    /**
     * @param  array<string, mixed>  $quality
     * @return array<string, mixed>
     */
    private function finishQuality(array $quality): array
    {
        $quality['distinct_emails'] = count($quality['email_counts']);
        $quality['distinct_names'] = count($quality['name_counts']);
        $quality['distinct_plates'] = count($quality['plate_counts']);
        $quality['repeated_emails'] = $this->repeated($quality['email_counts']);
        $quality['repeated_names'] = $this->repeated($quality['name_counts']);
        $quality['repeated_plates'] = $this->repeated($quality['plate_counts']);
        unset($quality['email_counts'], $quality['name_counts'], $quality['plate_counts']);

        return $quality;
    }

    /**
     * @param  array<string, int>  $counts
     * @return array{values: int, reservations: int, largest: int}
     */
    private function repeated(array $counts): array
    {
        $values = 0;
        $reservations = 0;
        $largest = 0;
        foreach ($counts as $count) {
            if ($count < 2) {
                continue;
            }
            $values++;
            $reservations += $count;
            if ($count > $largest) {
                $largest = $count;
            }
        }

        return [
            'values' => $values,
            'reservations' => $reservations,
            'largest' => $largest,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyQuality(): array
    {
        return [
            'status' => [],
            'email_nonempty' => 0,
            'email_empty' => 0,
            'email_invalid_shape' => 0,
            'name_nonempty' => 0,
            'name_empty' => 0,
            'plate_nonempty' => 0,
            'plate_empty' => 0,
            'email_multi_user' => 0,
            'plate_multi_registry_user' => 0,
            'plate_multi_trusted_agency' => 0,
            'name_multi_user' => 0,
            'alias_multi_user' => 0,
            'vehicle_id_set' => 0,
            'free_request_id_set' => 0,
            'email_counts' => [],
            'name_counts' => [],
            'plate_counts' => [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function uncertainEmailCounts(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            if ($row['historical'] || $row['created_at'] === null || $row['user_id'] === null || $row['email'] === '') {
                continue;
            }
            $counts[$row['email']] = ($counts[$row['email']] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  list<array{active: bool, agency: int, family: string}>  $auditRows
     * @return array{active: bool, agency: int, family: string}|null
     */
    private function activeAudit(array $auditRows): ?array
    {
        foreach ($auditRows as $audit) {
            if ($audit['active']) {
                return $audit;
            }
        }

        return null;
    }

    /**
     * @return array{by_id: array<int, array{email: string, name: string, alias: string}>, emails: array<string, list<int>>, names: array<string, list<int>>, aliases: array<string, list<int>>}
     */
    private function loadUsers(): array
    {
        $byId = [];
        $emails = [];
        $names = [];
        $aliases = [];
        DB::table('users')->select(['id', 'name', 'email'])->orderBy('id')->chunkById(self::CHUNK, function ($chunk) use (&$byId, &$emails, &$names, &$aliases): void {
            foreach ($chunk as $user) {
                $id = (int) $user->id;
                $email = HistoricalAttributionBatchDryRun::normalizeEmail((string) $user->email);
                $name = HistoricalAttributionBatchDryRun::normalizeAgencyName((string) $user->name);
                $alias = $this->exploratoryAlias($name);
                $byId[$id] = ['email' => $email, 'name' => $name, 'alias' => $alias];
                if ($email !== '') {
                    $emails[$email][] = $id;
                }
                if ($name !== '') {
                    $names[$name][] = $id;
                }
                if ($alias !== '') {
                    $aliases[$alias][] = $id;
                }
            }
        });

        return [
            'by_id' => $byId,
            'emails' => $emails,
            'names' => $names,
            'aliases' => $aliases,
        ];
    }

    /**
     * @return array<string, list<int>>
     */
    private function loadRegistryPlates(): array
    {
        $sets = [];
        DB::table('vehicles')
            ->select(['id', 'user_id', 'license_plate'])
            ->whereIn('status', ['active', 'removed'])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($chunk) use (&$sets): void {
                foreach ($chunk as $vehicle) {
                    $plate = DuplicateReservationAttemptService::normalizeLicensePlate((string) $vehicle->license_plate);
                    $owner = (int) ($vehicle->user_id ?? 0);
                    if ($plate === '' || $owner <= 0) {
                        continue;
                    }
                    $sets[$plate][$owner] = true;
                }
            });
        $plates = [];
        foreach ($sets as $plate => $owners) {
            $ids = array_map('intval', array_keys($owners));
            sort($ids);
            $plates[$plate] = $ids;
        }

        return $plates;
    }

    /**
     * @return array<int, int>
     */
    private function loadVehicleUsers(): array
    {
        $map = [];
        DB::table('vehicles')->select(['id', 'user_id'])->orderBy('id')->chunkById(self::CHUNK, function ($chunk) use (&$map): void {
            foreach ($chunk as $vehicle) {
                $map[(int) $vehicle->id] = (int) ($vehicle->user_id ?? 0);
            }
        });

        return $map;
    }

    /**
     * @return array<int, list<array{active: bool, agency: int, family: string}>>
     */
    private function loadAudits(): array
    {
        $audits = [];
        DB::table('reservation_attributions')
            ->select(['id', 'reservation_id', 'active_reservation_id', 'agency_user_id', 'evidence'])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($chunk) use (&$audits): void {
                foreach ($chunk as $audit) {
                    $audits[(int) $audit->reservation_id][] = [
                        'active' => $audit->active_reservation_id !== null,
                        'agency' => (int) $audit->agency_user_id,
                        'family' => $this->family((string) $audit->evidence),
                    ];
                }
            });

        return $audits;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadReservations(): array
    {
        $rows = [];
        DB::table('reservations')
            ->select([
                'id',
                'user_id',
                'vehicle_id',
                'free_reservation_request_id',
                'email',
                'user_name',
                'license_plate',
                'status',
                'created_at',
            ])
            ->orderBy('id')
            ->chunkById(self::CHUNK, function ($chunk) use (&$rows): void {
                foreach ($chunk as $row) {
                    $createdAt = $row->created_at === null || $row->created_at === '' ? null : (string) $row->created_at;
                    $name = HistoricalAttributionBatchDryRun::normalizeAgencyName((string) $row->user_name);
                    $rows[(int) $row->id] = [
                        'id' => (int) $row->id,
                        'user_id' => $row->user_id === null ? null : (int) $row->user_id,
                        'vehicle_id' => $row->vehicle_id === null ? null : (int) $row->vehicle_id,
                        'free_reservation_request_id' => $row->free_reservation_request_id === null ? null : (int) $row->free_reservation_request_id,
                        'email' => HistoricalAttributionBatchDryRun::normalizeEmail((string) $row->email),
                        'name' => $name,
                        'alias' => $this->exploratoryAlias($name),
                        'plate' => DuplicateReservationAttemptService::normalizeLicensePlate((string) $row->license_plate),
                        'status' => trim((string) $row->status),
                        'created_at' => $createdAt,
                        'historical' => ReservationOrigin::isImportedV1($createdAt),
                    ];
                }
            });

        return $rows;
    }

    private function family(string $evidence): string
    {
        if ($evidence === HistoricalAttributionBatchWriter::EVIDENCE) {
            return 'batch1';
        }
        if (in_array($evidence, array_values(HistoricalAttributionBatch2Preflight::EVIDENCE_BY_CATEGORY), true)) {
            return 'batch2';
        }
        if ($evidence === HistoricalAttributionBatch3Catalog::EVIDENCE) {
            return 'batch3';
        }
        if ($evidence === HistoricalAttributionBatch3Catalog::EVIDENCE_REVIEWED) {
            return 'batch3_reviewed';
        }

        return 'other';
    }

    /**
     * Exploratory comparison only. Not a canonical normalizer and not an
     * attribution rule. Dots are removed so "d.o.o." becomes the token "doo".
     * Diacritics are kept. A key of fewer than two tokens is not an alias.
     */
    private function exploratoryAlias(string $canonical): string
    {
        if ($canonical === '') {
            return '';
        }
        $work = str_replace(['.', '\'', '’'], '', $canonical);
        $work = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $work) ?? $work;
        $work = trim(preg_replace('/\s+/u', ' ', $work) ?? $work);
        if ($work === '') {
            return '';
        }
        $drop = ['doo' => true, 'ltd' => true, 'llc' => true, 'inc' => true, 'gmbh' => true];
        $kept = [];
        foreach (explode(' ', $work) as $token) {
            if ($token === '' || isset($drop[$token])) {
                continue;
            }
            $kept[] = $token;
        }
        if (count($kept) < 2) {
            return '';
        }
        sort($kept, SORT_STRING);

        return implode(' ', $kept);
    }

    private function emailShapeIsInvalid(string $normalized): bool
    {
        return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $normalized) !== 1;
    }

    public static function maskEmail(string $normalized): string
    {
        if ($normalized === '') {
            return '';
        }
        if (! str_contains($normalized, '@')) {
            return '***';
        }
        [$local, $domain] = explode('@', $normalized, 2);
        $first = $local === '' ? '' : mb_substr($local, 0, 1);

        return $first.'***@'.$domain;
    }
}
