<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $hasQuarries = DB::table('quarries')->exists();
        $hasPermits = DB::table('quarry_permits')->exists();
        if (! $hasQuarries || ! $hasPermits) {
            return;
        }

        $poolsByDate = [];
        DB::table('hauling_records')
            ->where('tracking_code', 'like', 'GS-HIST-%')
            ->orderBy('id')
            ->chunkById(500, function ($records) use (&$poolsByDate): void {
                foreach ($records as $record) {
                    $date = substr((string) $record->hauled_at, 0, 10);
                    $poolsByDate[$date] ??= DB::table('quarries')
                        ->join('quarry_permits', 'quarry_permits.quarry_id', '=', 'quarries.id')
                        ->join('users', function ($join): void {
                            $join->on('users.quarry_id', '=', 'quarries.id')
                                ->where('users.role', '=', 'quarry_operator')
                                ->where('users.is_active', '=', true);
                        })
                        ->whereIn('quarries.status', ['active', 'pending'])
                        ->whereDate('quarry_permits.issued_at', '<=', $date)
                        ->whereDate('quarry_permits.expires_at', '>=', $date)
                        ->orderBy('quarries.id')
                        ->orderBy('quarry_permits.id')
                        ->orderBy('users.id')
                        ->get([
                            'quarries.id as quarry_id',
                            'quarries.address',
                            'quarry_permits.id as permit_id',
                            'users.id as operator_id',
                        ]);

                    $pool = $poolsByDate[$date];
                    if ($pool->isEmpty()) {
                        continue;
                    }

                    $hash = (int) sprintf('%u', crc32('permittee:'.$record->tracking_code));
                    $selected = $pool[$hash % $pool->count()];
                    DB::table('hauling_records')->where('id', $record->id)->update([
                        'quarry_id' => $selected->quarry_id,
                        'permit_id' => $selected->permit_id,
                        'operator_id' => $selected->operator_id,
                        'source' => $selected->address,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Original permittee assignments cannot be reconstructed from the generated rows.
    }
};
