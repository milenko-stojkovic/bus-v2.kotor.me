<?php

namespace Tests\Feature\Reservation;

use App\Models\Admin;
use App\Models\ListOfTimeSlot;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Services\Reservation\HistoricalAttributionBatch2Preflight;
use App\Services\Reservation\HistoricalAttributionBatch3Catalog;
use App\Services\Reservation\HistoricalAttributionBatch41aApproval;
use App\Services\Reservation\HistoricalAttributionBatch41aCatalog;
use App\Services\Reservation\HistoricalAttributionBatch41aReconcile;
use App\Services\Reservation\HistoricalAttributionBatch41aScope;
use App\Services\Reservation\HistoricalAttributionBatch41aWriter;
use App\Services\Reservation\HistoricalAttributionBatch4Diagnostics;
use App\Services\Reservation\HistoricalAttributionBatchWriter;
use App\Support\ReservationKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * SQLite runs these cases on one connection. That does not prove MariaDB
 * REPEATABLE READ or a concurrent lock on a second connection.
 */
final class HistoricalAttributionBatch41aAttributionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $directories = [];

    /** @var object{listen: bool, writes: list<string>} */
    private object $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gate = (object) ['listen' => false, 'writes' => []];
        $gate = $this->gate;
        DB::listen(function ($query) use ($gate): void {
            if (! $gate->listen) {
                return;
            }
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $query->sql) === 1) {
                $gate->writes[] = $query->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->gate->listen = false;
        foreach ($this->directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }
            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory.DIRECTORY_SEPARATOR.$entry;
                if (is_file($path)) {
                    unlink($path);
                }
            }
            @rmdir($directory);
        }
        parent::tearDown();
    }

    public function test_owner_scope_accepts_the_explicit_75_groups_and_rejects_user_60_and_tampering(): void
    {
        $built = $this->syntheticPackage();
        $scope = app(HistoricalAttributionBatch41aScope::class);

        $this->gate->listen = true;
        $verified = $scope->verify($built['package'], $built['decision'], false);
        $this->assertSame([], $this->gate->writes);
        $this->gate->listen = false;

        $this->assertCount(75, $verified['group_keys']);
        $this->assertCount(427, $verified['rows']);
        $this->assertSame(53, $verified['distinct_users']);
        $this->assertCount(5, $verified['deferred']);
        $this->assertSame(17, array_sum(array_column($verified['deferred'], 'reservations')));
        $this->assertSame(
            [HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID],
            array_values(array_unique(array_column($verified['deferred'], 'proposed_user_id')))
        );
        foreach ($verified['rows'] as $row) {
            $this->assertNotSame(HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID, $row['proposed_user_id']);
        }

        try {
            $scope->verify($built['package'], $built['decision'], true);
            $this->fail('A fixture package must not pass the production hash gate.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('approved production package', $e->getMessage());
        }

        $candidates = $built['package'].DIRECTORY_SEPARATOR.'candidates.csv';
        $original = (string) file_get_contents($candidates);
        file_put_contents($candidates, $original.' ');
        try {
            $scope->verify($built['package'], $built['decision'], false);
            $this->fail('A modified candidate file must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        file_put_contents($candidates, $original);

        foreach ($verified['deferred'] as $group) {
            $this->assertSame(HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID, $group['proposed_user_id']);
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        $this->assertIsArray($decision);
        $decision['approved_groups'][0]['proposed_user_id'] = 999;
        $tampered = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $tampered, false);
            $this->fail('A changed proposed user must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('does not match the frozen candidate', $e->getMessage());
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        array_pop($decision['approved_groups'][0]['reservation_ids']);
        $missing = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $missing, false);
            $this->fail('A missing approved reservation must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('every frozen reservation', $e->getMessage());
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        array_pop($decision['deferred_groups'][0]['reservation_ids']);
        $missingDeferred = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $missingDeferred, false);
            $this->fail('A missing deferred reservation must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('every frozen reservation', $e->getMessage());
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        $decision['source_package']['groups_csv_sha256'] = str_repeat('ab', 32);
        $altered = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $altered, false);
            $this->fail('An altered decision hash must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('does not match groups.csv', $e->getMessage());
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        $decision['approved_reservations'] = [];
        $unexpected = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $unexpected, false);
            $this->fail('An unexpected decision field must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('unexpected or missing field', $e->getMessage());
        }

        $decision = json_decode((string) file_get_contents($built['decision']), true);
        $held = $decision['deferred_groups'][0];
        unset($held['reason']);
        $decision['approved_groups'][] = $held;
        array_shift($decision['deferred_groups']);
        $included = $this->writeDecision($decision);
        try {
            $scope->verify($built['package'], $included, false);
            $this->fail('A user 60 group must stay deferred.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('user 60', $e->getMessage());
        }
    }

    public function test_approval_preflight_execute_rollback_and_reconcile_stay_inside_the_approved_rows(): void
    {
        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $first = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $second = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ9', '2026-04-15 18:00:00');
        $batch1 = $this->reservation('Other Desk', 'anchor@example.com', 'KO9', '2026-03-09 09:00:00', $alpha->id);
        DB::table('reservation_attributions')->insert($this->auditRow($batch1->id, $alpha->id, HistoricalAttributionBatchWriter::EVIDENCE, $batch1->id));
        $batch2 = $this->reservation('Batch Two Desk', 'batch2@example.com', 'KO8', '2026-03-10 09:00:00', $alpha->id);
        DB::table('reservation_attributions')->insert($this->auditRow($batch2->id, $alpha->id, HistoricalAttributionBatch2Preflight::EVIDENCE_BY_CATEGORY['R'], $batch2->id));
        $batch3 = $this->reservation('Batch Three Desk', 'batch3@example.com', 'KO7', '2026-03-11 09:00:00', $alpha->id);
        DB::table('reservation_attributions')->insert($this->auditRow($batch3->id, $alpha->id, HistoricalAttributionBatch3Catalog::EVIDENCE, $batch3->id));

        $package = $this->emptyDirectory();
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $package]));
        $approved = $this->decisionForPackage($package, [$first->id, $second->id]);
        $admin = $this->admin();
        $artifact = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';

        $this->gate->listen = true;
        $approval = app(HistoricalAttributionBatch41aApproval::class)->approve(
            $package,
            $approved,
            $artifact,
            HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE,
            $admin,
            false
        );
        $this->assertSame([], $this->gate->writes);
        $this->assertFileExists($artifact.'.sha256');
        $preflight = app(HistoricalAttributionBatch41aWriter::class)->preflight($artifact);
        $this->assertSame([], $this->gate->writes);
        $this->gate->listen = false;
        $this->assertSame(2, $preflight['eligible']);
        $this->assertSame(0, $preflight['already_done']);
        $this->assertSame(64, strlen($approval['sha256']));

        $writer = app(HistoricalAttributionBatch41aWriter::class);
        $firstWrite = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 1, 1);
        $this->assertSame(1, $firstWrite['wrote']);
        $this->assertSame(1, $firstWrite['beyond_limit']);
        $this->assertSame($alpha->id, Reservation::query()->find($first->id)?->user_id);
        $this->assertNull(Reservation::query()->find($second->id)?->user_id);
        $this->assertSame('15.00', Reservation::query()->find($first->id)?->invoice_amount);

        $secondWrite = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 1, 1);
        $this->assertSame(1, $secondWrite['wrote']);
        $this->assertSame(1, $secondWrite['already_done']);
        $this->assertSame($alpha->id, Reservation::query()->find($second->id)?->user_id);
        $retry = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 1, 1);
        $this->assertSame(0, $retry['wrote']);
        $this->assertSame(2, $retry['already_done']);
        $this->assertSame(1, DB::table('reservation_attributions')->where('reservation_id', $first->id)->whereNotNull('active_reservation_id')->count());

        $outside = $this->reservation('Outside Scope', 'outside@example.com', 'KO6', '2026-03-12 09:00:00');
        DB::table('reservation_attributions')->insert($this->auditRow(
            $outside->id,
            $alpha->id,
            HistoricalAttributionBatch41aCatalog::evidenceFor(str_repeat('a', 64)),
            $outside->id
        ));
        $reconcile = app(HistoricalAttributionBatch41aReconcile::class)->compare($artifact);
        $this->assertSame(2, $reconcile['approved']);
        $this->assertSame(2, $reconcile['active_batch41a']);
        $this->assertSame(0, $reconcile['pending']);
        $this->assertSame(1, $reconcile['problems']);
        $this->assertSame(1, $reconcile['batch1_active']);
        $this->assertSame(1, $reconcile['batch2_active']);
        $this->assertSame(1, $reconcile['batch3_active']);

        $rolled = $writer->rollback($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_ROLLBACK, 1);
        $this->assertSame(1, $rolled['reversed']);
        $this->assertNull(Reservation::query()->find($first->id)?->user_id);
        $this->assertSame($alpha->id, Reservation::query()->find($second->id)?->user_id);
        $this->assertSame($alpha->id, Reservation::query()->find($batch1->id)?->user_id);
        $this->assertSame($alpha->id, Reservation::query()->find($batch2->id)?->user_id);
        $this->assertSame($alpha->id, Reservation::query()->find($batch3->id)?->user_id);
        $this->assertNotNull(DB::table('reservation_attributions')->where('reservation_id', $outside->id)->whereNotNull('active_reservation_id')->first());
        $writer->rollback($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_ROLLBACK, 1);
        $this->assertNull(Reservation::query()->find($second->id)?->user_id);
        $this->assertNotNull(DB::table('reservation_attributions')->where('reservation_id', $batch1->id)->whereNotNull('active_reservation_id')->first());
        $this->assertNotNull(DB::table('reservation_attributions')->where('reservation_id', $first->id)->whereNotNull('reversed_at')->first());
    }

    public function test_changed_identity_and_conflicting_audits_are_not_replaced(): void
    {
        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $gamma = $this->agency('Gamma Travel', 'gamma@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $changed = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $linked = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ9', '2026-04-15 18:00:00');
        $closed = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ8', '2026-02-01 09:00:00');
        $active = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ7', '2026-02-02 09:00:00');
        $package = $this->emptyDirectory();
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $package]));
        $decision = $this->decisionForPackage($package, [$changed->id, $linked->id, $closed->id, $active->id]);
        $admin = $this->admin();
        $artifact = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';
        app(HistoricalAttributionBatch41aApproval::class)->approve($package, $decision, $artifact, HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE, $admin, false);

        DB::table('reservations')->where('id', $changed->id)->update([
            'user_name' => 'Completely Different Person',
            'email' => 'changed@example.com',
        ]);
        DB::table('reservations')->where('id', $linked->id)->update(['user_id' => $gamma->id]);
        DB::table('reservation_attributions')->insert($this->auditRow($closed->id, $alpha->id, 'older-review', null, '2026-11-01 10:00:00'));
        DB::table('reservation_attributions')->insert($this->auditRow($active->id, $gamma->id, HistoricalAttributionBatchWriter::EVIDENCE, $active->id));
        DB::table('reservations')->where('id', $active->id)->update(['user_id' => $gamma->id]);

        $writer = app(HistoricalAttributionBatch41aWriter::class);
        $preview = $writer->preflight($artifact);
        $byId = [];
        foreach ($preview['rows'] as $row) {
            $byId[$row['reservation_id']] = $row['outcome'];
        }
        $this->assertSame('changed_since_freeze', $byId[(string) $changed->id]);
        $this->assertSame('rejected', $byId[(string) $linked->id]);
        $this->assertSame('manual_review', $byId[(string) $closed->id]);
        $this->assertSame('rejected', $byId[(string) $active->id]);

        $result = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 4, 4);
        $this->assertSame(0, $result['wrote']);
        $this->assertNull(Reservation::query()->find($changed->id)?->user_id);
        $this->assertSame($gamma->id, Reservation::query()->find($linked->id)?->user_id);
        $this->assertNull(Reservation::query()->find($closed->id)?->user_id);
        $this->assertSame($gamma->id, Reservation::query()->find($active->id)?->user_id);
        $this->assertSame(0, DB::table('reservation_attributions')->where('evidence', 'like', HistoricalAttributionBatch41aCatalog::EVIDENCE.'%')->count());
    }

    public function test_commands_refuse_the_wrong_package_and_protect_report_files(): void
    {
        $built = $this->syntheticPackage();
        $admin = $this->admin();
        $out = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';
        $keep = dirname($out).DIRECTORY_SEPARATOR.'keep.txt';
        file_put_contents($keep, 'keep');

        $this->gate->listen = true;
        $code = Artisan::call('reservations:approve-v1-batch41a', [
            '--package' => $built['package'],
            '--decision' => $built['decision'],
            '--confirm' => HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE,
            '--admin-id' => $admin->id,
            '--out' => $out,
        ]);
        $this->assertSame(1, $code);
        $this->assertSame([], $this->gate->writes);
        $this->gate->listen = false;
        $this->assertFileDoesNotExist($out);
        $this->assertSame('keep', (string) file_get_contents($keep));

        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $reservation = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $package = $this->emptyDirectory();
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $package]));
        $decision = $this->decisionForPackage($package, [$reservation->id]);
        $artifact = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';
        app(HistoricalAttributionBatch41aApproval::class)->approve($package, $decision, $artifact, HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE, $admin, false);

        $inside = base_path('batch41a-report-should-not-exist.csv');
        $this->assertSame(1, Artisan::call('reservations:apply-v1-batch41a', [
            'approval' => $artifact,
            '--report' => $inside,
        ]));
        $this->assertFileDoesNotExist($inside);

        $packaged = $package.DIRECTORY_SEPARATOR.'report.csv';
        $this->assertSame(1, Artisan::call('reservations:apply-v1-batch41a', [
            'approval' => $artifact,
            '--report' => $packaged,
        ]));
        $this->assertFileDoesNotExist($packaged);

        $report = $this->emptyDirectory().DIRECTORY_SEPARATOR.'report.csv';
        file_put_contents($report, "existing\n");
        $this->assertSame(1, Artisan::call('reservations:apply-v1-batch41a', [
            'approval' => $artifact,
            '--report' => $report,
        ]));
        $this->assertSame("existing\n", (string) file_get_contents($report));

        $fresh = $this->emptyDirectory().DIRECTORY_SEPARATOR.'report.csv';
        $this->assertSame(0, Artisan::call('reservations:apply-v1-batch41a', [
            'approval' => $artifact,
            '--report' => $fresh,
        ]));
        $this->assertStringContainsString('eligible', (string) file_get_contents($fresh));
        $this->assertNull($reservation->fresh()?->user_id);

        $this->assertSame(0, Artisan::call('reservations:apply-v1-batch41a', [
            'approval' => $artifact,
            '--report' => $this->emptyDirectory().DIRECTORY_SEPARATOR.'execute.csv',
            '--execute' => true,
            '--confirm' => HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY,
            '--admin-id' => $admin->id,
            '--limit' => 1,
        ]));
        $this->assertSame($alpha->id, $reservation->fresh()?->user_id);
        $this->assertSame(0, Artisan::call('reservations:reconcile-v1-batch41a', ['approval' => $artifact]));
        $this->assertStringContainsString('Active Batch 4.1a: 1', Artisan::output());
    }

    public function test_a_deferred_user_60_reservation_is_not_executed(): void
    {
        $sixty = $this->agency('Sixty Travel 606060', 'sixty@example.com');
        DB::table('users')->where('id', $sixty->id)->update(['id' => 60]);
        $sixty = User::query()->find(60);
        $this->assertInstanceOf(User::class, $sixty);
        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($sixty->id, 'SX60');
        $this->vehicle($alpha->id, 'PG1');
        $held = $this->reservation('Travel Sixty 606060', 'sixty@example.com', 'SX60', '2026-01-04 08:00:00');
        $approved = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $package = $this->emptyDirectory();
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $package]));
        $decision = $this->decisionForPackage($package, [$approved->id]);
        $admin = $this->admin();
        $artifact = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';
        app(HistoricalAttributionBatch41aApproval::class)->approve($package, $decision, $artifact, HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE, $admin, false);
        $result = app(HistoricalAttributionBatch41aWriter::class)->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 5, 5);
        $this->assertSame(1, $result['wrote']);
        $this->assertSame($alpha->id, $approved->fresh()?->user_id);
        $this->assertNull($held->fresh()?->user_id);
        $this->assertSame(0, DB::table('reservation_attributions')->where('reservation_id', $held->id)->count());
    }

    public function test_a_failed_report_does_not_roll_back_or_duplicate_the_attribution(): void
    {
        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $reservation = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $package = $this->emptyDirectory();
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $package]));
        $decision = $this->decisionForPackage($package, [$reservation->id]);
        $admin = $this->admin();
        $artifact = $this->emptyDirectory().DIRECTORY_SEPARATOR.'approval.json';
        app(HistoricalAttributionBatch41aApproval::class)->approve($package, $decision, $artifact, HistoricalAttributionBatch41aCatalog::CONFIRM_APPROVE, $admin, false);
        $report = new \App\Services\Reservation\HistoricalAttributionBatch41aReport();
        $path = $this->emptyDirectory().DIRECTORY_SEPARATOR.'report.csv';
        $report->begin($path);
        $this->assertStringContainsString('reservation_id', (string) file_get_contents($path));
        $writer = app(HistoricalAttributionBatch41aWriter::class);
        $written = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 1, 1);
        $this->assertSame(1, $written['wrote']);
        unlink($path);
        mkdir($path);
        try {
            $report->append($path, $written['rows'], true);
            $this->fail('A missing report file must fail after the commit.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('were not rolled back', $e->getMessage());
        }
        $this->assertSame($alpha->id, $reservation->fresh()?->user_id);
        $retry = $writer->execute($artifact, $admin, HistoricalAttributionBatch41aCatalog::CONFIRM_APPLY, 1, 1);
        $this->assertSame(0, $retry['wrote']);
        $this->assertSame(1, $retry['already_done']);
        $reconcile = app(HistoricalAttributionBatch41aReconcile::class)->compare($artifact);
        $this->assertSame(1, $reconcile['active_batch41a']);
        $this->assertSame(1, $reconcile['already_done']);
        rmdir($path);
    }

    /**
     * @return array{package: string, decision: string}
     */
    private function syntheticPackage(): array
    {
        $package = $this->emptyDirectory();
        $groups = [];
        $candidates = [];
        $approvedGroups = [];
        $deferredGroups = [];
        $reservationId = 1000;
        $groupNumber = 0;
        for ($userId = 1; $userId <= 53; $userId++) {
            $copies = $userId <= 22 ? 2 : 1;
            for ($copy = 0; $copy < $copies; $copy++) {
                $count = $groupNumber < 52 ? 6 : 5;
                $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey($userId, 'agency '.$userId.' group '.$copy);
                $groups[] = [$key, $userId, $count];
                $ids = [];
                for ($n = 0; $n < $count; $n++) {
                    $candidates[] = [$reservationId, $key, $userId];
                    $ids[] = $reservationId;
                    $reservationId++;
                }
                $approvedGroups[] = [
                    'group_key' => $key,
                    'proposed_user_id' => $userId,
                    'reservation_ids' => $ids,
                ];
                $groupNumber++;
            }
        }
        $deferredCounts = [4, 4, 3, 3, 3];
        $deferredId = 9001;
        foreach ($deferredCounts as $index => $count) {
            $key = HistoricalAttributionBatch4Diagnostics::batch41GroupKey(60, 'deferred user 60 group '.$index);
            $groups[] = [$key, 60, $count];
            $ids = [];
            for ($n = 0; $n < $count; $n++) {
                $candidates[] = [$deferredId, $key, 60];
                $ids[] = $deferredId;
                $deferredId++;
            }
            $deferredGroups[] = [
                'group_key' => $key,
                'proposed_user_id' => 60,
                'reservation_ids' => $ids,
                'reason' => 'Owner deferred this user 60 group.',
            ];
        }
        $this->assertSame(75, count($approvedGroups));
        $this->assertSame(427, array_sum(array_map(fn (array $group): int => count($group['reservation_ids']), $approvedGroups)));
        $this->assertSame(80, count($groups));
        $this->assertSame(444, count($candidates));

        $this->writeCsv($package.DIRECTORY_SEPARATOR.'groups.csv', ['group_key', 'proposed_user_id', 'reservations'], array_map(
            fn (array $group): array => [(string) $group[0], (string) $group[1], (string) $group[2]],
            $groups
        ));
        $this->writeCsv($package.DIRECTORY_SEPARATOR.'candidates.csv', ['reservation_id', 'group_key', 'proposed_user_id'], array_map(
            fn (array $row): array => [(string) $row[0], (string) $row[1], (string) $row[2]],
            $candidates
        ));
        $excludedKey = hash('sha256', 'batch41b-excluded');
        $exclusion = [
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'deferred_groups' => [[
                'group_key' => $excludedKey,
                'proposed_user_id' => 9,
                'reservations' => 2,
            ]],
        ];
        file_put_contents($package.DIRECTORY_SEPARATOR.'exclusion-summary.json', json_encode($exclusion, JSON_THROW_ON_ERROR)."\n");
        $files = [];
        foreach (['groups.csv', 'candidates.csv', 'exclusion-summary.json'] as $name) {
            $files[] = [
                'name' => $name,
                'sha256' => hash_file('sha256', $package.DIRECTORY_SEPARATOR.$name),
            ];
        }
        $manifest = [
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'frozen' => true,
            'approval' => false,
            'files' => $files,
        ];
        file_put_contents($package.DIRECTORY_SEPARATOR.'manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)."\n");
        $lines = [];
        foreach (['groups.csv', 'candidates.csv', 'exclusion-summary.json', 'manifest.json'] as $name) {
            $lines[] = hash_file('sha256', $package.DIRECTORY_SEPARATOR.$name).'  '.$name;
        }
        file_put_contents($package.DIRECTORY_SEPARATOR.'checksums.sha256', implode("\n", $lines)."\n");

        $decision = $this->ownerDecision($package, $approvedGroups, $deferredGroups);

        return ['package' => $package, 'decision' => $decision];
    }

    /**
     * @param  list<int>  $ids
     */
    private function decisionForPackage(string $package, array $ids): string
    {
        $groups = $this->csvMap($package.DIRECTORY_SEPARATOR.'groups.csv', 'group_key');
        $candidates = $this->csvMap($package.DIRECTORY_SEPARATOR.'candidates.csv', 'reservation_id');
        $byGroup = [];
        foreach ($candidates as $row) {
            $byGroup[$row['group_key']][] = (int) $row['reservation_id'];
        }
        $wanted = array_fill_keys(array_map(intval(...), $ids), true);
        $approved = [];
        $deferred = [];
        foreach ($byGroup as $key => $reservationIds) {
            $selected = array_values(array_filter($reservationIds, fn (int $id): bool => isset($wanted[$id])));
            $group = [
                'group_key' => $key,
                'proposed_user_id' => (int) $groups[$key]['proposed_user_id'],
                'reservation_ids' => $reservationIds,
            ];
            if ($selected === []) {
                $group['reason'] = 'Deferred by this owner decision.';
                $deferred[] = $group;
                continue;
            }
            $this->assertSame($reservationIds, $selected);
            $approved[] = $group;
        }

        return $this->ownerDecision($package, $approved, $deferred);
    }

    /**
     * @param  list<array<string, mixed>>  $approved
     * @param  list<array<string, mixed>>  $deferred
     */
    private function ownerDecision(string $package, array $approved, array $deferred): string
    {
        $hash = fn (string $name): string => (string) hash_file('sha256', $package.DIRECTORY_SEPARATOR.$name);
        $approvedIds = 0;
        $users = [];
        foreach ($approved as $group) {
            $approvedIds += count($group['reservation_ids']);
            $users[$group['proposed_user_id']] = true;
        }
        $deferredIds = 0;
        foreach ($deferred as $group) {
            $deferredIds += count($group['reservation_ids']);
        }

        return $this->writeDecision([
            'document_type' => HistoricalAttributionBatch41aCatalog::DECISION_DOCUMENT_TYPE,
            'decision_status' => HistoricalAttributionBatch41aCatalog::DECISION_STATUS,
            'batch' => HistoricalAttributionBatch4Diagnostics::BATCH41A_ID,
            'source_package' => [
                'production_directory' => '/tmp/batch41a-fixture',
                'manifest_sha256' => $hash('manifest.json'),
                'groups_csv_sha256' => $hash('groups.csv'),
                'candidates_csv_sha256' => $hash('candidates.csv'),
                'exclusion_summary_sha256' => $hash('exclusion-summary.json'),
                'checksums_file_sha256' => $hash('checksums.sha256'),
            ],
            'approval_scope' => [
                'approved_groups' => count($approved),
                'approved_reservations' => $approvedIds,
                'approved_distinct_agencies' => count($users),
                'deferred_groups' => count($deferred),
                'deferred_reservations' => $deferredIds,
                'deferred_user_id' => HistoricalAttributionBatch41aCatalog::DEFERRED_USER_ID,
                'review_basis' => 'Sanitized fixture using the owner decision schema.',
            ],
            'constraints' => [
                'This record does not authorize an immediate database write',
            ],
            'approved_groups' => $approved,
            'deferred_groups' => $deferred,
        ]);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function writeDecision(array $document): string
    {
        $directory = $this->emptyDirectory();
        $path = $directory.DIRECTORY_SEPARATOR.'decision.json';
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR)."\n");

        return $path;
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    private function writeCsv(string $path, array $header, array $rows): void
    {
        $handle = fopen($path, 'wb');
        $this->assertNotFalse($handle);
        fputcsv($handle, $header, ',', '"', '\\', "\n");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '\\', "\n");
        }
        fclose($handle);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function csvMap(string $path, string $key): array
    {
        $handle = fopen($path, 'rb');
        $this->assertNotFalse($handle);
        $header = fgetcsv($handle, 0, ',', '"', '\\');
        $this->assertIsArray($header);
        $map = [];
        while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $row = [];
            foreach ($header as $index => $column) {
                $row[(string) $column] = (string) $data[$index];
            }
            $map[$row[$key]] = $row;
        }
        fclose($handle);

        return $map;
    }

    private function emptyDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v1-batch41a-attr-'.uniqid('', true);
        mkdir($directory);
        $this->directories[] = $directory;

        return $directory;
    }

    private function agency(string $name, string $email): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
        ]);
    }

    private function vehicle(int $userId, string $plate): Vehicle
    {
        return Vehicle::query()->create([
            'user_id' => $userId,
            'license_plate' => $plate,
            'vehicle_type_id' => $this->vehicleType()->id,
            'status' => Vehicle::STATUS_ACTIVE,
        ]);
    }

    private function reservation(string $name, string $email, string $plate, string $createdAt, ?int $userId = null): Reservation
    {
        $slot = ListOfTimeSlot::query()->first() ?? ListOfTimeSlot::query()->create(['time_slot' => '10:00 - 10:20']);
        $reservation = Reservation::query()->create([
            'user_id' => null,
            'user_name' => $name,
            'country' => 'ME',
            'license_plate' => $plate,
            'email' => $email,
            'vehicle_type_id' => $this->vehicleType()->id,
            'drop_off_time_slot_id' => $slot->id,
            'pick_up_time_slot_id' => $slot->id,
            'reservation_date' => '2026-04-01',
            'status' => 'paid',
            'invoice_amount' => '15.00',
            'reservation_kind' => ReservationKind::TIME_SLOTS,
            'email_sent' => Reservation::EMAIL_NOT_SENT,
            'created_by_admin' => false,
            'merchant_transaction_id' => 'mt-'.uniqid('', true),
        ]);
        DB::table('reservations')->where('id', $reservation->id)->update([
            'user_id' => $userId,
            'user_name' => $name,
            'email' => $email,
            'license_plate' => $plate,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $reservation->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditRow(int $reservationId, int $agencyId, string $evidence, ?int $active, ?string $reversedAt = null): array
    {
        return [
            'reservation_id' => $reservationId,
            'active_reservation_id' => $active,
            'agency_user_id' => $agencyId,
            'previous_user_id' => null,
            'evidence' => $evidence,
            'attributed_at' => '2026-11-01 10:00:00',
            'attributed_by_admin_id' => null,
            'reversed_at' => $reversedAt,
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:00:00',
        ];
    }

    private function admin(): Admin
    {
        return Admin::query()->create([
            'username' => 'batch41a-admin-'.uniqid(),
            'email' => 'batch41a-'.uniqid('', true).'@example.com',
            'password' => 'secret-password-batch',
            'control_access' => false,
            'admin_access' => true,
        ]);
    }

    private function vehicleType(): VehicleType
    {
        return VehicleType::query()->first() ?? VehicleType::query()->create(['price' => 15]);
    }
}
