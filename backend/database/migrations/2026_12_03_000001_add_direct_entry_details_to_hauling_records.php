<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hauling_records', function (Blueprint $table) {
            // Nullable at the schema level so historical and operator-submitted
            // records remain valid. Direct checkpoint entries require all three.
            $table->string('source')->nullable()->after('destination');
            $table->string('hauler_operator_name')->nullable()->after('source');
            $table->string('delivery_receipt_number', 100)->nullable()->after('hauler_operator_name');
        });
    }

    public function down(): void
    {
        Schema::table('hauling_records', function (Blueprint $table) {
            $table->dropColumn([
                'source',
                'hauler_operator_name',
                'delivery_receipt_number',
            ]);
        });
    }
};
