<?php

namespace Tests\Feature\Reservation;

use App\Models\ListOfTimeSlot;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Services\Reservation\HistoricalAttributionBatch41aPreparer;
use App\Services\Reservation\HistoricalAttributionBatch4Diagnostics;
use App\Services\Reservation\HistoricalAttributionBatchWriter;
use App\Support\ReservationKind;
use App\Support\ReservationOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class HistoricalAttributionBatch41aPreparationTest extends TestCase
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

    public function test_package_freezes_warning_free_groups_from_one_classifier_snapshot(): void
    {
        $built = $this->population();
        $alpha = $built['alpha'];
        $directory = $this->emptyDirectory();
        $second = $this->emptyDirectory();
        $umask = umask();

        $this->gate->listen = true;
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $directory]));
        $output = Artisan::output();
        $this->assertSame([], $this->gate->writes);
        $this->assertSame($umask, umask());
        $this->gate->listen = false;
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['groups.csv', 'candidates.csv', 'exclusion-summary.json', 'manifest.json', 'checksums.sha256'] as $name) {
                $this->assertSame(0600, fileperms($directory.DIRECTORY_SEPARATOR.$name) & 0777);
            }
        }

        $this->assertStringContainsString('Batch 4.1a groups: 2', $output);
        $this->assertStringContainsString('Batch 4.1a reservations: 3', $output);
        $this->assertStringContainsString('Batch 4.1b groups: 1', $output);
        $this->assertStringContainsString('Batch 4.1b reservations: 2', $output);
        $this->assertStringContainsString('Batch 4.1a counts match the prior snapshot: no', $output);
        $this->assertStringContainsString('not approval', $output);
        $this->assertStringNotContainsString('secret-guest@example.com', $output);
        $this->assertStringNotContainsString('Travel Alpha', $output);
        $this->assertStringNotContainsString('travel alpha', $output);
        $this->assertStringNotContainsString('g1', $output);

        $groups = $this->readCsv($directory, HistoricalAttributionBatch41aPreparer::FILE_GROUPS);
        $candidates = $this->readCsv($directory, HistoricalAttributionBatch41aPreparer::FILE_CANDIDATES);
        $manifest = $this->readJson($directory, HistoricalAttributionBatch41aPreparer::FILE_MANIFEST);
        $exclusion = $this->readJson($directory, HistoricalAttributionBatch41aPreparer::FILE_EXCLUSION);
        $blob = $this->packageText($directory);

        $cleanKey = hash('sha256', "v1-batch41a\n".$alpha->id."\ntravel alpha 123456");
        $otherKey = hash('sha256', "v1-batch41a\n".$alpha->id."\ntravel alpha inc 123456");
        $redactedKey = hash('sha256', "v1-batch41a\n".$alpha->id."\ntravel alpha [number]");
        $this->assertNotSame($cleanKey, $redactedKey);
        $this->assertSame($cleanKey, HistoricalAttributionBatch4Diagnostics::batch41GroupKey($alpha->id, 'travel alpha 123456'));

        $this->assertSame(['group_key', 'proposed_user_id', 'registered_name', 'historical_name', 'reservations', 'distinct_emails', 'distinct_plates', 'exclusive_registry_plate', 'without_exclusive_registry_plate', 'supporting', 'provenance', 'earliest_created_at', 'latest_created_at', 'warnings', 'review_status'], $groups[0]);
        $this->assertSame($cleanKey, $groups[1][0]);
        $this->assertSame((string) $alpha->id, $groups[1][1]);
        $this->assertSame('alpha travel [number]', $groups[1][2]);
        $this->assertSame('travel alpha [number]', $groups[1][3]);
        $this->assertSame('2', $groups[1][4]);
        $this->assertSame('1', $groups[1][5]);
        $this->assertSame('2', $groups[1][6]);
        $this->assertSame('1', $groups[1][7]);
        $this->assertSame('1', $groups[1][8]);
        $this->assertSame('users.email|users.name_variation|vehicle_registry_plate', $groups[1][9]);
        $this->assertSame('exploratory_alias|users.email|vehicles', $groups[1][10]);
        $this->assertSame('2026-01-01 08:00:00', $groups[1][11]);
        $this->assertSame('2026-04-15 18:00:00', $groups[1][12]);
        $this->assertSame('', $groups[1][13]);
        $this->assertSame('pending_review', $groups[1][14]);
        $this->assertSame($otherKey, $groups[2][0]);
        $this->assertSame('1', $groups[2][4]);
        $this->assertSame('pending_review', $groups[2][14]);

        $this->assertSame([
            (string) $built['inc']->id,
            (string) $built['exclusive']->id,
            (string) $built['plain']->id,
        ], array_column(array_slice($candidates, 1), 0));
        $this->assertSame([$otherKey, $cleanKey, $cleanKey], array_column(array_slice($candidates, 1), 1));
        $this->assertSame([(string) $alpha->id, (string) $alpha->id, (string) $alpha->id], array_column(array_slice($candidates, 1), 2));
        $this->assertSame(['yes', 'yes', 'yes'], array_column(array_slice($candidates, 1), 3));
        $this->assertSame(['differs_from_registered_name', 'differs_from_registered_name', 'differs_from_registered_name'], array_column(array_slice($candidates, 1), 4));
        $this->assertSame(['yes', 'yes', 'yes'], array_column(array_slice($candidates, 1), 5));
        $this->assertSame(['yes', 'yes', 'yes'], array_column(array_slice($candidates, 1), 6));
        $this->assertSame(['not_exclusive', 'exclusive', 'not_exclusive'], array_column(array_slice($candidates, 1), 7));
        $this->assertSame(['none', 'none', 'none'], array_column(array_slice($candidates, 1), 10));
        $this->assertSame(['none', 'none', 'none'], array_column(array_slice($candidates, 1), 11));
        $this->assertSame(['none', 'none', 'none'], array_column(array_slice($candidates, 1), 12));
        $this->assertCount(count(array_unique(array_column(array_slice($candidates, 1), 0))), array_slice($candidates, 1));

        $candidateIds = array_map('intval', array_column(array_slice($candidates, 1), 0));
        $this->assertNotContains($built['warnedExclusive']->id, $candidateIds);
        $this->assertNotContains($built['warnedShared']->id, $candidateIds);
        $this->assertNotContains($built['missingPlate']->id, $candidateIds);
        $this->assertNotContains($built['differentUser']->id, $candidateIds);
        $this->assertNotContains($built['vehicleConflict']->id, $candidateIds);
        $this->assertNotContains($built['otherEmail']->id, $candidateIds);
        $this->assertNotContains($built['exactName']->id, $candidateIds);
        $this->assertNotContains($built['attributed']->id, $candidateIds);
        $this->assertNotContains($built['audited']->id, $candidateIds);
        $this->assertNotContains($built['boundary']->id, $candidateIds);

        $this->assertSame(5, $exclusion['input']['reservations']);
        $this->assertSame(3, $exclusion['input']['groups']);
        $this->assertSame(3, $exclusion['batch41a']['reservations']);
        $this->assertSame(2, $exclusion['batch41a']['groups']);
        $this->assertSame(2, $exclusion['batch41b']['reservations']);
        $this->assertSame(1, $exclusion['batch41b']['groups']);
        $this->assertTrue($exclusion['reconciles']);
        $this->assertCount(1, $exclusion['deferred_groups']);
        $this->assertSame([$alpha->id], array_column($exclusion['deferred_groups'], 'proposed_user_id'));
        $this->assertSame(['registry_plate_shared'], $exclusion['deferred_groups'][0]['warnings']);
        $this->assertSame('alpha travel ltd [number]', $exclusion['deferred_groups'][0]['historical_name']);
        $this->assertSame(2, $exclusion['deferred_groups'][0]['reservations']);

        $this->assertSame('v1-batch41a', $manifest['batch']);
        $this->assertTrue($manifest['frozen']);
        $this->assertTrue($manifest['read_only']);
        $this->assertFalse($manifest['approval']);
        $this->assertFalse($manifest['attribution']);
        $this->assertSame(ReservationOrigin::IMPORTED_BEFORE, $manifest['cohort_cutoff']);
        $this->assertSame(HistoricalAttributionBatch4Diagnostics::BATCH41A_ALGORITHM, $manifest['algorithm']['id']);
        $this->assertSame(3, $manifest['counts']['candidate_reservations']);
        $this->assertSame(2, $manifest['counts']['groups']);
        $this->assertSame(1, $manifest['counts']['distinct_proposed_users']);
        $this->assertSame(80, $manifest['baseline']['batch41a_groups']);
        $this->assertSame(444, $manifest['baseline']['batch41a_reservations']);
        $this->assertFalse($manifest['baseline_matches']);
        $this->assertFalse($manifest['baseline_comparison']['batch41a_groups']);
        $this->assertSame(hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'groups.csv'), $manifest['files'][0]['sha256']);
        $this->assertSame(hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'candidates.csv'), $manifest['files'][1]['sha256']);
        $this->assertSame(hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'exclusion-summary.json'), $manifest['files'][2]['sha256']);
        $checksums = (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'checksums.sha256');
        $this->assertStringContainsString(hash_file('sha256', $directory.DIRECTORY_SEPARATOR.'manifest.json').'  manifest.json', $checksums);
        $this->assertStringNotContainsString('secret-guest@example.com', $blob);
        $this->assertStringNotContainsString('travel alpha 123456', $blob);
        $this->assertStringNotContainsString('Travel Alpha', $blob);
        $this->assertStringContainsString('travel alpha [number]', $blob);

        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $second]));
        $this->assertSame(
            (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'groups.csv'),
            (string) file_get_contents($second.DIRECTORY_SEPARATOR.'groups.csv')
        );
        $this->assertSame(
            (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'candidates.csv'),
            (string) file_get_contents($second.DIRECTORY_SEPARATOR.'candidates.csv')
        );
    }

    public function test_paths_existing_output_and_failed_writes_leave_no_partial_package(): void
    {
        $this->population();
        $directory = $this->emptyDirectory();
        $marker = $directory.DIRECTORY_SEPARATOR.'keep.txt';
        file_put_contents($marker, 'keep');
        $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $directory]));
        $this->assertStringContainsString('not empty', Artisan::output());
        $this->assertSame('keep', (string) file_get_contents($marker));
        $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'manifest.json');

        $inside = storage_path('app/v1-batch41a-refused');
        if (! is_dir($inside)) {
            mkdir($inside);
        }
        $this->directories[] = $inside;
        $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $inside]));
        $this->assertStringContainsString('outside the repository', Artisan::output());
        $this->assertFileDoesNotExist($inside.DIRECTORY_SEPARATOR.'manifest.json');

        $public = public_path('v1-batch41a-refused');
        if (! is_dir($public)) {
            mkdir($public);
        }
        $this->directories[] = $public;
        $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $public]));
        $this->assertStringContainsString('public document root', Artisan::output());
        $this->assertFileDoesNotExist($public.DIRECTORY_SEPARATOR.'groups.csv');

        $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a'));
        $this->assertStringContainsString('Pass --out', Artisan::output());

        $failed = $this->emptyDirectory();
        $preparer = new class(app(HistoricalAttributionBatch4Diagnostics::class)) extends HistoricalAttributionBatch41aPreparer
        {
            protected function writePackage(string $directory, array &$package, array &$created): void
            {
                file_put_contents($directory.DIRECTORY_SEPARATOR.'keep.txt', 'keep');
                $path = $directory.DIRECTORY_SEPARATOR.'groups.csv';
                $handle = fopen($path, 'xb');
                fwrite($handle, "partial\n");
                fclose($handle);
                $created[] = $path;
                throw new RuntimeException('forced failure');
            }
        };
        try {
            $preparer->prepare($failed);
            $this->fail('A forced write failure should not leave a package.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No candidate files were left', $e->getMessage());
        }
        $this->assertFileDoesNotExist($failed.DIRECTORY_SEPARATOR.'groups.csv');
        $this->assertFileDoesNotExist($failed.DIRECTORY_SEPARATOR.'manifest.json');
        $this->assertSame('keep', (string) file_get_contents($failed.DIRECTORY_SEPARATOR.'keep.txt'));
    }

    public function test_formula_text_is_marked_for_spreadsheets_without_changing_the_group_key(): void
    {
        $alpha = $this->agency('=Alpha Travel 123456', 'secret-guest@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $this->reservation('=Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-02 08:00:00');
        $directory = $this->emptyDirectory();

        $this->gate->listen = true;
        $this->assertSame(0, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $directory]));
        $this->assertSame([], $this->gate->writes);

        $canonical = '=travel alpha 123456';
        $key = hash('sha256', "v1-batch41a\n".$alpha->id."\n".$canonical);
        $groups = $this->readCsv($directory, HistoricalAttributionBatch41aPreparer::FILE_GROUPS);
        $this->assertSame($key, $groups[1][0]);
        $this->assertSame("'=alpha travel [number]", $groups[1][2]);
        $this->assertSame("'=travel alpha [number]", $groups[1][3]);
        $this->assertSame($key, HistoricalAttributionBatch4Diagnostics::batch41GroupKey($alpha->id, $canonical));
        $this->assertStringNotContainsString('secret-guest@example.com', $this->packageText($directory));
        $this->assertDoesNotMatchRegularExpression('/(?<![\'"])=(?:alpha|travel)/', (string) file_get_contents($directory.DIRECTORY_SEPARATOR.'groups.csv'));
    }

    public function test_symlinks_and_parent_segments_cannot_enter_the_repository(): void
    {
        $this->population();
        $storage = storage_path('app');
        $traversal = $storage.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'app';
        $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $traversal]));
        $this->assertStringContainsString('outside the repository', Artisan::output());
        $this->assertFileDoesNotExist($storage.DIRECTORY_SEPARATOR.'groups.csv');

        $link = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v1-batch41a-link-'.uniqid('', true);
        $linked = @symlink(base_path(), $link);
        if ($linked === false && PHP_OS_FAMILY === 'Windows') {
            exec('cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg(base_path()), $output, $code);
            $linked = $code === 0;
        }
        try {
            $this->assertTrue($linked);
            $this->assertSame(1, Artisan::call('reservations:prepare-v1-batch41a', ['--out' => $link]));
            $this->assertStringContainsString('outside the repository', Artisan::output());
            $this->assertFileDoesNotExist(base_path('groups.csv'));
            $this->assertFileDoesNotExist(base_path('manifest.json'));
        } finally {
            if (is_link($link)) {
                unlink($link);
            } elseif (is_dir($link)) {
                rmdir($link);
            }
        }
    }

    public function test_missing_audit_table_fails_without_migrating_or_writing_a_package(): void
    {
        Schema::drop('reservation_attributions');
        $directory = $this->emptyDirectory();

        try {
            $this->artisan('reservations:prepare-v1-batch41a', ['--out' => $directory])
                ->expectsOutputToContain('does not migrate')
                ->assertFailed();
            $this->assertFalse(Schema::hasTable('reservation_attributions'));
            $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'manifest.json');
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
     * @return array<string, mixed>
     */
    private function population(): array
    {
        $alpha = $this->agency('Alpha Travel 123456', 'secret-guest@example.com');
        $gamma = $this->agency('Gamma Travel', 'gamma@example.com');
        $other = $this->agency('Other Cars', 'other-cars@example.com');
        $this->vehicle($alpha->id, 'PG1');
        $this->vehicle($alpha->id, 'ZZ1');
        $this->vehicle($other->id, 'ZZ1');
        $this->vehicle($gamma->id, 'PG2');
        $gammaVehicle = $this->vehicle($gamma->id, 'PG3');

        $inc = $this->reservation('Travel Alpha Inc 123456', 'secret-guest@example.com', 'ZZ8', '2026-02-01 09:00:00');
        $exclusive = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-01-01 08:00:00');
        $plain = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ9', '2026-04-15 18:00:00');
        $warnedExclusive = $this->reservation('Alpha Travel Ltd 123456', 'secret-guest@example.com', 'PG1', '2026-03-01 09:00:00');
        $warnedShared = $this->reservation('Alpha Travel Ltd 123456', 'secret-guest@example.com', 'ZZ1', '2026-03-02 09:00:00');
        $missingPlate = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', '', '2026-03-03 09:00:00');
        $differentUser = $this->reservation('Travel Gamma', 'secret-guest@example.com', 'PG2', '2026-03-04 09:00:00');
        $vehicleConflict = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'ZZ2', '2026-03-05 09:00:00', null, 'paid', $gammaVehicle->id);
        $otherEmail = $this->reservation('Travel Alpha 123456', 'guest@example.com', 'PG1', '2026-03-06 09:00:00');
        $exactName = $this->reservation('Alpha Travel 123456', 'secret-guest@example.com', 'PG1', '2026-03-07 09:00:00');
        $attributed = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-03-08 09:00:00', $alpha->id);
        $audited = $this->reservation('Other Desk', 'anchor@example.com', 'KO9', '2026-03-09 09:00:00');
        DB::table('reservation_attributions')->insert($this->auditRow($audited->id, $alpha->id, HistoricalAttributionBatchWriter::EVIDENCE, $audited->id));
        $boundary = $this->reservation('Travel Alpha 123456', 'secret-guest@example.com', 'PG1', '2026-06-18 00:00:00');

        return compact(
            'alpha',
            'inc',
            'exclusive',
            'plain',
            'warnedExclusive',
            'warnedShared',
            'missingPlate',
            'differentUser',
            'vehicleConflict',
            'otherEmail',
            'exactName',
            'attributed',
            'audited',
            'boundary'
        );
    }

    private function emptyDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v1-batch41a-'.uniqid('', true);
        mkdir($directory);
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * @return list<list<string|null>>
     */
    private function readCsv(string $directory, string $name): array
    {
        $handle = fopen($directory.DIRECTORY_SEPARATOR.$name, 'rb');
        $this->assertNotFalse($handle);
        $rows = [];
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $directory, string $name): array
    {
        $decoded = json_decode((string) file_get_contents($directory.DIRECTORY_SEPARATOR.$name), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function packageText(string $directory): string
    {
        $text = '';
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $text .= (string) file_get_contents($directory.DIRECTORY_SEPARATOR.$entry);
        }

        return $text;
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
