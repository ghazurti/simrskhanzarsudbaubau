<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `izins` MODIFY `jenis` ENUM('izin', 'sakit', 'cuti', 'perjalanan_dinas') NOT NULL");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("UPDATE `izins` SET `jenis` = 'izin' WHERE `jenis` = 'perjalanan_dinas'");
            DB::statement("ALTER TABLE `izins` MODIFY `jenis` ENUM('izin', 'sakit', 'cuti') NOT NULL");
        }
    }
};
