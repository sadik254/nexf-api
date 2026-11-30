<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL enforces the original enum. SQLite's test schema is rebuilt
        // from the create migration above and needs no ALTER TABLE.
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE admins MODIFY role ENUM('super_admin', 'admin', 'staff', 'moderator', 'editor') NOT NULL DEFAULT 'moderator'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('admins')->where('role', 'staff')->update(['role' => 'admin']);
            DB::statement("ALTER TABLE admins MODIFY role ENUM('super_admin', 'admin', 'moderator', 'editor') NOT NULL DEFAULT 'moderator'");
        }
    }
};
