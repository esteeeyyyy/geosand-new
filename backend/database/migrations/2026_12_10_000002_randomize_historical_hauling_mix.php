<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! $this->hasGeneratedHistory()) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE hauling_records
            SET
                material_type = ELT(
                    1 + MOD(CRC32(CONCAT('material:', tracking_code)), 14),
                    'Sand', 'Sand', 'Sand',
                    'Coarse Sand', 'Coarse Sand',
                    'Fine Sand', 'Fine Sand',
                    'River Sand',
                    'Gravel', 'Gravel',
                    'Crushed Rock', 'Crushed Rock',
                    'Boulders',
                    'Base Coarse'
                ),
                volume_cubic_meters = ROUND(
                    GREATEST(
                        3,
                        LEAST(
                            30,
                            volume_cubic_meters
                                * (0.75 + MOD(CRC32(CONCAT('month-volume:', SUBSTRING(tracking_code, 9, 6))), 51) / 100)
                                * (0.85 + MOD(CRC32(CONCAT('record-volume:', tracking_code)), 31) / 100)
                        )
                    ) * 2
                ) / 2,
                updated_at = CURRENT_TIMESTAMP
            WHERE tracking_code LIKE 'GS-HIST-%'
              AND hauled_at >= '2025-02-01 00:00:00'
              AND hauled_at < '2026-12-01 00:00:00'
            SQL);
    }

    public function down(): void
    {
        if (! $this->hasGeneratedHistory()) {
            return;
        }

        DB::statement(<<<'SQL'
            UPDATE hauling_records AS generated
            INNER JOIN hauling_records AS source
                ON source.id = CAST(RIGHT(generated.tracking_code, 6) AS UNSIGNED)
            SET
                generated.material_type = source.material_type,
                generated.volume_cubic_meters = source.volume_cubic_meters,
                generated.updated_at = generated.hauled_at
            WHERE generated.tracking_code LIKE 'GS-HIST-%'
              AND generated.hauled_at >= '2025-02-01 00:00:00'
              AND generated.hauled_at < '2026-12-01 00:00:00'
            SQL);
    }

    private function hasGeneratedHistory(): bool
    {
        return DB::table('hauling_records')
            ->where('tracking_code', 'like', 'GS-HIST-%')
            ->where('hauled_at', '>=', '2025-02-01 00:00:00')
            ->where('hauled_at', '<', '2026-12-01 00:00:00')
            ->exists();
    }
};
