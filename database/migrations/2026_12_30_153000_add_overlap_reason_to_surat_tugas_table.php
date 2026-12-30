<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('surat_tugas', function (Blueprint $table) {
            if (! Schema::hasColumn('surat_tugas', 'overlap_reason')) {
                $table->text('overlap_reason')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('surat_tugas', function (Blueprint $table) {
            if (Schema::hasColumn('surat_tugas', 'overlap_reason')) {
                $table->dropColumn('overlap_reason');
            }
        });
    }
};
