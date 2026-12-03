<?php

namespace Tests\Feature;

use App\Models\LeaveBalances;
use App\Models\LeaveTypes;
use App\Services\LeaveBalanceGenerationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * generateForEmployee() harus membuat saldo NON-TAHUNAN saja.
 *
 * Cuti selain tahunan berlaku sejak karyawan bergabung (dan dipakai API mobile),
 * sedangkan Cuti Tahunan lahir dari anniversary masa kerja lewat command
 * `leave:generate-daily`. Regresi sebelumnya membuat fungsi ini justru
 * mengecualikan non-tahunan dan membuat tahunan.
 */
class LeaveBalanceNonAnnualTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'cii');
        config()->set('database.connections.cii', [
            'driver'                  => 'sqlite',
            'database'                => ':memory:',
            'prefix'                  => '',
            'foreign_key_constraints' => false,
        ]);

        DB::purge('cii');

        Schema::connection('cii')->create('leave_types', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name');
            $t->string('code');
            $t->integer('default_days')->default(0);
            $t->boolean('is_active')->default(true);
            $t->string('gender_type')->nullable();
            $t->boolean('count_calendar_days')->default(false);
            $t->integer('max_requests')->nullable();
            $t->integer('duration_months')->nullable();
            $t->integer('duration_extra_days')->nullable();
            $t->timestamps();
        });

        Schema::connection('cii')->create('leave_balances', function (Blueprint $t) {
            $t->increments('id');
            $t->string('NPK');
            $t->integer('leave_type_id');
            $t->integer('year');
            $t->integer('remained_days')->default(0);
            $t->integer('used_days')->default(0);
            $t->integer('negative_leave')->default(0);
            $t->timestamps();
        });

        Schema::connection('cii')->create('PKWT', function (Blueprint $t) {
            $t->string('NPK');
            $t->string('JK')->nullable();
            $t->string('TKK')->nullable();
            $t->date('TMK')->nullable();
        });

        $this->seedTypes();

        DB::connection('cii')->table('PKWT')->insert([
            'NPK' => 'C-90001',
            'JK'  => 'P',
            'TKK' => null,
            'TMK' => '2026-11-01', // baru sebulan
        ]);
    }

    private function seedTypes(): void
    {
        $rows = [
            ['name' => 'Cuti Tahunan', 'code' => 'tahunan', 'default_days' => 12, 'gender_type' => 'A'],
            ['name' => 'Cuti Menikah', 'code' => 'menikah', 'default_days' => 3, 'gender_type' => 'A'],
            ['name' => 'Cuti Melahirkan', 'code' => 'melahirkan', 'default_days' => 90, 'gender_type' => 'P'],
            ['name' => 'Cuti Istri Melahirkan', 'code' => 'istri_melahirkan', 'default_days' => 2, 'gender_type' => 'L'],
        ];

        foreach ($rows as $row) {
            DB::connection('cii')->table('leave_types')->insert($row + ['is_active' => true]);
        }
    }

    public function test_tidak_membuat_saldo_cuti_tahunan(): void
    {
        app(LeaveBalanceGenerationService::class)->generateForEmployee('C-90001', 'P', 2026);

        $tahunan = LeaveTypes::where('code', 'tahunan')->first();

        $this->assertSame(
            0,
            LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $tahunan->id)->count(),
            'Cuti Tahunan tidak boleh dibuat oleh generateForEmployee()'
        );
    }

    public function test_membuat_saldo_untuk_cuti_non_tahunan_yang_sesuai_gender(): void
    {
        $result = app(LeaveBalanceGenerationService::class)->generateForEmployee('C-90001', 'P', 2026);

        $menikah   = LeaveTypes::where('code', 'menikah')->first();
        $melahirkan = LeaveTypes::where('code', 'melahirkan')->first();
        $istri     = LeaveTypes::where('code', 'istri_melahirkan')->first();

        $this->assertSame(2, $result['created'], 'hanya menikah + melahirkan (P)');
        $this->assertSame(1, $result['skipped_gender'], 'cuti khusus L dilewati');

        $this->assertSame(1, LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $menikah->id)->count());
        $this->assertSame(1, LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $melahirkan->id)->count());
        $this->assertSame(0, LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $istri->id)->count());
    }

    public function test_jatah_mengikuti_default_days_dan_idempoten(): void
    {
        $service = app(LeaveBalanceGenerationService::class);
        $service->generateForEmployee('C-90001', 'P', 2026);

        $menikah = LeaveTypes::where('code', 'menikah')->first();
        $balance = LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $menikah->id)->first();

        $this->assertSame(3, (int) $balance->remained_days);

        // Dijalankan ulang tidak menggandakan baris.
        $second = $service->generateForEmployee('C-90001', 'P', 2026);

        $this->assertSame(0, $second['created']);
        $this->assertSame(
            1,
            LeaveBalances::where('NPK', 'C-90001')->where('leave_type_id', $menikah->id)->count()
        );
    }
}