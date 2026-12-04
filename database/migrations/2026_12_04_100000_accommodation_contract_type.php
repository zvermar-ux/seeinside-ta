<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Apartments rented by the agency (own / under contract, fixed allotment) or only on request */
    public function up(): void
    {
        if (! Schema::hasColumn('accommodations', 'contract_type')) {
            Schema::table('accommodations', function (Blueprint $table) {
                $table->string('contract_type', 20)->default('fixed')->after('type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('accommodations', 'contract_type')) {
            Schema::table('accommodations', fn (Blueprint $table) => $table->dropColumn('contract_type'));
        }
    }
};
