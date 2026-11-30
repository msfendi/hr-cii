<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom mutasi CABANG pada riwayat mutasi karyawan.
 *
 * Tabel employee_mutations semula hanya mencatat mutasi departemen
 * (from_dept / to_dept). Formulir Manage Karyawan juga mencatat mutasi cabang,
 * jadi riwayatnya perlu menyimpan cabang asal dan cabang tujuan.
 *
 * Kolom lama tidak diubah dan baris lama tidak disentuh: kolom baru nullable,
 * sehingga baris mutasi departemen yang sudah ada tetap sah (kolom cabangnya
 * berisi NULL).
 *
 * Migrasi idempoten: tiap kolom diperiksa dulu, jadi aman dijalankan dua kali.
 */
return new class extends Migration
{
    private array $kolom = [
        'from_company_id' => 'Cabang asal (NULL bila penempatan awal)',
        'to_company_id'   => 'Cabang tujuan mutasi',
        'jenis'           => 'Jenis mutasi: dept / company',
        'reason'          => 'Alasan mutasi',
        'created_by'      => 'Pembuat catatan',
    ];

    public function up(): void
    {
        if (!Schema::hasTable('employee_mutations')) {
            return;
        }

        Schema::table('employee_mutations', function (Blueprint $table) {
            foreach ($this->kolom as $nama => $komentar) {
                if (Schema::hasColumn('employee_mutations', $nama)) {
                    continue;
                }

                if ($nama === 'jenis') {
                    $table->string('jenis', 20)->nullable()->comment($komentar);
                } elseif ($nama === 'created_by') {
                    $table->string('created_by', 100)->nullable()->comment($komentar);
                } elseif ($nama === 'reason') {
                    $table->string('reason', 255)->nullable()->comment($komentar);
                } else {
                    $table->unsignedBigInteger($nama)->nullable()->comment($komentar);
                }
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('employee_mutations')) {
            return;
        }

        Schema::table('employee_mutations', function (Blueprint $table) {
            foreach (array_keys($this->kolom) as $nama) {
                if (Schema::hasColumn('employee_mutations', $nama)) {
                    $table->dropColumn($nama);
                }
            }
        });
    }
};
