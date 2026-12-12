<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function indexExists(string $table, string $indexName): bool
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list('{$table}')");
            return collect($indexes)->contains(fn($idx) => ($idx->name ?? null) === $indexName);
        }

        $indexes = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
        return count($indexes) > 0;
    }

    public function up(): void
    {
        if (!$this->indexExists('absensis', 'absensis_user_id_tanggal_index')) {
            Schema::table('absensis', function (Blueprint $table) {
                // Tambah index biasa lebih dulu agar FK user_id tetap punya index pendukung di MySQL sebelum drop unique lama
                $table->index(['user_id', 'tanggal'], 'absensis_user_id_tanggal_index');
            });
        }

        Schema::table('absensis', function (Blueprint $table) {
            if ($this->indexExists('absensis', 'absensis_user_id_tanggal_unique')) {
                $table->dropUnique('absensis_user_id_tanggal_unique');
            }
            if (!$this->indexExists('absensis', 'absensis_user_tanggal_shift_unique')) {
                $table->unique(['user_id', 'tanggal', 'shift_id'], 'absensis_user_tanggal_shift_unique');
            }
        });
    }

    public function down(): void
    {
        Schema::table('absensis', function (Blueprint $table) {
            if ($this->indexExists('absensis', 'absensis_user_tanggal_shift_unique')) {
                $table->dropUnique('absensis_user_tanggal_shift_unique');
            }
            if (!$this->indexExists('absensis', 'absensis_user_id_tanggal_unique')) {
                $table->unique(['user_id', 'tanggal'], 'absensis_user_id_tanggal_unique');
            }
        });

        if ($this->indexExists('absensis', 'absensis_user_id_tanggal_index')) {
            Schema::table('absensis', function (Blueprint $table) {
                $table->dropIndex('absensis_user_id_tanggal_index');
            });
        }
    }
};
