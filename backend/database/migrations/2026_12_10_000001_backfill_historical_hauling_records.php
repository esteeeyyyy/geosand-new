<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $hasTemplateRecords = DB::table('hauling_records as hauling')
            ->join('checkpoint_verifications as verification', 'verification.hauling_record_id', '=', 'hauling.id')
            ->where('hauling.status', 'verified')
            ->where('verification.status', 'verified')
            ->where('hauling.hauled_at', '>=', '2025-01-01 00:00:00')
            ->where('hauling.hauled_at', '<', '2025-02-01 00:00:00')
            ->where('hauling.tracking_code', 'not like', 'GS-HIST-%')
            ->exists();

        if (! $hasTemplateRecords) {
            return;
        }

        $exitCode = Artisan::call('geosand:backfill-hauling-history', [
            '--from' => '2025-02',
            '--to' => '2026-11',
            '--template' => '2025-01',
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException(
                'Historical hauling backfill failed: '.trim(Artisan::output()),
            );
        }
    }

    public function down(): void
    {
        DB::table('hauling_records')
            ->where('tracking_code', 'like', 'GS-HIST-%')
            ->where('hauled_at', '>=', '2025-02-01 00:00:00')
            ->where('hauled_at', '<', '2026-12-01 00:00:00')
            ->delete();
    }
};
