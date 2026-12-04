<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An apartment can be shown in more groups (e.g. Зима 26/27 and Wellness & Spa) */
    public function up(): void
    {
        if (! Schema::hasColumn('accommodations', 'extra_group_ids')) {
            Schema::table('accommodations', function (Blueprint $table) {
                $table->json('extra_group_ids')->nullable()->after('group_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('accommodations', 'extra_group_ids')) {
            Schema::table('accommodations', fn (Blueprint $table) => $table->dropColumn('extra_group_ids'));
        }
    }
};
