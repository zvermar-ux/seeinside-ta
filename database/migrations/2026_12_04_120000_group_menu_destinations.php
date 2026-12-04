<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Destinations / places always shown under a group in the website menu (also when they have no offers yet) */
    public function up(): void
    {
        if (! Schema::hasColumn('groups', 'menu_destination_ids')) {
            Schema::table('groups', function (Blueprint $table) {
                $table->json('menu_destination_ids')->nullable()->after('parent_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('groups', 'menu_destination_ids')) {
            Schema::table('groups', fn (Blueprint $table) => $table->dropColumn('menu_destination_ids'));
        }
    }
};
