<?php

use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        /** @var CutiRuleService $ruleService */
        $ruleService = app(CutiRuleService::class);
        $users = User::orderBy('id')->get();
        if ($users->isEmpty()) {
            return;
        }

        $reservedEmails = [];
        foreach ($users as $u) {
            $e = strtolower(trim((string) $u->email));
            if ($e !== '') {
                $reservedEmails[$e] = (int) $u->id;
            }
        }

        DB::transaction(function () use ($users, $ruleService, &$reservedEmails) {
            foreach ($users as $u) {
                if (!$ruleService->isOperationalNakerUser($u)) {
                    continue;
                }

                $currentEmail = strtolower(trim((string) $u->email));
                if (!str_ends_with($currentEmail, '@ts.internal')) {
                    continue;
                }

                $targetLocal = $ruleService->generateAccountLocalFromName($u->name);
                $currentLocal = explode('@', $currentEmail)[0];

                // Sudah persis sesuai pola nama (atau varian collision berangka `nama2`) -> biarkan
                if ($currentLocal === $targetLocal || preg_match('/^' . preg_quote($targetLocal, '/') . '\d+$/', $currentLocal)) {
                    continue;
                }

                unset($reservedEmails[$currentEmail]);
                $newEmail = $ruleService->generateUniqueEmailFromName($u->name, $reservedEmails, $u->id);

                if ($newEmail !== $currentEmail) {
                    $u->email = $newEmail;
                    $u->save();
                }
            }
        });
    }

    public function down(): void
    {
        // Penyesuaian non-destruktif; tidak ada rollback kolom skema.
    }
};
