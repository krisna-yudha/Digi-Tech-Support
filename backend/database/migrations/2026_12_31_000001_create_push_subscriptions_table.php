<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->string('public_key', 255);
            $table->string('auth_token', 255);
            $table->string('content_encoding', 32)->default('aes128gcm');
            $table->string('device_label', 120)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        if (Schema::hasTable('agent_aux_states') && !Schema::hasColumn('agent_aux_states', 'push_sent_json')) {
            Schema::table('agent_aux_states', function (Blueprint $table) {
                $table->longText('push_sent_json')->nullable()->after('sound_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('agent_aux_states') && Schema::hasColumn('agent_aux_states', 'push_sent_json')) {
            Schema::table('agent_aux_states', function (Blueprint $table) {
                $table->dropColumn('push_sent_json');
            });
        }

        Schema::dropIfExists('push_subscriptions');
    }
};
