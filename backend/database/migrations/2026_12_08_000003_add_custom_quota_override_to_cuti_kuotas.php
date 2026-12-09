<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuti_kuotas', function (Blueprint $table) {
            if (!Schema::hasColumn('cuti_kuotas', 'is_below_min_tenure')) {
                $table->boolean('is_below_min_tenure')->default(false)->after('join_date');
            }
            if (!Schema::hasColumn('cuti_kuotas', 'custom_hak_cuti')) {
                $table->integer('custom_hak_cuti')->nullable()->after('is_below_min_tenure');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cuti_kuotas', function (Blueprint $table) {
            if (Schema::hasColumn('cuti_kuotas', 'custom_hak_cuti')) {
                $table->dropColumn('custom_hak_cuti');
            }
            if (Schema::hasColumn('cuti_kuotas', 'is_below_min_tenure')) {
                $table->dropColumn('is_below_min_tenure');
            }
        });
    }
};
