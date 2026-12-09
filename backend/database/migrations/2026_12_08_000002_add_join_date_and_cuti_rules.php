<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'join_date')) {
            Schema::table('users', function (Blueprint $table) {
                $table->date('join_date')->nullable()->after('jabatan');
            });
        }

        if (!Schema::hasColumn('cuti_kuotas', 'join_date')) {
            Schema::table('cuti_kuotas', function (Blueprint $table) {
                $table->date('join_date')->nullable()->after('layanan');
            });
        }

        $defaults = [
            'cuti_annual_quota'               => '12',
            'cuti_min_tenure_enabled'         => 'true',
            'cuti_min_tenure_months'          => '12',
            'cuti_null_join_date_eligible'    => 'true',
            'cuti_allow_req_off_below_tenure' => 'true',
        ];

        foreach ($defaults as $key => $val) {
            Setting::firstOrCreate(['key' => $key], ['value' => $val]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cuti_kuotas', 'join_date')) {
            Schema::table('cuti_kuotas', function (Blueprint $table) {
                $table->dropColumn('join_date');
            });
        }

        if (Schema::hasColumn('users', 'join_date')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('join_date');
            });
        }
    }
};
