<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permittees = DB::table('quarries')
            ->where('status', '=', 'active')
            ->where('name', '<>', 'Demo Permittee')
            ->orderBy('id')
            ->get(['id', 'address']);

        if ($permittees->isEmpty()) {
            return;
        }

        $permitIdsByQuarryAndDate = [];
        DB::table('hauling_records')
            ->where('tracking_code', 'like', 'GS-HIST-%')
            ->orderBy('id')
            ->chunkById(500, function ($records) use ($permittees, &$permitIdsByQuarryAndDate): void {
                foreach ($records as $record) {
                    $hash = (int) sprintf('%u', crc32('permittee:'.$record->tracking_code));
                    $selected = $permittees[$hash % $permittees->count()];
                    $date = substr((string) $record->hauled_at, 0, 10);
                    $permitKey = $date.':'.$selected->id;
                    $permitId = $permitIdsByQuarryAndDate[$permitKey] ??= DB::table('quarry_permits')
                        ->where('quarry_id', $selected->id)
                        ->whereDate('issued_at', '<=', $date)
                        ->whereDate('expires_at', '>=', $date)
                        ->orderByDesc('issued_at')
                        ->value('id');

                    DB::table('hauling_records')->where('id', $record->id)->update([
                        'quarry_id' => $selected->id,
                        'permit_id' => $permitId,
                        'source' => $selected->address,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Synthetic historical assignments cannot be reconstructed after redistribution.
    }
};
