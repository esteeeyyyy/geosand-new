<?php

namespace Tests\Feature;

use App\Models\Checkpoint;
use App\Models\HaulingRecord;
use App\Models\Quarry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CheckpointVerificationDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_current_date_is_stored_for_pending_verification(): void
    {
        Carbon::setTestNow('2026-11-15 14:30:00');
        [$officer, $operator, $quarry, $checkpoint] = $this->records();
        $haulingRecord = HaulingRecord::create([
            'tracking_code' => 'GS-PENDING-DATE',
            'quarry_id' => $quarry->id,
            'operator_id' => $operator->id,
            'truck_plate_number' => 'ABC-1234',
            'volume_cubic_meters' => 10,
            'material_type' => 'Fine Sand',
            'destination' => 'Test Site',
            'status' => 'pending',
            'hauled_at' => '2026-11-01 08:00:00',
        ]);

        Sanctum::actingAs($officer);
        $this->postJson("/api/v1/checkpoint/verify/{$haulingRecord->id}", [
            'checkpoint_id' => $checkpoint->id,
            'status' => 'verified',
            'verified_at' => '2000-01-01T00:00',
        ])->assertOk();

        $this->assertDatabaseHas('checkpoint_verifications', [
            'hauling_record_id' => $haulingRecord->id,
            'verified_at' => '2026-11-15 14:30:00',
        ]);
        Carbon::setTestNow();
    }

    public function test_current_date_is_used_for_direct_entry(): void
    {
        Carbon::setTestNow('2026-11-20 09:45:00');
        [$officer, , $quarry, $checkpoint] = $this->records();

        Sanctum::actingAs($officer);
        $this->postJson('/api/v1/checkpoint/direct-verify', [
            'quarry_id' => $quarry->id,
            'truck_plate_number' => 'XYZ-9876',
            'volume_cubic_meters' => 12,
            'material_type' => 'Fine Sand',
            'hauler_operator_name' => 'Test Hauler',
            'delivery_receipt_number' => 'DR-2026-0001',
            'checkpoint_id' => $checkpoint->id,
            'status' => 'rejected',
            'remarks' => 'Test rejection',
        ])->assertCreated();

        $haulingRecord = HaulingRecord::where('truck_plate_number', 'XYZ-9876')->firstOrFail();

        $this->assertSame('2026-11-20 09:45:00', $haulingRecord->hauled_at->format('Y-m-d H:i:s'));
        $this->assertSame('GS-20261120-', substr($haulingRecord->tracking_code, 0, 12));
        $this->assertSame('Test Permittee Address', $haulingRecord->source);
        $this->assertSame('Test Hauler', $haulingRecord->hauler_operator_name);
        $this->assertSame('DR-2026-0001', $haulingRecord->delivery_receipt_number);
        $this->assertDatabaseHas('checkpoint_verifications', [
            'hauling_record_id' => $haulingRecord->id,
            'verified_at' => '2026-11-20 09:45:00',
        ]);
        Carbon::setTestNow();
    }

    public function test_direct_entry_requires_hauler_and_delivery_receipt(): void
    {
        [$officer, , $quarry, $checkpoint] = $this->records();

        Sanctum::actingAs($officer);
        $this->postJson('/api/v1/checkpoint/direct-verify', [
            'quarry_id' => $quarry->id,
            'truck_plate_number' => 'REQ-1234',
            'volume_cubic_meters' => 12,
            'material_type' => 'Fine Sand',
            'checkpoint_id' => $checkpoint->id,
            'status' => 'rejected',
            'remarks' => 'Test rejection',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'hauler_operator_name',
                'delivery_receipt_number',
            ]);
    }

    public function test_direct_entry_requires_the_permittee_to_have_an_address(): void
    {
        [$officer, , $quarry, $checkpoint] = $this->records();
        $quarry->update(['address' => null]);

        Sanctum::actingAs($officer);
        $this->postJson('/api/v1/checkpoint/direct-verify', [
            'quarry_id' => $quarry->id,
            'truck_plate_number' => 'SRC-1234',
            'volume_cubic_meters' => 12,
            'material_type' => 'Fine Sand',
            'hauler_operator_name' => 'Test Hauler',
            'delivery_receipt_number' => 'DR-2026-0002',
            'checkpoint_id' => $checkpoint->id,
            'status' => 'rejected',
            'remarks' => 'Test rejection',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('quarry_id');
    }

    public function test_existing_hauling_sources_are_backfilled_from_permittee_addresses(): void
    {
        [, $operator, $quarry] = $this->records();
        $haulingRecord = HaulingRecord::create([
            'tracking_code' => 'GS-SOURCE-BACKFILL',
            'quarry_id' => $quarry->id,
            'operator_id' => $operator->id,
            'truck_plate_number' => 'OLD-1234',
            'volume_cubic_meters' => 10,
            'material_type' => 'Fine Sand',
            'destination' => 'Old Destination',
            'source' => 'Old Source',
            'status' => 'pending',
            'hauled_at' => '2026-11-01 08:00:00',
        ]);

        $migration = require database_path('migrations/2026_12_03_000002_backfill_hauling_sources_from_permittee_addresses.php');
        $migration->up();

        $this->assertSame('Test Permittee Address', $haulingRecord->fresh()->source);
    }

    private function records(): array
    {
        $officer = User::factory()->create([
            'role' => 'checkpoint_officer',
            'is_active' => true,
        ]);
        $operator = User::factory()->create([
            'role' => 'quarry_operator',
            'is_active' => true,
        ]);
        $quarry = Quarry::create([
            'name' => 'Verification Date Quarry',
            'address' => 'Test Permittee Address',
            'latitude' => 12.7567,
            'longitude' => 121.3189,
            'status' => 'active',
            'created_by' => $officer->id,
        ]);
        $operator->update(['quarry_id' => $quarry->id]);
        $checkpoint = Checkpoint::create([
            'name' => 'Verification Date Checkpoint',
            'latitude' => 12.7567,
            'longitude' => 121.3189,
            'is_active' => true,
        ]);

        return [$officer, $operator, $quarry, $checkpoint];
    }
}
