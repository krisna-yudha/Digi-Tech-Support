<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'finger_id') || !Schema::hasColumn('users', 'team_leader')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'finger_id')) {
                    $table->string('finger_id', 50)->nullable()->after('join_date');
                }
                if (!Schema::hasColumn('users', 'team_leader')) {
                    $table->string('team_leader', 255)->nullable()->after('finger_id');
                }
            });
        }

        if (!Schema::hasColumn('cuti_kuotas', 'finger_id') || !Schema::hasColumn('cuti_kuotas', 'team_leader')) {
            Schema::table('cuti_kuotas', function (Blueprint $table) {
                if (!Schema::hasColumn('cuti_kuotas', 'finger_id')) {
                    $table->string('finger_id', 50)->nullable()->after('layanan');
                }
                if (!Schema::hasColumn('cuti_kuotas', 'team_leader')) {
                    $table->string('team_leader', 255)->nullable()->after('finger_id');
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('cuti_kuotas', function (Blueprint $table) {
            if (Schema::hasColumn('cuti_kuotas', 'team_leader')) {
                $table->dropColumn('team_leader');
            }
            if (Schema::hasColumn('cuti_kuotas', 'finger_id')) {
                $table->dropColumn('finger_id');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'team_leader')) {
                $table->dropColumn('team_leader');
            }
            if (Schema::hasColumn('users', 'finger_id')) {
                $table->dropColumn('finger_id');
            }
        });
    }
};
