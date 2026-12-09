<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cuti_requests', function (Blueprint $table) {
            $table->boolean('company_approved')->default(false)->after('status')->index();
            $table->timestamp('company_approved_at')->nullable()->after('company_approved');
            $table->foreignId('company_approved_by')->nullable()->after('company_approved_at')->constrained('users')->nullOnDelete();
            $table->text('company_notes')->nullable()->after('company_approved_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('cuti_requests', function (Blueprint $table) {
            $table->dropForeign(['company_approved_by']);
            $table->dropColumn(['company_approved', 'company_approved_at', 'company_approved_by', 'company_notes']);
        });
    }
};
