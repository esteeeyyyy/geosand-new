<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hauling_records', 'driver_name')) {
            return;
        }

        DB::table('hauling_records')
            ->where(function ($query) {
                $query->whereNull('hauler_operator_name')
                    ->orWhere('hauler_operator_name', '');
            })
            ->whereNotNull('driver_name')
            ->where('driver_name', '<>', '')
            ->update(['hauler_operator_name' => DB::raw('driver_name')]);
    }

    public function down(): void
    {
        // Legacy driver names cannot be distinguished safely after backfilling.
    }
};
