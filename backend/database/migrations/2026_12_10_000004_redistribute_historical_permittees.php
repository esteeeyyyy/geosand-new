<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('quarries')->exists()) {
            return;
        }

        $permittees = DB::table('quarries')
            ->join('users', function ($join): void {
                $join->on('users.quarry_id', '=', 'quarries.id')
                    ->where('users.role', '=', 'quarry_operator')
                    ->where('users.is_active', '=', true);
            })
            ->where('quarries.status', '=', 'active')
            ->orderBy('quarries.id')
            ->orderBy('users.id')
            ->get([
                'quarries.id as quarry_id',
                'quarries.address',
                'users.id as operator_id',
            ]);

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
                    $permitKey = $date.':'.$selected->quarry_id;
                    $permitId = $permitIdsByQuarryAndDate[$permitKey] ??= DB::table('quarry_permits')
                        ->where('quarry_id', $selected->quarry_id)
                        ->whereDate('issued_at', '<=', $date)
                        ->whereDate('expires_at', '>=', $date)
                        ->orderByDesc('issued_at')
                        ->value('id');

                    DB::table('hauling_records')->where('id', $record->id)->update([
                        'quarry_id' => $selected->quarry_id,
                        'permit_id' => $permitId,
                        'operator_id' => $selected->operator_id,
                        'source' => $selected->address,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Original permittee assignments cannot be reconstructed from generated records.
    }
};
