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

        if (! DB::table('users')->where('registration_number', 'like', 'ME-%')->exists()) {
            return;
        }

        $hasExistingDg = DB::table('users')->where('registration_number', 'like', 'DG-%')->exists();
        $driver = DB::getDriverName();

        if (! $hasExistingDg) {
            if ($driver === 'sqlite') {
                DB::statement("UPDATE users SET registration_number = 'DG-' || SUBSTR(registration_number, 4) WHERE registration_number LIKE 'ME-%'");
            } else {
                DB::statement("UPDATE users SET registration_number = CONCAT('DG-', SUBSTRING(registration_number, 4)) WHERE registration_number LIKE 'ME-%'");
            }
            return;
        }

        DB::table('users')
            ->where('registration_number', 'like', 'ME-%')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $candidate = 'DG-' . substr((string) $row->registration_number, 3);
                    if (DB::table('users')->where('registration_number', $candidate)->exists()) {
                        $candidate = \App\Models\User::generateUniqueRegistrationNumber();
                    }
                    DB::table('users')->where('id', $row->id)->update(['registration_number' => $candidate]);
                }
            });
    }

    public function down(): void
    {
        // One-way brand prefix update; keep DG-* numbers intact on rollback.
    }
};
