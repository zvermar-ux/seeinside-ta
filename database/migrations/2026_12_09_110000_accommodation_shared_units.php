<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One pool of the same rooms sold as more room types (Bellagio: 15 rooms as double / triple / triple + extra bed):
     * all types together never more than the pool in a night, numbers given from one list.
     */
    public function up(): void
    {
        Schema::table('accommodations', function (Blueprint $table) {
            if (! Schema::hasColumn('accommodations', 'shared_units')) {
                $table->unsignedSmallInteger('shared_units')->nullable();
            }
            if (! Schema::hasColumn('accommodations', 'shared_unit_numbers')) {
                $table->json('shared_unit_numbers')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('accommodations', fn (Blueprint $table) => $table->dropColumn(['shared_units', 'shared_unit_numbers']));
    }
};
