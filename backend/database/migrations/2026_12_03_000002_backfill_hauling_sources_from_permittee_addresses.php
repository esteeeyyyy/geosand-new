<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hauling_records', function (Blueprint $table) {
            $table->string('source', 500)->nullable()->change();
        });

        $addresses = DB::table('quarries')->pluck('address', 'id');

        DB::table('hauling_records')
            ->orderBy('id')
            ->chunkById(500, function ($records) use ($addresses) {
                foreach ($records as $record) {
                    DB::table('hauling_records')
                        ->where('id', $record->id)
                        ->update(['source' => $addresses->get($record->quarry_id)]);
                }
            });
    }

    public function down(): void
    {
        // Historical source values cannot be reconstructed safely.
    }
};
