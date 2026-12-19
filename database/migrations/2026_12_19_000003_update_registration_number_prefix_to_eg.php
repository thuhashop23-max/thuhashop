<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'registration_number')) {
            return;
        }

        $hasLegacyPrefix = DB::table('users')
            ->where(function ($q) {
                $q->where('registration_number', 'like', 'DG-%')
                    ->orWhere('registration_number', 'like', 'ME-%');
            })
            ->exists();

        if (! $hasLegacyPrefix) {
            return;
        }

        $hasExistingEg = DB::table('users')->where('registration_number', 'like', 'EG-%')->exists();
        $driver = DB::getDriverName();

        if (! $hasExistingEg) {
            if ($driver === 'sqlite') {
                DB::statement("UPDATE users SET registration_number = 'EG-' || SUBSTR(registration_number, 4) WHERE registration_number LIKE 'DG-%' OR registration_number LIKE 'ME-%'");
            } else {
                DB::statement("UPDATE users SET registration_number = CONCAT('EG-', SUBSTRING(registration_number, 4)) WHERE registration_number LIKE 'DG-%' OR registration_number LIKE 'ME-%'");
            }
            return;
        }

        DB::table('users')
            ->where(function ($q) {
                $q->where('registration_number', 'like', 'DG-%')
                    ->orWhere('registration_number', 'like', 'ME-%');
            })
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $candidate = 'EG-' . substr((string) $row->registration_number, 3);
                    if (DB::table('users')->where('registration_number', $candidate)->exists()) {
                        $candidate = \App\Models\User::generateUniqueRegistrationNumber();
                    }
                    DB::table('users')->where('id', $row->id)->update(['registration_number' => $candidate]);
                }
            });
    }

    public function down(): void
    {
        // One-way brand prefix update; keep EG-* numbers intact on rollback.
    }
};
