<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A term / departure without the global discount (early booking, first / last minute of the offer) */
    public function up(): void
    {
        foreach (['stay_terms', 'tour_departures'] as $t) {
            if (Schema::hasTable($t) && ! Schema::hasColumn($t, 'no_discount')) {
                Schema::table($t, fn (Blueprint $table) => $table->boolean('no_discount')->default(false));
            }
        }
    }

    public function down(): void
    {
        foreach (['stay_terms', 'tour_departures'] as $t) {
            if (Schema::hasColumn($t, 'no_discount')) {
                Schema::table($t, fn (Blueprint $table) => $table->dropColumn('no_discount'));
            }
        }
    }
};
