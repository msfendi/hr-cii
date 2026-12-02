<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cuti bersaldo untuk karyawan expat.
     *
     * `uses_balance` menggantikan hardcode `code = 'tahunan'` di
     * LeaveTypes::usesBalance(), supaya tipe bersaldo kedua bisa ditambah tanpa
     * mengubah belasan pemakai (validasi, potong saldo saat approve, admin
     * saldo, blok saldo di pesan WhatsApp).
     *
     * `employee_scope` menentukan siapa yang boleh melihat & memakai tipe:
     *   all       = semua karyawan
     *   expat     = hanya BIODATA.IS_EXPAT = '1'
     *   non_expat = hanya BIODATA.IS_EXPAT != '1'
     *
     * Cuti Tahunan jadi `non_expat` (expats memakai Cuti Khusus Expat), dan
     * tipe baru `expat` bersaldo seperti Cuti Tahunan.
     *
     * Catatan: `default_days` disimpan sebagai nvarchar di tabel ini, jadi
     * nilainya ditulis sebagai string.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('leave_types', 'uses_balance')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->boolean('uses_balance')->default(false);
            });
        }

        if (!Schema::hasColumn('leave_types', 'employee_scope')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->string('employee_scope', 16)->default('all');
            });
        }

        // Cuti Tahunan: bersaldo, hanya non-expat.
        DB::table('leave_types')
            ->where('code', 'tahunan')
            ->update(['uses_balance' => 1, 'employee_scope' => 'non_expat']);

        // Tipe baru: Cuti Khusus Expat — bersaldo, hanya expat, hari kerja.
        if (!DB::table('leave_types')->where('code', 'expat')->exists()) {
            DB::table('leave_types')->insert([
                'name'                => 'Cuti Khusus Expat',
                'code'                => 'expat',
                'default_days'        => '1',
                'is_active'           => 1,
                'gender_type'         => 'A',
                'count_calendar_days' => 0,
                'uses_balance'        => 1,
                'employee_scope'      => 'expat',
                'created_at'          => now(),
                'updated_at'          => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('leave_types')->where('code', 'expat')->delete();

        DB::table('leave_types')
            ->where('code', 'tahunan')
            ->update(['employee_scope' => 'all']);

        if (Schema::hasColumn('leave_types', 'employee_scope')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->dropColumn('employee_scope');
            });
        }

        if (Schema::hasColumn('leave_types', 'uses_balance')) {
            Schema::table('leave_types', function (Blueprint $table) {
                $table->dropColumn('uses_balance');
            });
        }
    }
};
