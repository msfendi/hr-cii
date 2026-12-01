<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jangka waktu cuti berbasis bulan.
     *
     * Selama ini jatah cuti melahirkan & keguguran disimpan sebagai jumlah hari
     * (`default_days` = 90 / 45). Itu tidak bisa benar: "3 bulan" berjalan
     * 89-92 hari tergantung bulan yang dilalui (Februari 28 hari).
     *
     * Kolom baru menyimpan jangka waktu sebagai bulan + sisa hari, dan tanggal
     * selesai dihitung dari tanggal mulai (lihat LeaveTypes::expectedEndDate()).
     * `default_days` TIDAK diubah supaya laporan lama tetap membaca angka yang
     * sama; ia hanya berhenti dipakai sebagai batas untuk jenis cuti ini.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('leave_types', 'duration_months')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->unsignedTinyInteger('duration_months')->nullable();
                $table->unsignedTinyInteger('duration_extra_days')->nullable();
            });
        }

        // Cuti Melahirkan = 3 bulan.
        DB::table('leave_types')
            ->where('code', 'melahirkan')
            ->update(['duration_months' => 3, 'duration_extra_days' => 0]);

        // Cuti Keguguran = 1 bulan 15 hari.
        DB::table('leave_types')
            ->where('code', 'keguguran')
            ->update(['duration_months' => 1, 'duration_extra_days' => 15]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('leave_types', 'duration_months')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->dropColumn(['duration_months', 'duration_extra_days']);
            });
        }
    }
};
