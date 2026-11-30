<?php

namespace Tests\Feature\Reservation;

use App\Models\ListOfTimeSlot;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Services\Reservation\HistoricalAttributionBatch4Diagnostics;
use App\Services\Reservation\HistoricalAttributionBatchWriter;
use App\Support\ReservationKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class HistoricalAttributionBatch41GroupAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private string $reportPath;

    /** @var object{listen: bool, writes: list<string>} */
    private object $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reportPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v1-batch41-groups-'.uniqid('', true).'.csv';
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
        if (is_file($this->reportPath)) {
            unlink($this->reportPath);
        }
        parent::tearDown();
    }

    public function test_population_groups_match_the_same_user_classifier_and_reconcile(): void
    {
        $alpha = $this->agency('Alpha Travel', 'alpha@example.com');
        $gamma = $this->agency('Gamma Travel', 'gamma@example.com');
        $other = $this->agency('Other Cars', 'other-cars@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $this->vehicle($alpha->id, 'ZZ1');
        $this->vehicle($other->id, 'ZZ1');
        $this->vehicle($gamma->id, 'PG2');
        $gammaVehicle = $this->vehicle($gamma->id, 'PG3');

        for ($i = 0; $i < 10; $i++) {
            $this->reservation(
                'Travel Alpha',
                'alpha@example.com',
                $i < 6 ? 'PG1' : 'ZZ1',
                $i < 6 ? '2026-01-01 08:00:00' : '2026-04-15 18:00:00',
                null,
                $i % 2 === 0 ? 'paid' : 'confirmed'
            );
        }
        for ($i = 0; $i < 5; $i++) {
            $this->reservation('Alpha Travel Ltd', 'alpha@example.com', 'ZZ9', '2026-02-02 09:00:00');
        }
        $this->reservation('Travel Alpha Inc', 'alpha@example.com', 'ZZ8', '2026-02-03 09:00:00', null, 'paid');
        $this->reservation('Travel Alpha Inc', 'alpha@example.com', 'ZZ8', '2026-02-04 09:00:00', null, 'confirmed');
        $this->reservation('Alpha Travel Gmbh', 'alpha@example.com', 'ZZ7', '2026-02-05 09:00:00');

        $this->reservation('Travel Alpha', 'alpha@example.com', '', '2026-03-01 09:00:00');
        $this->reservation('Travel Gamma', 'alpha@example.com', 'PG2', '2026-03-02 09:00:00');
        $this->reservation('Travel Alpha', 'alpha@example.com', 'ZZ2', '2026-03-03 09:00:00', null, 'paid', $gammaVehicle->id);
        $this->reservation('Travel Alpha', 'guest@example.com', 'PG1', '2026-03-04 09:00:00');
        $this->reservation('Alpha Travel', 'alpha@example.com', 'PG1', '2026-03-05 09:00:00');
        $this->reservation('Travel Alpha', 'alpha@example.com', 'PG1', '2026-03-06 09:00:00', $alpha->id);
        $audited = $this->reservation('Other Desk', 'anchor@example.com', 'KO9', '2026-03-07 09:00:00');
        DB::table('reservation_attributions')->insert($this->auditRow($audited->id, $alpha->id, HistoricalAttributionBatchWriter::EVIDENCE, $audited->id));
        $this->reservation('Travel Alpha', 'alpha@example.com', 'PG1', '2026-06-18 00:00:00');

        $this->gate->listen = true;
        $result = app(HistoricalAttributionBatch4Diagnostics::class)->analyzeGroups();
        $this->assertSame([], $this->gate->writes);

        $population = $result['population'];
        $this->assertSame(1086, $result['expected_candidates']);
        $this->assertFalse($population['matches_expected']);
        $this->assertSame(18, $population['candidates']);
        $this->assertSame(21, $population['ac_both']);
        $this->assertSame(20, $population['same_user']);
        $this->assertSame(1, $population['different_user']);
        $this->assertSame(1, $population['same_user_conflict']);
        $this->assertSame(19, $population['same_user_no_conflict']);
        $this->assertSame(1, $population['excluded_ambiguity_only']);
        $this->assertSame(['plate_missing' => 1], $population['ambiguity_flags']);
        $this->assertTrue($population['ambiguity_explains_gap_from_no_conflict']);
        $this->assertSame(18, $population['same_user_no_conflict'] - $population['excluded_ambiguity_only']);

        $concentration = $result['concentration'];
        $this->assertSame(18, $concentration['reservations']);
        $this->assertSame(1, $concentration['users']);
        $this->assertSame(4, $concentration['names']);
        $this->assertSame(4, $concentration['groups']);
        $this->assertSame(['groups' => 1, 'reservations' => 1], $concentration['sizes']['1']);
        $this->assertSame(['groups' => 1, 'reservations' => 2], $concentration['sizes']['2_4']);
        $this->assertSame(['groups' => 1, 'reservations' => 5], $concentration['sizes']['5_9']);
        $this->assertSame(['groups' => 1, 'reservations' => 10], $concentration['sizes']['10_plus']);
        $this->assertTrue($concentration['sizes_reconcile']);
        $this->assertSame(
            $concentration['groups'],
            $concentration['sizes']['1']['groups'] + $concentration['sizes']['2_4']['groups'] + $concentration['sizes']['5_9']['groups'] + $concentration['sizes']['10_plus']['groups']
        );
        $this->assertSame(
            $concentration['reservations'],
            $concentration['sizes']['1']['reservations'] + $concentration['sizes']['2_4']['reservations'] + $concentration['sizes']['5_9']['reservations'] + $concentration['sizes']['10_plus']['reservations']
        );

        $large = $this->groupWithCount($result, 10);
        $this->assertSame($alpha->id, $large['proposed_user_id']);
        $this->assertSame('g1', $large['group_id']);
        $this->assertSame('travel alpha', $large['historical_name']);
        $this->assertSame('alpha travel', $large['registered_name_redacted']);
        $this->assertSame(1, $large['distinct_emails']);
        $this->assertFalse($large['multiple_emails']);
        $this->assertSame(2, $large['distinct_plates']);
        $this->assertTrue($large['multiple_plates']);
        $this->assertSame(6, $large['exclusive_registry_plate']);
        $this->assertSame(4, $large['without_exclusive_registry_plate']);
        $this->assertSame(['users.email', 'users.name_variation', 'vehicle_registry_plate'], $large['supporting']);
        $this->assertSame(['exploratory_alias', 'users.email', 'vehicles'], $large['provenance']);
        $this->assertSame(['registry_plate_shared'], $large['warnings']);
        $this->assertTrue($large['needs_review']);
        $this->assertTrue($large['consistent_single_agency']);
        $this->assertFalse($large['shared_historical_name']);
        $this->assertSame('2026-01-01 08:00:00', $large['earliest_created_at']);
        $this->assertSame('2026-04-15 18:00:00', $large['latest_created_at']);
        $this->assertSame(['confirmed', 'paid'], $large['statuses']);

        $pair = $this->groupWithCount($result, 2);
        $this->assertSame(1, $pair['distinct_emails']);
        $this->assertSame(1, $pair['distinct_plates']);
        $this->assertSame(['confirmed', 'paid'], $pair['statuses']);
        $this->assertSame(['exploratory_alias', 'users.email'], $pair['provenance']);
        $this->assertSame([], $pair['warnings']);

        $mid = $this->groupWithCount($result, 5);
        $this->assertSame(0, $mid['exclusive_registry_plate']);
        $this->assertSame(5, $mid['without_exclusive_registry_plate']);
        $this->assertSame(['users.email', 'users.name_variation'], $mid['supporting']);

        $this->assertSame(0, $result['distinctions']['multiple_emails_groups']);
        $this->assertSame(1, $result['distinctions']['multiple_plates_groups']);
        $this->assertSame(10, $result['distinctions']['multiple_plates_reservations']);
        $this->assertSame(1, $result['distinctions']['review_warning_groups']);
        $this->assertSame(0, $result['distinctions']['shared_name_groups']);
        $this->assertSame(4, $result['distinctions']['consistent_groups']);
        $this->assertSame(18, $result['distinctions']['consistent_reservations']);
        $this->assertSame([
            ['group_id' => 'g1', 'proposed_user_id' => $alpha->id, 'reservations' => 10],
            ['group_id' => 'g2', 'proposed_user_id' => $alpha->id, 'reservations' => 5],
            ['group_id' => 'g3', 'proposed_user_id' => $alpha->id, 'reservations' => 2],
            ['group_id' => 'g4', 'proposed_user_id' => $alpha->id, 'reservations' => 1],
        ], $result['top_groups']);
        $this->assertSame([
            ['proposed_user_id' => $alpha->id, 'reservations' => 18],
        ], $result['top_users']);
        $this->assertStringNotContainsString('guest@example.com', (string) json_encode($result['groups']));
    }

    public function test_a_shared_alias_does_not_create_two_agency_groups(): void
    {
        $first = $this->agency('Alpha Travel Ltd', 'first@example.com');
        $second = $this->agency('Travel Alpha Inc', 'second@example.com');
        $this->reservation('Alpha Travel', 'first@example.com', 'ZZ9', '2026-04-01 10:00:00');
        $this->reservation('Alpha Travel', 'second@example.com', 'ZZ8', '2026-04-02 10:00:00');

        $result = app(HistoricalAttributionBatch4Diagnostics::class)->analyzeGroups();
        $discovery = app(HistoricalAttributionBatch4Diagnostics::class)->collect();

        $this->assertSame(0, $result['population']['candidates']);
        $this->assertSame(0, $result['population']['ac_both']);
        $this->assertSame(0, $result['distinctions']['shared_name_groups']);
        $this->assertSame([], $result['groups']);
        $this->assertSame(2, $discovery['categories']['b4a']['reservations']);
        $this->assertSame(0, $discovery['categories']['b4c']['reservations']);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_report_redacts_names_and_refuses_an_unsafe_path(): void
    {
        $agency = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($agency->id, 'PG1');
        $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-04-01 10:00:00');

        $this->gate->listen = true;
        $this->assertSame(0, Artisan::call('reservations:diagnose-v1-batch41-groups', ['--report' => $this->reportPath]));
        $output = Artisan::output();
        $this->assertSame([], $this->gate->writes);
        $this->gate->listen = false;

        $this->assertStringContainsString('Candidate reservations: 1', $output);
        $this->assertStringContainsString('g1 user '.$agency->id.' reservations 1', $output);
        $this->assertStringContainsString('Candidate count matches that snapshot: no', $output);
        $this->assertStringNotContainsString('secret-guest@example.com', $output);
        $this->assertStringNotContainsString('123456', $output);
        $this->assertStringNotContainsString('Travel Alpha', $output);
        $this->assertStringNotContainsString('Alpha Travel', $output);
        $this->assertStringNotContainsString('travel alpha', $output);

        $report = (string) file_get_contents($this->reportPath);
        $this->assertStringContainsString('travel alpha [number]', $report);
        $this->assertStringContainsString('alpha travel [number]', $report);
        $this->assertStringContainsString('users.email|users.name_variation|vehicle_registry_plate', $report);
        $this->assertStringContainsString('exploratory_alias|users.email|vehicles', $report);
        $this->assertStringNotContainsString('secret-guest@example.com', $report);
        $this->assertStringNotContainsString('123456', $report);
        $this->assertStringNotContainsString('reservation_id', $report);
        $this->assertSame(1, substr_count($report, "\ngroup,"));

        $before = $report;
        $this->assertSame(1, Artisan::call('reservations:diagnose-v1-batch41-groups', ['--report' => $this->reportPath]));
        $this->assertStringContainsString('was not overwritten', Artisan::output());
        $this->assertSame($before, (string) file_get_contents($this->reportPath));

        $inside = storage_path('app/v1-batch41-groups-refused.csv');
        $this->assertSame(1, Artisan::call('reservations:diagnose-v1-batch41-groups', ['--report' => $inside]));
        $this->assertStringContainsString('outside the repository', Artisan::output());
        $this->assertFileDoesNotExist($inside);
    }

    public function test_redaction_covers_email_phone_and_long_numbers(): void
    {
        $this->assertSame(
            'Adria [email] [phone] id [number]',
            HistoricalAttributionBatch4Diagnostics::redactReviewText('Adria desk@example.com +382 67 123 456 id 123456')
        );
        $this->assertSame('[phone]', HistoricalAttributionBatch4Diagnostics::redactReviewText('067/123-456'));
        $this->assertSame('Adria 2024', HistoricalAttributionBatch4Diagnostics::redactReviewText('Adria 2024'));
        $this->assertSame('PG123AB', HistoricalAttributionBatch4Diagnostics::redactReviewText('PG123AB'));
    }

    public function test_missing_audit_table_fails_without_migrating(): void
    {
        Schema::drop('reservation_attributions');

        try {
            $this->artisan('reservations:diagnose-v1-batch41-groups')
                ->expectsOutputToContain('does not migrate')
                ->assertFailed();
            $this->assertFalse(Schema::hasTable('reservation_attributions'));
        } finally {
            if (! Schema::hasTable('reservation_attributions')) {
                Schema::create('reservation_attributions', function ($table): void {
                    $table->id();
                    $table->unsignedBigInteger('reservation_id');
                    $table->unsignedBigInteger('active_reservation_id')->nullable()->unique();
                    $table->unsignedBigInteger('agency_user_id');
                    $table->unsignedBigInteger('previous_user_id')->nullable();
                    $table->string('evidence', 500);
                    $table->timestamp('attributed_at');
                    $table->unsignedBigInteger('attributed_by_admin_id')->nullable();
                    $table->timestamp('reversed_at')->nullable();
                    $table->unsignedBigInteger('reversed_by_admin_id')->nullable();
                    $table->string('reversal_evidence', 500)->nullable();
                    $table->timestamps();
                    $table->index('reservation_id');
                    $table->index('agency_user_id');
                });
            }
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function groupWithCount(array $result, int $reservations): array
    {
        foreach ($result['groups'] as $group) {
            if ($group['reservations'] === $reservations) {
                return $group;
            }
        }

        $this->fail('No group had '.$reservations.' reservations.');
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

    private function reservation(
        string $name,
        string $email,
        string $plate,
        string $createdAt,
        ?int $userId = null,
        string $status = 'paid',
        ?int $vehicleId = null
    ): Reservation {
        $slot = ListOfTimeSlot::query()->first() ?? ListOfTimeSlot::query()->create(['time_slot' => '10:00 - 10:20']);
        $reservation = Reservation::query()->create([
            'user_id' => null,
            'user_name' => $name === '' ? 'placeholder' : $name,
            'country' => 'ME',
            'license_plate' => $plate === '' ? 'PLACE' : $plate,
            'email' => $email === '' ? 'placeholder@example.com' : $email,
            'vehicle_type_id' => $this->vehicleType()->id,
            'drop_off_time_slot_id' => $slot->id,
            'pick_up_time_slot_id' => $slot->id,
            'reservation_date' => '2026-04-01',
            'status' => $status,
            'invoice_amount' => '15.00',
            'reservation_kind' => ReservationKind::TIME_SLOTS,
            'email_sent' => Reservation::EMAIL_NOT_SENT,
            'created_by_admin' => false,
            'merchant_transaction_id' => 'mt-'.uniqid('', true),
        ]);
        DB::table('reservations')->where('id', $reservation->id)->update([
            'user_id' => $userId,
            'vehicle_id' => $vehicleId,
            'user_name' => $name,
            'email' => $email,
            'license_plate' => $plate,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $reservation->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditRow(int $reservationId, int $agencyId, string $evidence, ?int $active): array
    {
        return [
            'reservation_id' => $reservationId,
            'active_reservation_id' => $active,
            'agency_user_id' => $agencyId,
            'previous_user_id' => null,
            'evidence' => $evidence,
            'attributed_at' => '2026-11-01 10:00:00',
            'attributed_by_admin_id' => null,
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:00:00',
        ];
    }

    private function vehicleType(): VehicleType
    {
        return VehicleType::query()->first() ?? VehicleType::query()->create(['price' => 15]);
    }
}
