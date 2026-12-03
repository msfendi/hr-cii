<?php

namespace App\Jobs;

use App\Models\Employee6sAssignment;
use App\Models\InsentifRoleFormula;
use App\Models\PayrollApprove;
use App\Models\PayrollComponent;
use App\Models\PayrollExport;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunDetail;
use App\Models\PayrollSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use App\Services\PayrollRoleFilterService;

class GeneratePayrollProcessV2 implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $runId;

    /**
     * NPK spesifik untuk mode "per NPK" (single employee).
     * - null  -> mode ALL (semua karyawan, dipakai untuk generate payroll
     *            sungguhan / check payroll biasa).
     * - 'xxx' -> mode PER NPK (hanya 1 karyawan, dipakai untuk live slip
     *            preview) — query dibatasi dari awal, TIDAK compute
     *            seluruh karyawan lalu difilter belakangan.
     */
    public $npk;

    /**
     * Throttle timestamp for progress updates (avoid 1 UPDATE query per
     * employee x component, which was previously hammering the DB).
     */
    private $lastProgressUpdate = 0;

    public function __construct($runId, $npk = null)
    {
        $this->runId = $runId;
        $this->npk   = $npk;
    }

    public function handle()
    {
        $this->processPayroll(false);
    }

    /**
     * @param  string|null $npk  Override NPK per-panggilan. Jika null,
     *                           pakai $this->npk dari constructor (bisa
     *                           juga null -> mode ALL).
     */
    public function simulation($npk = null)
    {
        return $this->processPayroll(true, $npk ?? $this->npk);
    }

    /**
     * Throttled wrapper around $run->update() for progress/status text.
     * Same end-result for the user (status text + progress bar), just not
     * fired on every single component x employee iteration.
     */
    private function updateProgress($run, $isCheck, $status, $progress, $minIntervalSeconds = 1)
    {
        if ($isCheck) {
            return;
        }

        $now = microtime(true);
        if (($now - $this->lastProgressUpdate) < $minIntervalSeconds) {
            return;
        }

        $run->update([
            'status'   => $status,
            'progress' => $progress,
        ]);

        $this->lastProgressUpdate = $now;
    }

    private function processPayroll($isCheck = false, $npk = null)
    {
        $payrollResults = [];
        if (!$isCheck) {
            $run = PayrollRun::findOrFail($this->runId);
            $period = PayrollPeriod::findOrFail($run->period_id);
        } else {
            $period = PayrollPeriod::findOrFail($this->runId);
        }

        //pindah ke controller copy dari sini
        $periodStart = Carbon::parse($period->start_date);
        $periodEnd   = Carbon::parse($period->end_date);
        $count_days  = Carbon::parse($periodStart)->diffInDays(Carbon::parse($periodEnd)) + 1;
        $absenceDays = 0;

        /*
        |--------------------------------------------------------------------------
        | BIODATA UNION (DITAMBAHKAN BARCODE)
        |--------------------------------------------------------------------------
        */

        if (!$isCheck) {
            $run->update([
                'status' => 'Unioning Biodata',
                'progress' => 5,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | BIODATA UNION (WAJIB 1 BARIS PER NPK)
        |--------------------------------------------------------------------------
        | Ada NPK yang punya baris di BIODATA (karyawan aktif) SEKALIGUS di
        | BIODATA_KELUAR (riwayat keluar) dengan isi kolom tidak persis sama —
        | kasus nyata: IS_EXPAT berisi '0' di BIODATA tapi NULL di
        | BIODATA_KELUAR. Karena satu kolom berbeda, DISTINCT di $employeeBase
        | tidak bisa menyatukan kedua baris dan NPK tersebut terhitung 2x.
        |
        | Perbaikan: IS_EXPAT dinormalkan (NULL -> '0') lalu diambil SATU baris
        | per NPK dengan prioritas baris BIODATA (data karyawan aktif).
        |--------------------------------------------------------------------------
        */
        $biodataRaw = DB::connection('cii')
            ->table('BIODATA')
            ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'), DB::raw("ISNULL(IS_EXPAT, '0') AS IS_EXPAT"), DB::raw('1 AS prioritas'))
            ->unionAll(
                DB::connection('cii')
                    ->table('BIODATA_KELUAR')
                    ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'), DB::raw("ISNULL(IS_EXPAT, '0') AS IS_EXPAT"), DB::raw('2 AS prioritas'))
            );

        $biodataRanked = DB::connection('cii')
            ->query()
            ->fromSub($biodataRaw, 'biodata_raw')
            ->select(
                'NPK',
                'ID_DEPT',
                'SECTION',
                'NAMA_KARYAWAN',
                'IS_STAFF',
                'BARCODE',
                'IS_EXPAT',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY NPK ORDER BY prioritas ASC) AS rn')
            );

        $biodataUnion = DB::connection('cii')
            ->query()
            ->fromSub($biodataRanked, 'biodata_ranked')
            ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', 'BARCODE', 'IS_EXPAT')
            ->where('rn', 1);

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEE BASE + SHIFT
        |--------------------------------------------------------------------------
        */

        if (!$isCheck) {
            $run->update([
                'status' => 'Getting Employee Biodata',
                'progress' => 15,
            ]);
        }

        $employeeBase = DB::connection('cii')
            ->table('PKWT as p')

            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('p.NPK', '=', 'bio.NPK');
            })
            ->leftJoin('DEPT as d', 'bio.ID_DEPT', '=', 'd.ID_DEPT')
            ->where('p.TMK', '<=', $periodEnd)
            ->where('p.TMK', '<=', $periodEnd)
            ->where(function ($q) use ($periodStart) {
                // Karyawan dianggap masih aktif di periode ini selama TKK
                // belum lewat SEBELUM periode dimulai. TKK yang jatuh SETELAH
                // periodEnd (mis. resign 1 Juli sedangkan periode payroll
                // adalah Juni) tetap harus dianggap aktif penuh di periode
                // Juni — jadi batas atas (periodEnd) TIDAK boleh dipakai
                // di sini, cukup batas bawah (periodStart).
                $q->whereNull('p.TKK')
                    ->orWhere('p.TKK', '>=', $periodStart);
            })

            ->where('p.NPK', '!=', 'C-00017')
            // ->where('p.NPK', '=', 'C-00043')

            /*
            |----------------------------------------------------------------
            | MODE PER NPK
            |----------------------------------------------------------------
            | Kalau $npk diisi (live slip preview), batasi dari root query
            | paling awal supaya seluruh subquery turunan & loop di bawah
            | hanya memproses 1 karyawan — bukan compute semua karyawan
            | dulu baru difilter belakangan (lambat).
            |----------------------------------------------------------------
            */
            ->when($npk, function ($q) use ($npk) {
                $q->where('p.NPK', $npk);
            })

            ->select(
                'p.NPK',
                'bio.NAMA_KARYAWAN',
                DB::raw("CAST(bio.BARCODE AS VARCHAR(50)) AS BARCODE"),
                'p.TMK',
                'p.TKK',
                'bio.ID_DEPT',
                'd.DEPARTEMENT',
                'bio.SECTION',
                'bio.IS_STAFF',
                'd.IS_SEWING',
                'p.KETERANGAN',
                'p.is_agreement_signed',
                'p.TANGGUNGAN',
                'bio.IS_EXPAT'
            )
            ->distinct();

        /*
        |--------------------------------------------------------------------------
        | PKWT AKTIF (NPK, TMK, TKK) -- DIPAKAI UNTUK:
        | 1. Membatasi absence_days (H/MA/P1/SD) dari `overtimes` agar hanya
        |    valid jika tanggalnya berada di antara TMK - TKK karyawan.
        | 2. Menjadi acuan tanggal untuk perhitungan BR (sebelum TMK) dan OUT
        |    (setelah/mulai TKK) yang sekarang dihitung otomatis dari tanggal,
        |    bukan dari teks 'BR'/'OUT' di table overtimes lagi.
        |--------------------------------------------------------------------------
        */
        $pkwtActive = DB::connection('cii')
            ->table('PKWT as p')
            ->select('p.NPK', 'p.TMK', 'p.TKK')
            ->where('p.TMK', '<=', $periodEnd)
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('p.TKK')
                    ->orWhere('p.TKK', '>=', $periodStart);
            })
            ->where('p.NPK', '!=', 'C-00017');

        $latestContract = DB::table('employees_contract as ec1')
            ->select(
                'ec1.npk',
                'ec1.salary',
                'ec1.allowance',
                'ec1.pph21',
                'ec1.type',
                'ec1.daily_salary',
                'ec1.contract_ke',
                'ec1.start_date',
                'ec1.end_date'
            )
            ->where('ec1.npk', '!=', 'C-00017')
            // ->where('ec1.npk', '=', 'C-00043')

            // ✅ contract harus masuk range periode
            ->whereDate('ec1.start_date', '<=', $periodEnd)
            ->whereDate('ec1.end_date', '>=', $periodStart)

            // ✅ ambil contract terbaru
            ->whereRaw("
        ec1.id = (
            SELECT TOP 1 ec2.id
            FROM employees_contract ec2
            WHERE ec2.npk = ec1.npk
              AND ec2.start_date <= ?
              AND ec2.end_date >= ?
            ORDER BY ec2.contract_ke DESC,
                     ec2.start_date DESC
        )
    ", [$periodEnd, $periodStart]);

        if (!$isCheck) {
            $run->update([
                'status' => 'Getting Employee Overtime Data',
                'progress' => 20,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | ATTENDANCE CALC (SUMBER BARU UNTUK overtime_hours & special_overtime_hours
        | DAN JUGA DIPAKAI ULANG UNTUK late_minute)
        |--------------------------------------------------------------------------
        | absence_days, absence_status, sick_days TETAP dari table `overtimes`
        | (tidak berubah). Yang berubah sumbernya hanya overtime_hours,
        | special_overtime_hours (di bawah), dan late_minute (di section LATE).
        |
        | Langkah:
        | 1. pin_map  : BARCODE (BIODATA + BIODATA_KELUAR) -> NPK, dipakai untuk
        |               mencocokkan att_log.pin.
        | 2. shift_days : shift resmi karyawan per tanggal dari employee_shifts
        |               + shifts (work_start/work_end).
        | 3. scan_days  : tanggal kerja dari att_log untuk NPK yang TIDAK punya
        |               baris di employee_shifts pada tanggal tsb -> dipakai
        |               jam default 08:00-17:00.
        | 4. windows    : gabungan shift_days + scan_days (default), lalu hitung
        |               shift_start_dt & shift_end_dt sebagai DATETIME penuh.
        |               Untuk shift yang melewati tengah malam (work_end <=
        |               work_start, mis. CUTTING SHIFT 18:30 -> 03:30),
        |               shift_end_dt didorong ke hari berikutnya, tapi
        |               attendance_date tetap hari dia MULAI shift (sesuai
        |               instruksi: tanggal 4 jam 18:30 s/d tanggal 5 jam 03:30
        |               tetap terhitung presensi tanggal 4).
        | 5. OUTER APPLY mencari scan att_log TERDEKAT (dalam window +/-6 jam)
        |               dari shift_start_dt (jam masuk) dan shift_end_dt
        |               (jam pulang).
        |
        | CATATAN / ASUMSI yang perlu diverifikasi ke data asli:
        | - Window pencarian scan terdekat memakai +/-6 jam dari jam shift.
        |   Sesuaikan angka ini (lihat DATEADD(HOUR, -6/6, ...) di bawah) jika
        |   ada karyawan yang biasa datang/pulang lebih dari 6 jam dari jadwal.
        | - att_log diasumsikan berada di connection & database yang sama
        |   dengan employee_shifts/shifts/overtimes (connection 'cii'), sama
        |   seperti tabel-tabel lain yang sudah dipakai di file ini.
        | - Kolom yang dipakai dari att_log hanya `pin` dan `scan_date`.
        |--------------------------------------------------------------------------
        */

        $defaultWorkStart = '08:00:00';
        $defaultWorkEnd   = '17:00:00';
        $periodStartStr   = $periodStart->toDateString();
        $periodEndStr     = $periodEnd->toDateString();

        // NOTE: SQL Server tidak mengizinkan "WITH ... AS (...)" (CTE) dipakai
        // sebagai derived table di dalam subquery lain, mis. "FROM (WITH x AS
        // (...) SELECT ...) alias" -> "Incorrect syntax near 'WITH'". Karena
        // $attendanceCalcSql di bawah akan selalu dipakai sebagai subquery
        // (langsung, maupun bersarang lagi di dalam $overtimeMergedSql), maka
        // seluruh CTE ditulis ulang sebagai nested derived table biasa
        // (SELECT ... FROM (SELECT ...) alias), bukan WITH.

        $pinMapSql = "
            SELECT NPK, CAST(BARCODE AS VARCHAR(50)) AS BARCODE FROM BIODATA
            UNION ALL
            SELECT NPK, CAST(BARCODE AS VARCHAR(50)) AS BARCODE FROM BIODATA_KELUAR
        ";

        $shiftDaysSql = "
            SELECT
                es.npk AS NPK,
                CAST(es.shift_date AS DATE) AS attendance_date,
                CAST(s.work_start AS TIME) AS work_start,
                CAST(s.work_end AS TIME) AS work_end
            FROM employee_shifts es
            INNER JOIN shifts s ON s.id = es.shift_id
            WHERE CAST(es.shift_date AS DATE) BETWEEN '{$periodStartStr}' AND '{$periodEndStr}'
        ";

        $scanDaysSql = "
            SELECT DISTINCT
                pm.NPK,
                CAST(al.scan_date AS DATE) AS attendance_date
            FROM att_log al
            INNER JOIN ({$pinMapSql}) pm ON pm.BARCODE = CAST(al.pin AS VARCHAR(50))
            WHERE CAST(al.scan_date AS DATE) BETWEEN '{$periodStartStr}' AND '{$periodEndStr}'
        ";

        $attendanceDaysSql = "
            SELECT NPK, attendance_date, work_start, work_end
            FROM ({$shiftDaysSql}) shift_days
            UNION
            SELECT sd.NPK, sd.attendance_date,
                   CAST('{$defaultWorkStart}' AS TIME) AS work_start,
                   CAST('{$defaultWorkEnd}' AS TIME) AS work_end
            FROM ({$scanDaysSql}) sd
            WHERE NOT EXISTS (
                SELECT 1 FROM ({$shiftDaysSql}) x
                WHERE x.NPK = sd.NPK AND x.attendance_date = sd.attendance_date
            )
        ";

        $windowsSql = "
            SELECT
                ad.NPK,
                pm.BARCODE AS pin,
                ad.attendance_date,
                ad.work_start,
                ad.work_end,
                CAST(ad.attendance_date AS DATETIME) + CAST(ad.work_start AS DATETIME) AS shift_start_dt,
                CASE
                    WHEN ad.work_end <= ad.work_start
                        THEN DATEADD(DAY, 1, CAST(ad.attendance_date AS DATETIME)) + CAST(ad.work_end AS DATETIME)
                    ELSE CAST(ad.attendance_date AS DATETIME) + CAST(ad.work_end AS DATETIME)
                END AS shift_end_dt
            FROM ({$attendanceDaysSql}) ad
            INNER JOIN ({$pinMapSql}) pm ON pm.NPK = ad.NPK
        ";

        $attendanceCalcSql = "
            SELECT
                w.NPK,
                w.attendance_date,
                CASE WHEN DATEDIFF(DAY, '19000101', w.attendance_date) % 7 IN (5,6) THEN 1 ELSE 0 END AS is_weekend,
                w.work_start,
                w.work_end,
                ci.scan_date AS check_in,
                co.scan_date AS check_out,
                -- LATE: allowance 5 menit dari work_start
                CASE
                    WHEN ci.scan_date IS NULL THEN 0
                    WHEN DATEDIFF(MINUTE, DATEADD(MINUTE, 5, w.shift_start_dt), ci.scan_date) < 0 THEN 0
                    ELSE DATEDIFF(MINUTE, DATEADD(MINUTE, 5, w.shift_start_dt), ci.scan_date)
                END AS late_minute,
                -- OVERTIME: jeda 30 menit dari work_end, dibulatkan ke bawah per jam
                CASE
                    WHEN co.scan_date IS NULL THEN 0
                    WHEN DATEDIFF(MINUTE, DATEADD(MINUTE, 30, w.shift_end_dt), co.scan_date) <= 0 THEN 0
                    ELSE FLOOR(DATEDIFF(MINUTE, DATEADD(MINUTE, 30, w.shift_end_dt), co.scan_date) / 60.0)
                END AS overtime_hours,
                -- SPECIAL OVERTIME (weekend/holiday): total jam kerja - 1 jam istirahat, dibulatkan ke bawah
                CASE
                    WHEN ci.scan_date IS NULL OR co.scan_date IS NULL THEN 0
                    WHEN DATEDIFF(MINUTE, ci.scan_date, co.scan_date) - 60 <= 0 THEN 0
                    ELSE FLOOR((DATEDIFF(MINUTE, ci.scan_date, co.scan_date) - 60) / 60.0)
                END AS special_overtime_hours
            FROM ({$windowsSql}) w
            OUTER APPLY (
                SELECT TOP 1 al.scan_date
                FROM att_log al
                WHERE al.pin = w.pin
                  AND al.scan_date BETWEEN DATEADD(HOUR, -6, w.shift_start_dt) AND DATEADD(HOUR, 6, w.shift_start_dt)
                ORDER BY ABS(DATEDIFF(SECOND, al.scan_date, w.shift_start_dt))
            ) ci
            OUTER APPLY (
                SELECT TOP 1 al2.scan_date
                FROM att_log al2
                WHERE al2.pin = w.pin
                  AND al2.scan_date BETWEEN DATEADD(HOUR, -6, w.shift_end_dt) AND DATEADD(HOUR, 6, w.shift_end_dt)
                ORDER BY ABS(DATEDIFF(SECOND, al2.scan_date, w.shift_end_dt))
            ) co
        ";

        /*
        |--------------------------------------------------------------------------
        | OVERTIME MERGED (FULL JOIN attendance calc <-> overtimes)
        |--------------------------------------------------------------------------
        | FULL JOIN diperlukan karena:
        | - Hari dengan absensi (att_log ada) tapi TIDAK ada baris di `overtimes`
        |   -> overtime_hours/special_overtime_hours tetap harus muncul.
        | - Hari TANPA absensi tapi ADA baris `overtimes` berupa kode izin/sakit
        |   (H, MA, P1, BR, OUT, SD) -> absence_days/absence_status/sick_days
        |   tetap harus muncul walau tidak ada att_log di hari itu.
        |--------------------------------------------------------------------------
        */
        // NOTE: BR & OUT TIDAK LAGI dihitung dari `overtimes` di sini (dihitung
        // otomatis dari tanggal TMK/TKK di foreach($employees) memakai table
        // PKWT). H/MA/P1/SD hanya valid (dihitung) jika tanggalnya berada di
        // antara TMK - TKK karyawan (data di luar rentang itu, mis. MA/P1
        // setelah TKK atau sebelum TMK, dianggap tidak valid dan tidak
        // dihitung ke absence_days/sick_days -- tetap ditampilkan apa adanya
        // di absence_status sebagai referensi/audit trail).
        $pkwtActiveSql = "
            SELECT p.NPK, p.TMK, p.TKK
            FROM PKWT p
            WHERE p.TMK <= '{$periodEndStr}'
              AND (p.TKK IS NULL OR p.TKK >= '{$periodStartStr}')
              AND p.NPK <> 'C-00017'
        ";

        $overtimeMergedSql = <<<SQL
SELECT
    COALESCE(ac.NPK, o.NPK) AS NPK,
    COALESCE(ac.attendance_date, CAST(o.OVERTIME_DATE AS DATE)) AS OVERTIME_DATE,
    ac.is_weekend,
    ac.work_start,
    ac.work_end,
    ac.check_in,
    ac.check_out,
    ac.late_minute,
    ac.overtime_hours,
    ac.special_overtime_hours,
    CASE
        WHEN UPPER(LTRIM(RTRIM(o.JUMLAH_JAM_LEMBUR))) = 'H'
            AND CAST(o.OVERTIME_DATE AS DATE) >= CAST(pk.TMK AS DATE)
            AND (pk.TKK IS NULL OR CAST(o.OVERTIME_DATE AS DATE) <= CAST(pk.TKK AS DATE))
            THEN 0.5
        WHEN o.JUMLAH_JAM_LEMBUR IS NOT NULL
            AND TRY_CAST(o.JUMLAH_JAM_LEMBUR AS FLOAT) IS NULL
            AND UPPER(LTRIM(RTRIM(o.JUMLAH_JAM_LEMBUR))) IN ('MA','P1','HD','CU')
            AND CAST(o.OVERTIME_DATE AS DATE) >= CAST(pk.TMK AS DATE)
            AND (pk.TKK IS NULL OR CAST(o.OVERTIME_DATE AS DATE) <= CAST(pk.TKK AS DATE))
            THEN 1
        ELSE 0
    END AS absence_days,
    CASE
        WHEN UPPER(LTRIM(RTRIM(o.JUMLAH_JAM_LEMBUR))) = 'H' THEN o.JUMLAH_JAM_LEMBUR
        WHEN o.JUMLAH_JAM_LEMBUR IS NOT NULL
            AND TRY_CAST(o.JUMLAH_JAM_LEMBUR AS FLOAT) IS NULL
            AND UPPER(LTRIM(RTRIM(o.JUMLAH_JAM_LEMBUR))) IN ('MA','P1','HD','CU','H','BR','OUT','SD')
            THEN o.JUMLAH_JAM_LEMBUR
    END AS absence_status,
    CASE
        WHEN o.JUMLAH_JAM_LEMBUR IS NOT NULL
            AND TRY_CAST(o.JUMLAH_JAM_LEMBUR AS FLOAT) IS NULL
            AND UPPER(LTRIM(RTRIM(o.JUMLAH_JAM_LEMBUR))) = 'SD'
            AND CAST(o.OVERTIME_DATE AS DATE) >= CAST(pk.TMK AS DATE)
            AND (pk.TKK IS NULL OR CAST(o.OVERTIME_DATE AS DATE) <= CAST(pk.TKK AS DATE))
            THEN 1
        ELSE 0
    END AS sick_days
FROM ({$attendanceCalcSql}) ac
FULL OUTER JOIN (
    SELECT * FROM overtimes
    WHERE OVERTIME_DATE BETWEEN '{$periodStartStr}' AND '{$periodEndStr}'
) o
    ON o.NPK = ac.NPK
   AND CAST(o.OVERTIME_DATE AS DATE) = ac.attendance_date
LEFT JOIN ({$pkwtActiveSql}) pk
    ON pk.NPK = COALESCE(ac.NPK, o.NPK)
SQL;

        $overtimeBase = DB::connection('cii')
            ->table(DB::raw("({$overtimeMergedSql}) as base"));

        $overtimeSummary = (clone $overtimeBase)
            ->select(
                'base.NPK',
                DB::raw('SUM(base.absence_days) as absence_days'),
                DB::raw('SUM(base.sick_days) as sick_days')
            )
            ->groupBy('base.NPK');

        $overtimeDetails = (clone $overtimeBase)
            ->leftJoinSub($latestContract, 'ec', function ($join) {
                $join->on('base.NPK', '=', 'ec.npk');
            })
            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('base.NPK', '=', 'bio.NPK');
            })
            ->leftJoin('DEPT as d', 'bio.ID_DEPT', '=', 'd.ID_DEPT')
            ->leftJoin('holidays as h', function ($join) {
                $join->on(
                    DB::raw('CAST(base.OVERTIME_DATE AS DATE)'),
                    '=',
                    DB::raw('CAST(h.holiday_date AS DATE)')
                );
            })
            ->select(
                'base.NPK',
                'bio.NAMA_KARYAWAN',
                'd.DEPARTEMENT',
                'base.OVERTIME_DATE',
                'h.name as holiday_name',
                'h.is_national',
                'base.check_in',
                'base.check_out',
                'base.work_start',
                'base.work_end',

                DB::raw("
            CASE
                WHEN base.is_weekend = 0 AND h.holiday_date IS NULL
                THEN COALESCE(base.overtime_hours, 0)
                ELSE 0
            END AS overtime_hours
        "),

                DB::raw("
CASE
    WHEN base.is_weekend = 1 OR h.holiday_date IS NOT NULL
    THEN
        CASE
            WHEN
                (
                    COALESCE(ec.salary,0)
                    + COALESCE(ec.allowance,0)
                ) >= 3800000

                OR

                (
                    (COALESCE(ec.daily_salary,0) * {$count_days})
                    + COALESCE(ec.allowance,0)
                ) >= 3800000

            THEN
                CASE
                    WHEN COALESCE(base.special_overtime_hours,0) > 8
                    THEN 8
                    ELSE COALESCE(base.special_overtime_hours,0)
                END

            ELSE
                COALESCE(base.special_overtime_hours,0)

        END

    ELSE 0
END AS special_overtime_hours
"),

                'base.absence_days',
                'base.absence_status'
            )
            ->orderBy('base.NPK')
            ->orderBy('base.OVERTIME_DATE')
            ->get()
            ->groupBy('NPK');

        /*
        |--------------------------------------------------------------------------
        | NOLKAN overtime_hours / special_overtime_hours JIKA ADA IJIN YANG BELUM
        | KEMBALI (ijin_meninggalkan_pekerjaans.jam_kembali = NULL) DI NPK &
        | TANGGAL YANG SAMA
        |--------------------------------------------------------------------------
        | Di V2, overtime_hours & special_overtime_hours dihitung dari selisih
        | check-in/check-out di att_log (bukan langsung dari JUMLAH_JAM_LEMBUR
        | yang numerik seperti di V1). Tapi kalau pada NPK & tanggal yang sama
        | karyawan tsb punya baris ijin_meninggalkan_pekerjaans dengan
        | jam_kembali masih NULL (belum kembali dari ijin), maka jam kerja hasil
        | scan di tanggal itu tidak bisa dipercaya untuk dihitung sebagai lembur
        | -> overtime_hours & special_overtime_hours dinolkan di sini
        | (post-process di PHP karena ijin_meninggalkan_pekerjaans ada di
        | connection DB yang berbeda dari `overtimes`/`att_log`/`cii`).
        |--------------------------------------------------------------------------
        */
        $openIjinDates = DB::table('ijin_meninggalkan_pekerjaans')
            ->whereBetween('tanggal', [$periodStart, $periodEnd])
            ->whereNull('jam_kembali')
            ->select('npk', DB::raw('CAST(tanggal AS DATE) as tanggal'))
            ->get()
            ->map(function ($row) {
                return $row->npk . '|' . Carbon::parse($row->tanggal)->format('Y-m-d');
            })
            ->flip();

        $overtimeDetails = $overtimeDetails->map(function ($rows) use ($openIjinDates) {
            return $rows->map(function ($ot) use ($openIjinDates) {
                $key = $ot->NPK . '|' . Carbon::parse($ot->OVERTIME_DATE)->format('Y-m-d');

                if (isset($openIjinDates[$key])) {
                    $ot->overtime_hours = 0;
                    $ot->special_overtime_hours = 0;
                }

                return $ot;
            });
        });

        // SUMMARY LATE

        if (!$isCheck) {
            $run->update([
                'status' => 'Calculating Late Minutes',
                'progress' => 25,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | LATE DETAILS & SUMMARY (SUMBER BARU: att_log, konsep sama seperti
        | overtime di atas -- pakai $attendanceCalcSql yang sama)
        |--------------------------------------------------------------------------
        | Late dihitung dari check_in (att_log) terhadap work_start shift
        | masing-masing (allowance 5 menit), BUKAN lagi dari employee_lates.
        | late_compensations tetap dihormati (jika ada kompensasi utk
        | NPK+tanggal tsb, late dianggap 0), sama seperti versi sebelumnya.
        |
        | CATATAN: kolom `reason` sebelumnya berasal dari employee_lates.reason.
        | att_log tidak punya kolom alasan keterlambatan, jadi kolom ini
        | sekarang selalu NULL. Jika masih dibutuhkan di UI, perlu sumber lain.
        |--------------------------------------------------------------------------
        */
        $lateDetails = DB::connection('cii')
            ->table(DB::raw("({$attendanceCalcSql}) as ac"))

            ->leftJoinSub($employeeBase, 'emp', function ($join) {
                $join->on('ac.NPK', '=', 'emp.NPK');
            })

            ->leftJoin('late_compensations as lc', function ($join) {
                $join->on('ac.NPK', '=', 'lc.npk')
                    ->whereRaw('CAST(lc.date AS DATE) = ac.attendance_date');
            })

            ->selectRaw("
                ac.NPK as NPK,
                emp.NAMA_KARYAWAN,
                emp.DEPARTEMENT,
                CAST(emp.BARCODE AS VARCHAR(50)) as pin,
                ac.attendance_date as scan_day,
                ac.work_start,
                ac.work_end,
                ac.check_in as first_scan,
                CAST(NULL AS VARCHAR(255)) as reason,
                CASE
                    WHEN lc.id IS NOT NULL THEN 0
                    ELSE COALESCE(ac.late_minute, 0)
                END as late_actual
            ");

        /*
|--------------------------------------------------------------------------
| LAPISAN PEMBUNGKUS TERAKHIR
|--------------------------------------------------------------------------
*/
        $lateDetails = DB::connection('cii')
            ->query()
            ->fromSub($lateDetails, 'calc')
            ->selectRaw("
        calc.NPK,
        calc.NAMA_KARYAWAN,
        calc.DEPARTEMENT,
        calc.pin,
        calc.scan_day,
        calc.work_start,
        calc.work_end,
        calc.first_scan,
        calc.reason,
        calc.late_actual,
        calc.late_actual as late_minute
    ")
            ->orderBy(DB::raw('CAST(calc.scan_day AS DATE)'))
            ->get()
            ->groupBy('NPK');

        $lateSummary =
            DB::connection('cii')
            ->table(DB::raw("({$attendanceCalcSql}) as ac"))

            ->leftJoin('late_compensations as lc', function ($join) {
                $join->on('ac.NPK', '=', 'lc.npk')
                    ->whereRaw('CAST(lc.date AS DATE) = ac.attendance_date');
            })

            ->selectRaw("
                ac.NPK as npk,
                CASE
                    WHEN lc.id IS NOT NULL THEN 0
                    ELSE COALESCE(ac.late_minute, 0)
                END as raw_late_minute
            ");

        /*
|--------------------------------------------------------------------------
| LAPISAN PEMBUNGKUS TERAKHIR (rekap per pegawai)
|--------------------------------------------------------------------------
*/
        $lateSummary = DB::connection('cii')
            ->query()
            ->fromSub($lateSummary, 'calc')
            ->selectRaw("
        calc.npk,
        SUM(calc.raw_late_minute) as late_minutes,
        SUM(calc.raw_late_minute) as late_actual
    ")
            ->groupBy('calc.npk');

        // NOTE: removed redundant `$lateSummary->get();` call here.
        // The exact same query is already consumed below as a subquery via
        // leftJoinSub() when building $employees — calling ->get() on it
        // separately executed this expensive window-function query twice
        // and discarded the result. No behavior change, pure waste removed.

        /*
        |--------------------------------------------------------------------------
        | EMPLOYEES QUERY (DITAMBAHKAN LATE HOURS)
        |--------------------------------------------------------------------------
        */

        if (!$isCheck) {
            $run->update([
                'status' => 'Combining Employee Data',
                'progress' => 30,
            ]);
        }

        $assignment6s = Employee6sAssignment::where('period_id', $period->id);

        $bpjsException = DB::table('bpjs_exceptions')
            ->select(
                'npk',
                DB::raw("MAX(CASE WHEN component = 'bpjs_kesehatan' THEN percentage END) as percentkes"),
                DB::raw("MAX(CASE WHEN component = 'bpjs_ketenagakerjaan' THEN percentage END) as percentket"),
                DB::raw("
            CASE
                WHEN MAX(CASE WHEN component = 'bpjs_kesehatan' THEN percentage END) IS NOT NULL
                THEN 1
                ELSE 0
            END as is_excepkes
        "),
                DB::raw("
            CASE
                WHEN MAX(CASE WHEN component = 'bpjs_ketenagakerjaan' THEN percentage END) IS NOT NULL
                THEN 1
                ELSE 0
            END as is_exceptk
        ")
            )
            ->groupBy('npk');

        $ijinSummary = DB::table('ijin_meninggalkan_pekerjaans as imp')
            ->leftJoin('BIODATA as b', 'b.NPK', '=', 'imp.npk')
            ->leftJoin('DEPT as db', 'db.ID_DEPT', '=', 'b.ID_DEPT')
            ->leftJoin('break_masters as bm', 'bm.id', '=', 'imp.id_break')
            ->leftJoin('employee_shifts as ijes', function ($join) {
                $join->on('ijes.npk', '=', 'imp.npk')
                    ->on(
                        DB::raw('CAST(ijes.shift_date AS DATE)'),
                        '=',
                        DB::raw('CAST(imp.tanggal AS DATE)')
                    );
            })
            ->leftJoin('shifts as ijs', function ($join) {
                $join->on('ijes.shift_id', '=', 'ijs.id')
                    ->whereNotNull('ijes.shift_id');
            })
            ->selectRaw("
        imp.npk,

        SUM(
            DATEDIFF(
                MINUTE,
                imp.jam_keluar,
                COALESCE(imp.jam_kembali, CAST(ijs.work_end AS TIME), '17:00:00')
            )
            -
            CASE
                WHEN imp.jam_keluar < bm.time_end
                 AND COALESCE(imp.jam_kembali, CAST(ijs.work_end AS TIME), '17:00:00') > bm.time_start
                THEN
                    DATEDIFF(
                        MINUTE,
                        CASE
                            WHEN imp.jam_keluar > bm.time_start
                                THEN imp.jam_keluar
                            ELSE bm.time_start
                        END,
                        CASE
                            WHEN COALESCE(imp.jam_kembali, CAST(ijs.work_end AS TIME), '17:00:00') < bm.time_end
                                THEN COALESCE(imp.jam_kembali, CAST(ijs.work_end AS TIME), '17:00:00')
                            ELSE bm.time_end
                        END
                    )
                ELSE 0
            END
        ) as total_ijin_minutes
    ")
            ->whereBetween('imp.tanggal', [$periodStart, $periodEnd])
            ->where('imp.is_deduction', true)
            ->groupBy('imp.npk');

        // dd($ijinSummary->get());

        $ijinDetails = DB::table('ijin_meninggalkan_pekerjaans as imp')
            ->leftJoin('BIODATA as b', 'b.NPK', '=', 'imp.npk')
            ->leftJoin('DEPT as db', 'db.ID_DEPT', '=', 'b.ID_DEPT')
            ->leftJoin('break_masters as bm', 'bm.id', '=', 'imp.id_break')
            ->leftJoin('employee_shifts as ijdes', function ($join) {
                $join->on('ijdes.npk', '=', 'imp.npk')
                    ->on(
                        DB::raw('CAST(ijdes.shift_date AS DATE)'),
                        '=',
                        DB::raw('CAST(imp.tanggal AS DATE)')
                    );
            })
            ->leftJoin('shifts as ijds', function ($join) {
                $join->on('ijdes.shift_id', '=', 'ijds.id')
                    ->whereNotNull('ijdes.shift_id');
            })
            ->selectRaw("
        imp.npk,
        b.NAMA_KARYAWAN,
        imp.tanggal,
        imp.jam_keluar,
        imp.rencana_kembali,
        imp.jam_kembali,
        imp.reason,
        bm.time_start,
        bm.time_end,
        db.DEPARTEMENT,

        DATEDIFF(
            MINUTE,
            imp.jam_keluar,
            COALESCE(imp.jam_kembali, CAST(ijds.work_end AS TIME), '17:00:00')
        )
        -
        CASE
            WHEN imp.jam_keluar < bm.time_end
             AND COALESCE(imp.jam_kembali, CAST(ijds.work_end AS TIME), '17:00:00') > bm.time_start
            THEN
                DATEDIFF(
                    MINUTE,
                    CASE
                        WHEN imp.jam_keluar > bm.time_start
                            THEN imp.jam_keluar
                        ELSE bm.time_start
                    END,
                    CASE
                        WHEN COALESCE(imp.jam_kembali, CAST(ijds.work_end AS TIME), '17:00:00') < bm.time_end
                            THEN COALESCE(imp.jam_kembali, CAST(ijds.work_end AS TIME), '17:00:00')
                        ELSE bm.time_end
                    END
                )
            ELSE 0
        END AS ijin_minutes
    ")
            ->whereBetween('imp.tanggal', [$periodStart, $periodEnd])
            ->where('imp.is_deduction', true)
            ->orderBy('imp.tanggal', 'asc')
            ->get()
            ->groupBy('npk');

        $payrollAdjustmentSummary = DB::table('payroll_adjusments')
            ->select(
                'npk',
                'period_id',
                DB::raw('SUM(adjusment) as total_adjusment')
            )
            ->where('period_id', $period->id)
            ->groupBy('npk', 'period_id');

        $payrollAdjustmentDetails = DB::table('payroll_adjusments as pa')
            ->leftJoinSub($employeeBase, 'emp', function ($join) {
                $join->on('pa.npk', '=', 'emp.NPK');
            })
            ->leftJoin(DB::connection('cii')->raw('DEPT as d'), 'emp.ID_DEPT', '=', 'd.ID_DEPT')
            ->where('pa.period_id', $period->id)
            ->select(
                'pa.*',
                'emp.NAMA_KARYAWAN',
                'emp.ID_DEPT',
                'd.DEPARTEMENT'
            )
            ->orderBy('emp.ID_DEPT')
            ->orderBy('pa.npk')
            ->orderBy('pa.id')
            ->get()
            ->groupBy('npk');

        $nextMutation = DB::table('employee_mutations as em1')
            ->select(
                'em1.npk',
                'em1.from_dept',
                'em1.to_dept',
                'em1.date'
            )
            ->where('em1.date', '>', $periodEnd)
            ->whereRaw('em1.id = (
        SELECT MIN(em2.id)
        FROM employee_mutations em2
        WHERE em2.npk = em1.npk
        AND em2.date > ?
    )', [$periodEnd]);

        $employeeViolationSummary = DB::table('employee_violations')
            ->select(
                'npk',
                DB::raw('SUM(percentage) as violation_percentage')
            )
            ->where('period_id', $period->id)
            ->groupBy('npk');

        /*
        |--------------------------------------------------------------------------
        | NIGHT SHIFT SUMMARY (untuk komponen Night Shift Compensation)
        |--------------------------------------------------------------------------
        | Dihitung dari jumlah baris employee_shifts (per NPK) dalam periode
        | payroll berjalan, dimana shift yang bersangkutan (shifts.work_start)
        | dimulai LEBIH dari jam 18:00. Shift dengan nama mengandung kata
        | "Security" DIKECUALIKAN dari perhitungan ini — pengecekan nama
        | dilakukan case-insensitive (LOWER) supaya tidak lolos hanya karena
        | perbedaan huruf besar/kecil, mis. "security", "SECURITY", "Security".
        |--------------------------------------------------------------------------
        */
        $nightShiftSummary = DB::connection('cii')
            ->table('employee_shifts as es')
            ->join('shifts as s', 'es.shift_id', '=', 's.id')
            ->leftJoin('overtimes as o', function ($join) {
                $join->on('o.NPK', '=', 'es.npk')
                    ->on(DB::raw('CAST(o.OVERTIME_DATE AS DATE)'), '=', DB::raw('CAST(es.shift_date AS DATE)'));
            })
            ->whereBetween(DB::raw('CAST(es.shift_date AS DATE)'), [$periodStart, $periodEnd])
            ->where(DB::raw('CAST(s.work_start AS TIME)'), '>=', '15:00:00')
            ->whereRaw("LOWER(LTRIM(RTRIM(s.name))) NOT LIKE '%security%'")
            ->where(function ($q) {
                $q->whereNull('o.JUMLAH_JAM_LEMBUR')
                    ->orWhereRaw("TRY_CAST(o.JUMLAH_JAM_LEMBUR AS DECIMAL(10,2)) IS NOT NULL");
            })
            ->select(
                'es.npk',
                DB::raw('COUNT(*) as night_shift_count')
            )
            ->groupBy('es.npk');

        /*
        |--------------------------------------------------------------------------
        | NIGHT SHIFT DETAILS (untuk modal detail Night Shift Compensation)
        |--------------------------------------------------------------------------
        | Rincian per-baris shift malam (per NPK) yang menjadi dasar
        | $nightShiftSummary di atas -- dipakai untuk menampilkan modal
        | detail di halaman Payroll Processing / Payroll Approve.
        |--------------------------------------------------------------------------
        */
        $nightShiftDetails = DB::connection('cii')
            ->table('employee_shifts as es')
            ->join('shifts as s', 'es.shift_id', '=', 's.id')
            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('es.npk', '=', 'bio.NPK');
            })
            ->leftJoin('DEPT as d', 'bio.ID_DEPT', '=', 'd.ID_DEPT')
            ->leftJoin('overtimes as o', function ($join) {
                $join->on('o.NPK', '=', 'es.npk')
                    ->on(DB::raw('CAST(o.OVERTIME_DATE AS DATE)'), '=', DB::raw('CAST(es.shift_date AS DATE)'));
            })
            ->whereBetween(DB::raw('CAST(es.shift_date AS DATE)'), [$periodStart, $periodEnd])
            ->where(DB::raw('CAST(s.work_start AS TIME)'), '>=', '15:00:00')
            ->whereRaw("LOWER(LTRIM(RTRIM(s.name))) NOT LIKE '%security%'")
            ->where(function ($q) {
                $q->whereNull('o.JUMLAH_JAM_LEMBUR')
                    ->orWhereRaw("TRY_CAST(o.JUMLAH_JAM_LEMBUR AS DECIMAL(10,2)) IS NOT NULL");
            })
            ->select(
                'es.npk as NPK',
                'bio.NAMA_KARYAWAN',
                'd.DEPARTEMENT',
                DB::raw('CAST(es.shift_date AS DATE) as shift_date'),
                's.name as shift_name',
                DB::raw('CAST(s.work_start AS TIME) as work_start'),
                DB::raw('CAST(s.work_end AS TIME) as work_end')
            )
            ->orderBy('es.npk')
            ->orderBy('es.shift_date')
            ->get()
            ->groupBy('NPK');

        $employeesQuery = DB::connection('cii')
            ->query()
            ->fromSub($employeeBase, 'emp')

            ->leftJoinSub($overtimeSummary, 'ot', function ($join) {
                $join->on('emp.NPK', '=', 'ot.NPK');
            })

            ->leftJoinSub($lateSummary, 'lt', function ($join) {
                $join->on(
                    DB::raw('CAST(emp.NPK AS VARCHAR(50))'),
                    '=',
                    DB::raw('CAST(lt.npk AS VARCHAR(50))')
                );
            })

            ->leftJoinSub($latestContract, 'ec', function ($join) {
                $join->on('emp.NPK', '=', 'ec.npk');
            })

            ->leftJoinSub($payrollAdjustmentSummary, 'pa', function ($join) {
                $join->on('emp.NPK', '=', 'pa.npk');
            })
            ->leftJoinSub($employeeViolationSummary, 'ev', function ($join) {
                $join->on('emp.NPK', '=', 'ev.npk');
            })

            ->leftJoinSub($assignment6s, 'a6s', function ($join) use ($period) {
                $join->on('emp.NPK', '=', 'a6s.npk')
                    ->where('a6s.period_id', '=', $period->id);
            })
            ->leftJoinSub($nextMutation, 'em', function ($join) {
                $join->on('emp.NPK', '=', 'em.npk');
            })

            ->leftJoin('DEPT as d', function ($join) {
                $join->on(
                    'd.ID_DEPT',
                    '=',
                    DB::raw("
            CASE
                WHEN em.from_dept IS NOT NULL
                THEN em.from_dept
                ELSE emp.ID_DEPT
            END
        ")
                );
            })
            ->leftJoinSub($bpjsException, 'be', function ($join) {
                $join->on('emp.NPK', '=', 'be.npk');
            })
            ->leftJoinSub($ijinSummary, 'ij', function ($join) {
                $join->on(
                    DB::raw('CAST(emp.NPK AS VARCHAR(50))'),
                    '=',
                    DB::raw('CAST(ij.npk AS VARCHAR(50))')
                );
            })

            ->leftJoinSub($nightShiftSummary, 'ns', function ($join) {
                $join->on(
                    DB::raw('CAST(emp.NPK AS VARCHAR(50))'),
                    '=',
                    DB::raw('CAST(ns.npk AS VARCHAR(50))')
                );
            })

            ->select(
                'emp.NPK',
                'emp.NAMA_KARYAWAN',
                'emp.BARCODE',
                'emp.ID_DEPT',
                'd.DEPARTEMENT as DEPARTEMENT',
                'emp.SECTION as SECTION',
                'emp.TMK',
                'emp.TKK',
                'emp.IS_STAFF',
                'emp.IS_SEWING',
                'emp.IS_EXPAT',
                'emp.KETERANGAN',
                'emp.is_agreement_signed',
                'emp.TANGGUNGAN',
                'a6s.percentage',
                'lt.late_minutes as total_telat',

                'ec.salary',
                'ec.allowance',
                'ec.pph21',
                'ec.type',
                'ec.daily_salary',
                'ec.start_date as contract_start_date',
                'ec.end_date as contract_end_date',
                'be.percentkes',
                'be.percentket',
                'be.is_excepkes',
                'be.is_exceptk',

                DB::raw("
                CASE
                    WHEN em.from_dept IS NOT NULL
                    THEN em.from_dept
                    ELSE emp.ID_DEPT
                END as payroll_dept
                "),

                DB::raw('COALESCE(ev.violation_percentage, 0) as violation_percentage'),
                DB::raw('COALESCE(pa.total_adjusment,0) as adjusment'),
                DB::raw('COALESCE(ot.absence_days,0) as absence_days'),
                DB::raw('COALESCE(ot.sick_days,0) as sick_days'),
                DB::raw('COALESCE(lt.late_minutes,0) as late_minutes'),
                DB::raw('COALESCE(ij.total_ijin_minutes,0) as total_ijin_minutes'),
                DB::raw('COALESCE(ij.total_ijin_minutes,0) / 60 as total_ijin_hours'),
                DB::raw('COALESCE(ns.night_shift_count,0) as night_shift_count'),

                DB::raw("DATEDIFF(YEAR, emp.TMK, '$periodEnd') as working_years")
            );
        /*
        |--------------------------------------------------------------------------
        | FILTER BY payroll_role -- HANYA UNTUK MODE CHECK/SIMULATION
        |--------------------------------------------------------------------------
        | $isCheck = false  -> generate payroll SUNGGUHAN, dijalankan di queue
        |                      worker (tanpa session user), dan HARUS mencakup
        |                      SEMUA karyawan tanpa kecuali. TIDAK BOLEH difilter.
        |
        | $isCheck = true   -> dipanggil SINKRON dari
        |                      PayrollProcessController::checkPayroll(), pada
        |                      request yang sama dengan user yang login, sehingga
        |                      Auth::user() valid. Di sinilah kita batasi hasil
        |                      simulasi sesuai role_payrolls user (Admin bypass).
        |--------------------------------------------------------------------------
        */
        if ($isCheck) {
            $checkUser    = Auth::user();
            $checkRole    = PayrollRoleFilterService::getRole($checkUser);
            $checkIsAdmin = $checkUser ? $checkUser->hasRole('Admin') : false;

            if (!$checkIsAdmin) {
                PayrollRoleFilterService::applyToQuery(
                    $employeesQuery,
                    $checkRole,
                    'emp.IS_STAFF',
                    'd.IS_SEWING'
                );
            }
        }

        $employees = $employeesQuery
            ->when($npk, function ($q) use ($npk) {
                // Safety-net: employeeBase sudah difilter di root query,
                // tapi tetap dijaga di sini juga supaya query akhir yang
                // benar-benar dieksekusi pasti hanya 1 NPK.
                $q->where('emp.NPK', $npk);
            })
            ->orderBy('emp.ID_DEPT', 'asc')
            ->orderBy('emp.NPK', 'asc')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | SAFETY-NET NPK GANDA
        |--------------------------------------------------------------------------
        | Satu karyawan = satu baris payroll. Kalau sumber master tetap
        | menghasilkan NPK ganda, baris berlebih dibuang DAN dicatat di log
        | supaya penyebabnya masih bisa ditelusuri (tidak hilang diam-diam).
        |--------------------------------------------------------------------------
        */
        $barisSebelumDedup = $employees->count();
        if ($barisSebelumDedup !== $employees->pluck('NPK')->unique()->count()) {
            $npkGanda = $employees->groupBy('NPK')
                ->filter(fn ($rows) => $rows->count() > 1)
                ->keys()
                ->values()
                ->all();

            Log::warning('Payroll: NPK ganda dibuang dari daftar karyawan', [
                'period_id' => $period->id,
                'npk' => $npkGanda,
                'baris_sebelum' => $barisSebelumDedup,
            ]);

            $employees = $employees->unique('NPK')->values();
        }

        if (!$isCheck) {
            $run->update([
                'status' => 'Getting Payroll Components',
                'progress' => 35,
            ]);
        }

        $components = PayrollComponent::where('is_active', 1)
            ->where('code', '!=', 'thr')
            ->where('code', '!=', 'compensation')
            ->orderByDesc('priority')
            ->get();

        $componentTypeMap = $components->pluck('type', 'code')->toArray();

        $overtimeComponent = PayrollComponent::where('code', 'overtime_pay')->first();
        $overtimeFormula = $overtimeComponent->formula;

        $specialOvertimeComponent = PayrollComponent::where('code', 'special_overtime_pay')->first();
        $specialOvertimeFormula = $specialOvertimeComponent->formula;

        $sewingInsentifComponent = PayrollComponent::where('code', 'sewing_insentif')->first();
        $sewingInsentifFormula = json_decode($sewingInsentifComponent->formula, true);

        $qcInsentifComponent = PayrollComponent::where('code', 'qc_insentif')->first();
        $qcInsentifFormula = json_decode($qcInsentifComponent->formula, true);

        // Total potongan QC violation untuk periode berjalan (tabel qc_violations,
        // kolom percentage). Dikirim ke formula role QC sebagai variable
        // `qc_violation`, mis. 50 => ((100-qc_violation)/100) = 0.5.
        // Beberapa baris pada periode yang sama dijumlahkan, dibatasi 0-100.
        $qcViolationPercentage = min(100, max(0, (float) DB::table('qc_violations')
            ->where('period_id', $period->id)
            ->sum('percentage')));

        $cuttingInsentifComponent = PayrollComponent::where('code', 'cutting_insentif')->first();
        $cuttingInsentifFormula = json_decode($cuttingInsentifComponent->formula, true);

        $padInsentifComponent = PayrollComponent::where('code', 'pad_insentif')->first();
        $padInsentifFormula = json_decode($padInsentifComponent->formula, true);

        $heatInsentifComponent = PayrollComponent::where('code', 'heat_insentif')->first();
        $heatInsentifFormula = json_decode($heatInsentifComponent->formula, true);
        // Baris (NPK, role) heat insentif, sama dengan check() di controller.
        $this->heatContext = [];
        $heatEmployeeRows = $this->getHeatEmployeeRows($period, $npk);

        $sixsInsentifComponent = PayrollComponent::where('code', 'sixs_insentif')->first();
        $sixsInsentifFormula = $sixsInsentifComponent->formula;

        // Line Jumper insentif (disamakan dengan LineJumperInsentifMasterController::check()).
        // - Tier per jumlah operasi (JSON {"3":450000,"4":600000,"5":750000}) ada di
        //   payroll_components code `line_jumper_insentif`.
        // - Potongan QC ada di insentif_role_formulas (role `jumper`, dept `line_jumper`),
        //   variable `insentif` & `qc_violation`.
        // Null-safe: kalau komponen belum dibuat di DB, blok ini dilewati dan
        // komponen lain tidak terpengaruh.
        $lineJumperInsentifComponent = PayrollComponent::where('code', 'line_jumper_insentif')->first();
        $lineJumperInsentifFormula = $lineJumperInsentifComponent
            ? (json_decode($lineJumperInsentifComponent->formula, true) ?: [])
            : [];
        $lineJumperRoleFormula = null;
        $lineJumperOperationCounts = [];
        $lineJumperMangkirCounts = [];

        if ($lineJumperInsentifComponent) {
            $lineJumperRoleFormula = InsentifRoleFormula::where('role', 'jumper')
                ->where('dept', 'line_jumper')
                ->value('formula');

            // jumlah operasi per NPK pada periode ini (1 baris = 1 operasi unik)
            $lineJumperOperationCounts = DB::table('line_jumper_operations')
                ->where('period_id', $period->id)
                ->select('npk', DB::raw('COUNT(*) as total_operation'))
                ->groupBy('npk')
                ->get()
                ->mapWithKeys(fn($r) => [mb_strtoupper(trim((string) $r->npk)) => (int) $r->total_operation])
                ->all();

            // jumlah hari tidak masuk per NPK pada periode ini: tanggal di table `overtimes`
            // yang JUMLAH_JAM_LEMBUR-nya 'MA' atau 'P1' (1 tanggal dihitung 1x)
            // Aturan: 1x tidak masuk => insentif dipotong 50%, 2x atau lebih => 0.
            $lineJumperMangkirCounts = DB::table('overtimes')
                ->whereRaw('CAST(OVERTIME_DATE AS DATE) BETWEEN ? AND ?', [
                    Carbon::parse($period->start_date)->format('Y-m-d'),
                    Carbon::parse($period->end_date)->format('Y-m-d'),
                ])
                ->whereRaw("UPPER(LTRIM(RTRIM(JUMLAH_JAM_LEMBUR))) IN ('MA', 'P1')")
                ->select('NPK', DB::raw('COUNT(DISTINCT CAST(OVERTIME_DATE AS DATE)) as total_mangkir'))
                ->groupBy('NPK')
                ->get()
                ->mapWithKeys(fn($r) => [mb_strtoupper(trim((string) $r->NPK)) => (int) $r->total_mangkir])
                ->all();
        }

        $BPJSKesehatanComponent = PayrollComponent::where('code', 'bpjs_kesehatan')->first();
        $BPJSKesehatanFormula = $BPJSKesehatanComponent->formula;

        $BPJSKetenagakerjaanComponent = PayrollComponent::where('code', 'bpjs_ketenagakerjaan')->first();
        $BPJSKetenagakerjaanFormula = $BPJSKetenagakerjaanComponent->formula;

        $totalPayroll = 0;

        if (!$isCheck) {
            $run->update([
                'status' => 'Starting Payroll Calculation',
                'progress' => 40,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | PRE-FETCH DATA YANG SEBELUMNYA DI-QUERY ULANG PER EMPLOYEE (N+1 FIX)
        |--------------------------------------------------------------------------
        | Semua data berikut sebelumnya di-query di dalam foreach($employees)
        | -> per employee -> per component, sehingga jumlah query DB bisa
        | mencapai ribuan untuk payroll dengan banyak karyawan.
        |
        | Di sini kita ambil SEMUA data yang relevan untuk periode berjalan
        | dalam satu query per tabel, lalu kita group/keyBy di memori (PHP)
        | supaya bisa dipakai sebagai lookup table per NPK / per dept /
        | per tanggal. Filter yang tadinya di klausa SQL `WHERE npk = ?`
        | sekarang menjadi `$collection->get($npk)` — hasilnya identik,
        | karena filternya sama persis, hanya dipindah ke level aplikasi.
        |--------------------------------------------------------------------------
        */

        // Overtime (dipakai berulang di sewing/pad/cutting/heat insentif untuk
        // validasi "apakah hari ini valid dihitung insentif")
        $allOvertimesForInsentif = DB::table('overtimes')
            ->whereBetween('OVERTIME_DATE', [$period->start_date, $period->end_date])
            ->get()
            ->groupBy('NPK')
            ->map(function ($rows) {
                return $rows->keyBy('OVERTIME_DATE');
            });

        $isValidOvertimeFor = function ($npk, $date) use ($allOvertimesForInsentif) {
            $row = $allOvertimesForInsentif[$npk][$date] ?? null;

            if (!$row) {
                return true; // tidak ada overtime → tetap dihitung
            }

            $lembur = $row->JUMLAH_JAM_LEMBUR;

            if ($lembur === null || $lembur === '') {
                return true;
            }

            if (is_numeric($lembur)) {
                return true;
            }

            // karakter (MA, CT, BR, S1, dll)
            return false;
        };

        // Validasi overtime KHUSUS pad_insentif, disamakan dengan
        // PadInsentifMasterController::calculatePad() -> $isValidOvertime:
        // overtime di-index per NPK + tanggal yang dinormalisasi ke Y-m-d, supaya
        // cocok walau format OVERTIME_DATE (datetime) beda dengan pad_efficiencies.date.
        // $isValidOvertimeFor di atas TIDAK diubah (dipakai komponen lain).
        $padOvertimeLookup = [];
        foreach ($allOvertimesForInsentif as $padOtRows) {
            foreach ($padOtRows as $padOtRow) {
                $padOtNpk = (string) $padOtRow->NPK;
                $padOtDate = Carbon::parse($padOtRow->OVERTIME_DATE)->format('Y-m-d');
                if (!isset($padOvertimeLookup[$padOtNpk][$padOtDate])) {
                    $padOvertimeLookup[$padOtNpk][$padOtDate] = $padOtRow;
                }
            }
        }

        $isValidPadOvertime = function ($npk, $date) use ($padOvertimeLookup) {
            $record = $padOvertimeLookup[(string) $npk][Carbon::parse($date)->format('Y-m-d')] ?? null;

            if (!$record) {
                return true;
            }

            $lembur = $record->JUMLAH_JAM_LEMBUR;
            return $lembur === null || $lembur === '' || is_numeric($lembur);
        };

        /*
        |--------------------------------------------------------------------------
        | MEAL ALLOWANCE (meal_allowance = meal_days * first_kurs)
        |--------------------------------------------------------------------------
        | meal_days : jumlah hari Sabtu + Minggu + hari libur nasional (tabel
        |             `holidays`) di periode payroll, dikurangi tanggal-tanggal
        |             yang karyawan tsb absence di tabel `overtimes`
        |             (JUMLAH_JAM_LEMBUR berisi karakter, bukan angka).
        | first_kurs: kurs_tengah (exchange_rates) pada rate_date PERTAMA di
        |             bulan periode payroll.
        | Hanya dipakai oleh komponen meal_allowance; tidak mengubah logic lain.
        |--------------------------------------------------------------------------
        */
        $mealDateSet = [];
        $mealCursor  = $periodStart->copy();
        while ($mealCursor->lte($periodEnd)) {
            if ($mealCursor->isSaturday() || $mealCursor->isSunday()) {
                $mealDateSet[$mealCursor->toDateString()] = true;
            }
            $mealCursor->addDay();
        }

        $mealHolidayDates = DB::table('holidays')
            ->whereBetween('holiday_date', [$period->start_date, $period->end_date])
            ->pluck('holiday_date');
        foreach ($mealHolidayDates as $mealHolidayDate) {
            $mealDateSet[substr((string) $mealHolidayDate, 0, 10)] = true;
        }

        $mealTotalDays = count($mealDateSet);

        $mealAbsenceByNpk = [];
        foreach ($allOvertimesForInsentif as $mealNpk => $mealRows) {
            foreach ($mealRows as $mealRow) {
                $mealDate = substr((string) $mealRow->OVERTIME_DATE, 0, 10);
                if (!isset($mealDateSet[$mealDate])) {
                    continue;
                }
                $mealLembur = trim((string) $mealRow->JUMLAH_JAM_LEMBUR);
                if ($mealLembur !== '' && !is_numeric($mealLembur)) {
                    $mealAbsenceByNpk[$mealNpk][$mealDate] = true;
                }
            }
        }

        $firstKurs = (float) (DB::table('exchange_rates')
            ->whereBetween('rate_date', [
                $periodStart->copy()->startOfMonth()->toDateString(),
                $periodStart->copy()->endOfMonth()->toDateString(),
            ])
            ->whereRaw("UPPER(LTRIM(RTRIM(currency_from))) = 'USD'")
            ->whereRaw("UPPER(LTRIM(RTRIM(currency_to))) = 'IDR'")
            ->orderBy('rate_date')
            ->value('kurs_tengah') ?? 0);

        // Sewing violations untuk operator (per id_dept) dan untuk supervisor
        // (per range line). Kita ambil sekali, sudah join ke DEPT supaya bisa
        // dipakai untuk perhitungan range "LINE n" pada cabang supervisor.
        $allSewingViolationsRaw = DB::table('sewing_violations')
            ->leftJoin('DEPT as d', 'sewing_violations.id_dept', '=', 'd.ID_DEPT')
            ->whereBetween('sewing_violations.tanggal', [$period->start_date, $period->end_date])
            ->select('sewing_violations.id_dept', 'd.DEPARTEMENT')
            ->get();

        // by id_dept langsung -> dipakai untuk role operator
        $sewingViolationsByDept = $allSewingViolationsRaw->groupBy('id_dept');

        // by nomor line (hasil parse "LINE n") -> dipakai untuk role supervisor
        $sewingViolationsByLineNumber = $allSewingViolationsRaw
            ->filter(function ($row) {
                return $row->DEPARTEMENT && stripos($row->DEPARTEMENT, 'LINE ') === 0;
            })
            ->groupBy(function ($row) {
                return (int) str_ireplace('LINE ', '', $row->DEPARTEMENT);
            });

        // cutting violations dipakai untuk range line (supervisor sewing,
        // dihitung dari DEPT yang formatnya "LINE n")
        $countSewingViolationsForLineRange = function ($lineStart, $lineEnd) use ($sewingViolationsByLineNumber) {
            $count = 0;
            foreach ($sewingViolationsByLineNumber as $lineNumber => $rows) {
                if ($lineNumber >= $lineStart && $lineNumber <= $lineEnd) {
                    $count += $rows->count();
                }
            }
            return $count;
        };

        if (!$isCheck) {
            $run->update([
                'status' => 'Payroll Calculation In Progress',
                'progress' => 45,
            ]);
        }

        // Untuk batch insert PayrollRunDetail di akhir, alih-alih create()
        // satu per satu di dalam loop.
        $payrollRunDetailRows = [];
        $now = Carbon::now();

        foreach ($employees as $employee) {
            $absenceDays = 0;

            /**
             * cek apakah TMK atau TKK terjadi dalam periode payroll
             */
            $tmk = $employee->TMK ? Carbon::parse($employee->TMK) : null;
            $tkk = $employee->TKK ? Carbon::parse($employee->TKK) : null;

            /**
             * BR & OUT SEKARANG DIHITUNG OTOMATIS DARI TANGGAL TMK/TKK (PKWT),
             * BUKAN dari teks literal 'BR'/'OUT' di table overtimes.
             * - BR  : hari kerja (Senin-Jumat) SEBELUM tanggal TMK, dimulai
             *         dari awal periode payroll berjalan.
             *         Contoh: TMK 7 Juli -> BR diambil dari tanggal 1-6 Juli,
             *         Sabtu/Minggu dilewati.
             * - OUT : hari kerja (Senin-Jumat) MULAI tanggal TKK s/d akhir
             *         periode payroll berjalan.
             *         Contoh: TKK 28 Juli -> OUT diambil dari tanggal 28-31
             *         Juli, Sabtu/Minggu dilewati.
             */
            $autoBrDays = 0;
            if ($tmk && $tmk->between($periodStart, $periodEnd)) {
                $cursor = $periodStart->copy();
                $limit  = $tmk->copy()->subDay();

                while ($cursor->lte($limit)) {
                    if (!$cursor->isWeekend()) {
                        $autoBrDays++;
                    }
                    $cursor->addDay();
                }
            }

            $autoOutDays = 0;
            if ($tkk && $tkk->between($periodStart, $periodEnd)) {
                $cursor = $tkk->copy();

                while ($cursor->lte($periodEnd)) {
                    if (!$cursor->isWeekend()) {
                        $autoOutDays++;
                    }
                    $cursor->addDay();
                }
            }

            // $employee->absence_days sekarang HANYA berisi H/MA/P1 yang valid
            // dari overtimes (sudah difilter di rentang TMK-TKK pada
            // $overtimeMergedSql). BR & OUT otomatis ditambahkan di sini.
            $absenceDaysRaw = (float) $employee->absence_days + $autoBrDays + $autoOutDays;

            $isJoinOrResignInPeriod =
                ($tmk && $tmk->between($periodStart, $periodEnd)) ||
                ($tkk && $tkk->between($periodStart, $periodEnd));

            if ($isJoinOrResignInPeriod) {

                // hitung hari kerja (Senin–Jumat) dalam periode full bulan
                $cursor = $periodStart->copy();
                $workingDays = 0;

                while ($cursor->lte($periodEnd)) {
                    if (!$cursor->isWeekend()) {
                        $workingDays++;
                    }
                    $cursor->addDay();
                }

                // rumus: (21 - hari kerja periode) + absence karyawan
                if ($absenceDaysRaw <= ($workingDays - 21)) {
                    $absenceDays = 0;
                } else {

                    // $absenceDays = (21 - $workingDays) + $absenceDaysRaw;
                    $absenceDays = (21 - $workingDays) + $absenceDaysRaw;
                }
            } else {
                $absenceDays = $absenceDaysRaw;
            }

            $isJoinOrResignInPeriod =
                ($tmk && $tmk->between($periodStart, $periodEnd)) ||
                ($tkk && $tkk->between($periodStart, $periodEnd));

            // tambahan: khusus untuk cek TKK apakah jatuh di periode berjalan
            $isTkkInPeriod = ($tkk && $tkk->between($periodStart, $periodEnd)) ? 1 : 0;

            /*
            |--------------------------------------------------------------------------
            | PINALTY DEDUCTION (KARYAWAN KELUAR DENGAN SPD)
            |--------------------------------------------------------------------------
            | Berlaku jika PKWT.KETERANGAN = 'SPD' dan TKK jatuh di periode
            | payroll berjalan. Kontrak yang dipakai = kontrak aktif di periode
            | ($latestContract: contract_ke terbesar, start_date terbaru).
            | Rumus (ada di payroll_components.formula):
            |   (salary * sisa_bulan) + (salary * sisa_hari / 30)
            |--------------------------------------------------------------------------
            */
            $isSpd = strtoupper(trim((string) $employee->KETERANGAN)) === 'SPD';
            $contractEnd = !empty($employee->contract_end_date)
                ? Carbon::parse($employee->contract_end_date)
                : null;

            $pinaltyMonths = 0;
            $pinaltyDays   = 0;

            if ($isSpd && $isTkkInPeriod && $tkk && $contractEnd) {
                [$pinaltyMonths, $pinaltyDays] = $this->calculateContractRemaining($tkk, $contractEnd);
            }

            $isSpdPinalty = ($isSpd && $isTkkInPeriod && $contractEnd) ? 1 : 0;

            // PKWT.is_agreement_signed -> dikirim ke formula pinalty_deduction (1 = sudah tanda tangan, selain itu 0)
            $isAgreementSigned = ((int) ($employee->is_agreement_signed ?? 0)) === 1 ? 1 : 0;

            // meal_days: hanya karyawan expat (komponen "Meal Allowance Expat")
            // $mealDays = $employee->IS_EXPAT == '1'
            //     ? (float) max(0, $mealTotalDays - count($mealAbsenceByNpk[$employee->NPK] ?? []))
            //     : 0.0;

            $mealDays = $employee->IS_EXPAT == '1'
            ? (float) max(0, $mealTotalDays)
            : 0.0;

            $inputVariables = [
                'basic_salary'   => (float) $employee->salary,
                'allowance'      => (float) $employee->allowance,
                'absence_days_asli'   => (float) $absenceDaysRaw,
                'absence_days'   => (float) $absenceDays,
                'sick_days'   => (float) $employee->sick_days,
                'working_years'  => (float) $employee->working_years,
                'adjusment'      => (float) $employee->adjusment,
                'pph_21'         => (float) $employee->pph21,
                'daily_salary'   => (float) $employee->daily_salary,
                'count_days'     => (float) $count_days,
                'meal_days'      => (float) $mealDays,
                'first_kurs'     => (float) $firstKurs,
                'tanggungan'     => (float) $employee->TANGGUNGAN,
                'percentage'     => (float) $employee->percentage,

                'violation_percentage' => (float) $employee->violation_percentage,
                'total_ijin'     => (float) $employee->total_ijin_minutes,
                'night_shift_count' => (float) $employee->night_shift_count,
                'is_contract' => Str::ucfirst(Str::lower($employee->type)) === 'Contract' ? 1 : 0,
                'is_daily'    => Str::ucfirst(Str::lower($employee->type)) === 'Daily' ? 1 : 0,
                'late_minutes'     => (float) $employee->late_minutes,
                'is_staff'       => $employee->IS_STAFF == '1' ? 1 : 0,
                'is_sewing'       => $employee->IS_SEWING == '1' ? 1 : 0,
                'is_expat'       => $employee->IS_EXPAT == '1' ? 1 : 0,
                'bpjskesex' => $employee->percentkes === null ? 1 : (float) $employee->percentkes,
                'bpjsketex' => (float) $employee->percentket,
                'is_excepkes'  => $employee->is_excepkes === null ? 0 : (float) $employee->is_excepkes,
                'is_exceptk'  => $employee->is_exceptk === null ? 0 : (float) $employee->is_exceptk,
                'tkk_month' => $tkk ? $tkk->month : null,
                'tmk_month' => $tmk ? $tmk->month : null,
                'bpjs_base' => (
                    ($employee->IS_STAFF == '1' || $employee->IS_EXPAT == '1')
                    ? (
                        Str::ucfirst(Str::lower($employee->type)) === 'Contract'
                        ? ((float) $employee->salary)
                        : ((float) $employee->salary)
                    )
                    : (
                        (
                            Str::ucfirst(Str::lower($employee->type)) === 'Contract'
                            ? (float) $employee->salary
                            : ((float) $employee->daily_salary * (float) $count_days)
                        )
                        + (float) $employee->allowance
                    )
                ),
                'bpjsjpex' => $employee->IS_EXPAT == '1' ? 0 : 1,
                'bpjsjhtex' => 2,
                // BARU — dipakai formula bpjs_kesehatan untuk aturan cut-off tanggal 20
                'tkk_in_period' => $isTkkInPeriod,
                'tkk_day'        => $tkk ? (float) $tkk->day : 0,
                'has_tkk'        => $tkk ? 1 : 0,
                // BARU — dipakai formula pinalty_deduction (karyawan SPD)
                'is_spd'         => $isSpdPinalty,
                'is_agreement_signed' => $isAgreementSigned,
                'pinalty_salary' => (float) $employee->salary,
                'pinalty_months' => (float) $pinaltyMonths,
                'pinalty_days'   => (float) $pinaltyDays,
            ];

            /*
            |--------------------------------------------------------------------------
            | SALARY DAILY CONTRACT (EXPAT + DAILY)
            |--------------------------------------------------------------------------
            | Untuk karyawan expat berstatus Daily, basic_salary yang tampil di
            | payroll bukan hasil kalkulasi formula seperti biasa, melainkan
            | diambil langsung dari kolom `salary` pada employees_contract
            | (sudah tersedia di $employee->salary via $latestContract join).
            | Ini murni penanda/nilai tambahan — tidak mengubah $inputVariables
            | ataupun proses evaluateFormula di bawah.
            |--------------------------------------------------------------------------
*/
            $isExpatDaily = $inputVariables['is_expat'] == 1 && $inputVariables['is_daily'] == 1;

            $salaryDailyContract = $isExpatDaily
                ? (float) $employee->salary
                : null;

            $results = [];
            $grandTotal = 0;

            foreach ($components as $component) {
                if ($component->code === 'thr') continue;
                if ($component->code === 'compensation') continue;
                // meal_allowance hanya berlaku untuk karyawan expat (IS_EXPAT = 1)
                if ($component->code === 'meal_allowance' && $employee->IS_EXPAT != '1') continue;

                if ($component->calculation_method === 'fixed') {
                    $amount = $component->value;
                } else {

                    $this->updateProgress(
                        $run ?? null,
                        $isCheck,
                        'Calculation for ' . $employee->NPK . ' - ' . $component->name,
                        60
                    );

                    if ($component->code === 'bpjs_kesehatan') {
                        $totalBPJSKesehatan = 0;

                        $totalBPJSKesehatan += $this->evaluateFormula(
                            $BPJSKesehatanFormula,
                            $results,
                            $inputVariables
                        );

                        $amount = $totalBPJSKesehatan;
                    } else if ($component->code === 'bpjs_ketenagakerjaan') {
                        $totalBPJSKetenagakerjaan = 0;

                        $totalBPJSKetenagakerjaan += $this->evaluateFormula(
                            $BPJSKetenagakerjaanFormula,
                            $results,
                            $inputVariables
                        );

                        $amount = $totalBPJSKetenagakerjaan;
                    } else if ($component->code === 'sixs_insentif') {
                        $total6sInsentif = 0;

                        $total6sInsentif += $this->evaluateFormula(
                            $sixsInsentifFormula,
                            $results,
                            $inputVariables
                        );

                        $amount = $total6sInsentif;
                    } else if ($component->code === 'overtime_pay') {
                        $employeeOvertimes = $overtimeDetails[$employee->NPK] ?? collect();

                        $totalOvertimePay = 0;

                        foreach ($employeeOvertimes as $ot) {

                            if ($ot->overtime_hours <= 0) {
                                continue;
                            }

                            $inputVariables['overtime_hours'] = $ot->overtime_hours;

                            $totalOvertimePay += $this->evaluateFormula(
                                $overtimeFormula,
                                $results,
                                $inputVariables
                            );
                        }

                        $amount = $totalOvertimePay;
                    } else if ($component->code === 'special_overtime_pay') {

                        $this->updateProgress(
                            $run ?? null,
                            $isCheck,
                            'Calculation for ' . $employee->NPK . ' - ' . $component->name,
                            60
                        );

                        $employeeOvertimes = $overtimeDetails[$employee->NPK] ?? collect();

                        $totalSpecialOvertimePay = 0;

                        foreach ($employeeOvertimes as $ot) {

                            if ($ot->special_overtime_hours <= 0) {
                                continue;
                            }

                            $inputVariables['special_overtime_hours'] = $ot->special_overtime_hours;

                            $totalSpecialOvertimePay += $this->evaluateFormula(
                                $specialOvertimeFormula,
                                $results,
                                $inputVariables
                            );
                        }

                        $amount = $totalSpecialOvertimePay;
                    } else if ($component->code === 'sewing_insentif') {
                        $assignmentNpk = DB::table('employee_line_assignments as ela')
                            ->select('ela.npk', 'ela.role')
                            ->where('ela.period_id', $period->id)
                            ->where('ela.npk', $employee->NPK)
                            ->distinct()
                            ->get();

                        $tkkDate = !empty($employee->TKK)
                            ? Carbon::parse($employee->TKK)->format('Y-m-d')
                            : null;

                        $amount = 0;

                        /*
                        |----------------------------------------------------
                        | LOAD THRESHOLD
                        |----------------------------------------------------
                        */
                        $thresholds = DB::table('insentif_thresholds')
                            ->where('insentif_type', 'Sewing')
                            ->where('type', 'Percentage')
                            ->pluck('minimum', 'days');

                        $getMinEfficiency = function ($dayIndex) use ($thresholds) {

                            if (isset($thresholds[$dayIndex])) {
                                return $thresholds[$dayIndex];
                            }

                            return $thresholds->max();
                        };

                        // NOTE: $mutations (employee_mutations) yang sebelumnya
                        // di-query di sini dihapus karena hasilnya tidak pernah
                        // digunakan di logic manapun pada blok ini (dead code).

                        // Validasi overtime sekarang pakai data yang sudah
                        // di-prefetch sebelum loop (lihat $isValidOvertimeFor).
                        $isValidOvertime = function ($date) use ($employee, $isValidOvertimeFor) {
                            return $isValidOvertimeFor($employee->NPK, $date);
                        };

                        /*
                        |----------------------------------------------------
                        | OPERATOR
                        |----------------------------------------------------
                        */
                        $lineViolations = 0;
                        foreach ($assignmentNpk as $assignment) {
                            if (empty($assignment->role)) {
                                continue;
                            }
                            if ($assignment->role == 'operator' || $assignment->role == 'supervisor') {

                                preg_match('/\d+/', $employee->DEPARTEMENT, $matches);
                                $defaultLine = $matches[0] ?? null;

                                $lineefficiencies = DB::table('employee_line_assignments as ela')
                                    ->leftJoin('line_efficiencies as le', function ($join) {
                                        $join->on('le.period_id', '=', 'ela.period_id')
                                            ->on('le.line_number', '=', 'ela.line_number')
                                            ->on('le.date', '=', 'ela.start_date');
                                    })

                                    ->leftJoinSub(
                                        DB::table('employee_line_assignments')
                                            ->select(
                                                'period_id',
                                                'line_number',
                                                'start_date',
                                                DB::raw('MAX(work_hours) as max_work_hours')
                                            )
                                            ->groupBy(
                                                'period_id',
                                                'line_number',
                                                'start_date'
                                            ),
                                        'max_wh',
                                        function ($join) {
                                            $join->on('max_wh.period_id', '=', 'ela.period_id')
                                                ->on('max_wh.line_number', '=', 'ela.line_number')
                                                ->on('max_wh.start_date', '=', 'ela.start_date');
                                        }
                                    )

                                    ->where('ela.period_id', $period->id)
                                    ->where('ela.npk', $employee->NPK)
                                    ->whereBetween('le.date', [$period->start_date, $period->end_date])

                                    ->select(
                                        'ela.npk',
                                        'le.line_number',
                                        'le.efficiency',
                                        'le.date',
                                        'ela.work_hours',
                                        'max_wh.max_work_hours'
                                    )

                                    ->orderBy('le.date')
                                    ->get();

                                if (strtolower($assignment->role) == 'operator') {

                                    // Sebelumnya: query sewing_violations per employee.
                                    // Sekarang: lookup dari hasil prefetch by id_dept.
                                    $lineViolations = ($sewingViolationsByDept[$employee->ID_DEPT] ?? collect())->count();
                                } elseif (strtolower($assignment->role) == 'supervisor') {

                                    $leaderDept = DB::table('DEPT')
                                        ->where('ID_DEPT', $employee->ID_DEPT)
                                        ->value('DEPARTEMENT');

                                    $lineNumber = null;

                                    if (
                                        preg_match('/LINE\s+(\d+)/i', $leaderDept, $matches)
                                    ) {
                                        $lineNumber = $matches[1];
                                    }

                                    $lineDeptId = DB::table('DEPT')
                                        ->where('DEPARTEMENT', 'LINE ' . $lineNumber)
                                        ->value('ID_DEPT');

                                    // Sebelumnya: query sewing_violations per employee.
                                    // Sekarang: lookup dari hasil prefetch by id_dept.
                                    $lineViolations = ($sewingViolationsByDept[$lineDeptId] ?? collect())->count();
                                } else {

                                    $lineViolations = 0;
                                }

                                foreach ($lineefficiencies as $row) {

                                    if ($tkkDate && $row->date >= $tkkDate) {
                                        continue;
                                    }

                                    if (!$isValidOvertime($row->date)) {
                                        continue;
                                    }

                                    $lineInsentif =
                                        $this->getInsentifByEfficiency($row->efficiency, $sewingInsentifFormula)
                                        * $this->workHoursRatio($assignment->role, $row->work_hours, $row->max_work_hours);

                                    $amount += $this->calculateRoleSewingInsentif(
                                        $assignment->role,
                                        'sewing',
                                        $lineInsentif,
                                        1,
                                        $lineViolations,
                                        $employee->violation_percentage
                                    );
                                }
                            } else {

                                /*
                                |--------------------------------------------
                                | CHIEF / MEKANIK / MEKANIK LEADER
                                |--------------------------------------------
                                */
                                $validRoles = ['chief', 'mekanik', 'mekanik_leader', 'section_head'];

                                if (!in_array($assignment->role, $validRoles)) {
                                    continue;
                                }

                                $section = DB::table('sections')
                                    ->whereRaw('id = ?', [(int) $employee->SECTION])
                                    ->select('line_start', 'line_end')
                                    ->first();

                                if (!$section) {
                                    continue;
                                }

                                $lineStart = $section->line_start;
                                $lineEnd   = $section->line_end;

                                $grouped = DB::table('employee_line_assignments as ela')
                                    ->join('line_efficiencies as le', function ($join) {
                                        $join->on('le.period_id', '=', 'ela.period_id')
                                            ->on('le.date', '=', 'ela.start_date');
                                    })

                                    // hanya line yang benar-benar jalan (ada operator/SPV) pada tanggal tsb
                                    ->where(function ($q) {
                                        $this->whereLineHasOperator($q);
                                    })

                                    ->where('ela.npk', $employee->NPK)
                                    ->where('ela.period_id', $period->id)

                                    ->whereBetween('ela.start_date', [
                                        $period->start_date,
                                        $period->end_date
                                    ])

                                    ->whereBetween('le.line_number', [
                                        $lineStart,
                                        $lineEnd
                                    ])

                                    ->select(
                                        'le.date'
                                    )

                                    ->groupBy(
                                        'le.date'
                                    )

                                    ->orderBy('le.date')
                                    ->get();

                                // Sebelumnya: query sewing_violations per employee
                                // dengan filter range "LINE n" pada DEPARTEMENT.
                                // Sekarang: hitung dari hasil prefetch by line number.
                                $lineViolations = $countSewingViolationsForLineRange($lineStart, $lineEnd);

                                $collectionDay = collect([]);
                                $collectionLines = collect([]);

                                // jumlahLine = jumlah line DISTINCT (dalam range section) yang muncul pada
                                // tanggal penugasan karyawan di employee_line_assignments (hanya tanggal
                                // yang benar-benar dihitung: lolos TKK & validasi overtime), BUKAN seluruh
                                // line di section selama satu periode. Dengan begitu chief/mekanik/
                                // mekanik_leader/section_head yang hanya bertugas sebagian tanggal dihitung
                                // proporsional sesuai tanggal assignment-nya.
                                $assignedValidDates = [];
                                foreach ($grouped as $assignedDay) {
                                    if ($tkkDate && $assignedDay->date >= $tkkDate) {
                                        continue;
                                    }
                                    if (!$isValidOvertime($assignedDay->date)) {
                                        continue;
                                    }
                                    $assignedValidDates[] = $assignedDay->date;
                                }

                                $jumlahLineCount = empty($assignedValidDates)
                                    ? 0
                                    : (int) $this->activeLineEfficiencies($period->id, $lineStart, $lineEnd)
                                        ->whereIn('le.date', $assignedValidDates)
                                        ->distinct()
                                        ->count('le.line_number');

                                // dibungkus agar pemakaian $jumlahLine->first()->jumlah_line di bawah tetap valid
                                $jumlahLine = collect([(object) ['jumlah_line' => $jumlahLineCount]]);

                                foreach ($grouped as $day) {

                                    if ($tkkDate && $day->date >= $tkkDate) {
                                        continue;
                                    }

                                    if (!$isValidOvertime($day->date)) {
                                        continue;
                                    }

                                    $lines = $this->activeLineEfficiencies($period->id, $lineStart, $lineEnd)
                                        ->where('le.date', $day->date)
                                        ->select('le.*')
                                        ->get();

                                    $totalLineInsentif = 0;

                                    foreach ($lines as $line) {

                                        $totalLineInsentif +=
                                            $this->getInsentifByEfficiency($line->efficiency, $sewingInsentifFormula);

                                        if ($totalLineInsentif <= 0) {
                                            continue;
                                        }

                                        $collectionLines->push($totalLineInsentif);
                                    }

                                    $amount += $this->calculateRoleSewingInsentif(
                                        $assignment->role,
                                        'sewing',
                                        $totalLineInsentif,
                                        $jumlahLine->first()->jumlah_line,
                                        $lineViolations,
                                        $employee->violation_percentage
                                    );

                                    $collectionDay->push($amount);
                                }
                            }
                        }
                    } else if ($component->code === 'qc_insentif') {
                        $assignmentNpk = DB::table('employee_qc_assignments as ela')
                            ->select('ela.npk', 'ela.role')
                            ->where('ela.period_id', $period->id)
                            ->where('ela.npk', $employee->NPK)
                            ->distinct()
                            ->get();

                        $tkkDate = !empty($employee->TKK)
                            ? Carbon::parse($employee->TKK)->format('Y-m-d')
                            : null;

                        $amount = 0;

                        /*
                        |----------------------------------------------------
                        | LOAD THRESHOLD
                        |----------------------------------------------------
                        */
                        $thresholds = DB::table('insentif_thresholds')
                            ->where('insentif_type', 'QC')
                            ->where('type', 'Percentage')
                            ->pluck('minimum', 'days');

                        $getMinEfficiency = function ($dayIndex) use ($thresholds) {

                            if (isset($thresholds[$dayIndex])) {
                                return $thresholds[$dayIndex];
                            }

                            return $thresholds->max();
                        };

                        // Validasi overtime pakai data yang sudah di-prefetch
                        // sebelum loop (lihat $isValidOvertimeFor).
                        $isValidOvertime = function ($date) use ($employee, $isValidOvertimeFor) {
                            return $isValidOvertimeFor($employee->NPK, $date);
                        };

                        /*
                        |----------------------------------------------------
                        | OPERATOR (INLINE / ENDLINE / FQC)
                        |----------------------------------------------------
                        | SPV dipindahkan ke cabang CHIEF/QA (section-based)
                        | karena formula QC SPV = (Total QC Incentive 1 Section
                        | / Total Line) * 50%, bukan per-line seperti Operator.
                        |----------------------------------------------------
                        */
                        $lineViolations = 0;
                        foreach ($assignmentNpk as $assignment) {
                            if (empty($assignment->role)) {
                                continue;
                            }
                            if (in_array(strtolower((string) $assignment->role), ['inline', 'endline', 'fqc'], true)) {

                                preg_match('/\d+/', $employee->DEPARTEMENT, $matches);
                                $defaultLine = $matches[0] ?? null;

                                $lineefficiencies = DB::table('employee_qc_assignments as ela')
                                    ->leftJoin('qc_efficiencies as le', function ($join) {
                                        $join->on('le.period_id', '=', 'ela.period_id')
                                            ->on('le.line_number', '=', 'ela.line_number')
                                            ->on('le.date', '=', 'ela.start_date')
                                            ->where('le.dept', '=', 'qc');
                                    })

                                    ->leftJoinSub(
                                        DB::table('employee_qc_assignments')
                                            ->select(
                                                'period_id',
                                                'line_number',
                                                'start_date',
                                                DB::raw('MAX(work_hours) as max_work_hours')
                                            )
                                            ->groupBy(
                                                'period_id',
                                                'line_number',
                                                'start_date'
                                            ),
                                        'max_wh',
                                        function ($join) {
                                            $join->on('max_wh.period_id', '=', 'ela.period_id')
                                                ->on('max_wh.line_number', '=', 'ela.line_number')
                                                ->on('max_wh.start_date', '=', 'ela.start_date');
                                        }
                                    )

                                    ->where('ela.period_id', $period->id)
                                    ->where('ela.npk', $employee->NPK)
                                    // FIX ROLE GANDA: hanya assignment milik role ini
                                    ->where('ela.role', $assignment->role)
                                    ->whereBetween('le.date', [$period->start_date, $period->end_date])

                                    ->select(
                                        'ela.npk',
                                        'le.line_number',
                                        'le.efficiency',
                                        'le.date',
                                        'ela.work_hours',
                                        'max_wh.max_work_hours'
                                    )

                                    ->orderBy('le.date')
                                    ->get();

                                // NOTE: reuses sewing_violations (sama seperti Line Insentif)
                                // karena belum ada tabel violations khusus QC.
                                // Cabang ini hanya menangani role operator QC
                                // (inline, endline, fqc). SPV ada di cabang CHIEF/QA di bawah.
                                $lineViolations = ($sewingViolationsByDept[$employee->ID_DEPT] ?? collect())->count();

                                foreach ($lineefficiencies as $row) {

                                    if ($tkkDate && $row->date >= $tkkDate) {
                                        continue;
                                    }

                                    if (!$isValidOvertime($row->date)) {
                                        continue;
                                    }

                                    // Cutoff di luar tier tertinggi sudah ditangani oleh
                                    // getInsentifByDefectRate() sendiri (return 0 jika
                                    // efficiency melebihi threshold terbesar), sama
                                    // seperti QcInsentifMasterController::calculateQc().
                                    $lineInsentif =
                                        $this->getInsentifByDefectRate($row->efficiency, $qcInsentifFormula) * $row->work_hours / $row->max_work_hours;

                                    $amount += $this->calculateRoleQcInsentif(
                                        $assignment->role,
                                        'qc',
                                        $lineInsentif,
                                        1,
                                        $lineViolations,
                                        $employee->violation_percentage,
                                        $qcViolationPercentage
                                    );
                                }
                            } else {

                                /*
                                |--------------------------------------------
                                | CHIEF / QA / SPV (SECTION-BASED)
                                |--------------------------------------------
                                | SPV masuk ke sini karena formula QC SPV
                                | berbasis Total QC Incentive dalam 1 Section
                                | dibagi Total Line (sama seperti Chief & QA).
                                |--------------------------------------------
                                */
                                $validRoles = ['chief', 'qa', 'qa_leader', 'spv'];

                                if (!in_array($assignment->role, $validRoles)) {
                                    continue;
                                }

                                if (in_array($assignment->role, ['qa', 'qa_leader'], true)) {

                                    /*
                                    |--------------------------------------------------------------------------
                                    | QA / QA LEADER (sama dengan QcInsentifMasterController)
                                    |--------------------------------------------------------------------------
                                    | Sumber: employee_qc_assignments dengan line_number NULL, DISTINCT per
                                    | tanggal + buyer + third_party.
                                    | - third_party terisi : qc_efficiencies tanggal + buyer + third_party tsb.
                                    | - third_party kosong : qc_efficiencies tanggal + buyer saja.
                                    |     * NPK yang memegang third_party di buyer yang sama => assignment
                                    |       kosong ikut third_party tsb (tidak dobel).
                                    |     * Buyer yang punya baris third party (MUJI): hanya baris line_number
                                    |       NULL (PQC + TENTAC).
                                    |     * Buyer tanpa third party (GAP, SUKO): baris buyer di-distinct per
                                    |       tanggal (1 defect rate per buyer).
                                    | Nominal per entry = TOTAL insentif baris distinct x faktor role
                                    | (qa 5/10, qa_leader 7/10) x potongan qc_violation PER BUYER.
                                    | QA LEADER dibagi jumlah third_party di tanggal tsb.
                                    |--------------------------------------------------------------------------
                                    */
                                    $qaRawAll = DB::table('employee_qc_assignments')
                                        ->where('npk', $employee->NPK)
                                        ->where('period_id', $period->id)
                                        ->where('role', $assignment->role)
                                        ->whereNull('line_number') // QA / QA leader: hanya assignment tanpa line_number
                                        ->whereBetween('start_date', [
                                            $period->start_date,
                                            $period->end_date
                                        ])
                                        ->select('start_date as date', 'buyer', 'third_party')
                                        ->orderBy('start_date')
                                        ->get()
                                        ->map(function ($row) {
                                            $thirdParty = trim((string) ($row->third_party ?? ''));
                                            $row->date        = substr((string) $row->date, 0, 10);
                                            $row->third_party = $thirdParty !== '' ? $thirdParty : null;
                                            $row->buyer       = trim((string) ($row->buyer ?? ''));

                                            return $row;
                                        })
                                        ->values();

                                    // FIX BUYER KOSONG: assignment tanpa buyer = berlaku untuk SEMUA buyer yang punya
                                    // data qc_efficiencies (dept qa) pada tanggal tsb (termasuk SUKO, GAP, dst).
                                    // Insentif tiap buyer dihitung terpisah lalu diakumulasi. Untuk buyer yang BUKAN
                                    // assignment eksplisit NPK ini, nominal dibagi jumlah staf QA/QA leader yang
                                    // memegang buyer itu pada tanggal tsb (staf lain + NPK ini).
                                    $qaBlank = $qaRawAll->filter(fn($row) => $row->buyer === '')->values();
                                    $qaRaw   = $qaRawAll->filter(fn($row) => $row->buyer !== '')->values();
                                    $qaShareByDateBuyer = [];

                                    if ($qaBlank->isNotEmpty()) {
                                        $qaBuyersByDate = DB::table('qc_efficiencies')
                                            ->where('period_id', $period->id)
                                            ->where('dept', 'qa')
                                            ->whereIn('date', $qaBlank->pluck('date')->unique()->values()->all())
                                            ->whereNotNull('buyer')
                                            ->where('buyer', '!=', '')
                                            ->select('date', 'buyer')
                                            ->get()
                                            ->groupBy(fn($r) => substr((string) $r->date, 0, 10))
                                            ->map(fn($rows) => $rows->pluck('buyer')
                                                ->map(fn($b) => trim((string) $b))
                                                ->unique(fn($b) => strtoupper($b))
                                                ->values());

                                        $qaOtherStaff = DB::table('employee_qc_assignments')
                                            ->where('period_id', $period->id)
                                            ->whereIn('role', ['qa', 'qa_leader'])
                                            ->where('npk', '!=', $employee->NPK)
                                            ->whereNull('line_number')
                                            ->whereNotNull('buyer')
                                            ->where('buyer', '!=', '')
                                            ->whereBetween('start_date', [$period->start_date, $period->end_date])
                                            ->select('npk', 'buyer', 'start_date')
                                            ->get()
                                            ->groupBy(fn($r) => substr((string) $r->start_date, 0, 10) . '|' . strtoupper(trim((string) $r->buyer)))
                                            ->map(fn($rows) => $rows->pluck('npk')->unique()->count());

                                        $qaThirdPartyCountByDateBuyer = DB::table('qc_efficiencies')
                                            ->where('period_id', $period->id)
                                            ->where('dept', 'qa')
                                            ->whereIn('date', $qaBlank->pluck('date')->unique()->values()->all())
                                            ->whereNotNull('third_party')
                                            ->where('third_party', '!=', '')
                                            ->select('date', 'buyer', 'third_party')
                                            ->get()
                                            ->groupBy(fn($r) => substr((string) $r->date, 0, 10) . '|' . strtoupper(trim((string) $r->buyer)))
                                            ->map(fn($rows) => $rows->pluck('third_party')
                                                ->map(fn($t) => strtoupper(trim((string) $t)))
                                                ->unique()
                                                ->count());

                                        $qaExpanded = collect();

                                        foreach ($qaBlank as $blankRow) {
                                            foreach ($qaBuyersByDate->get($blankRow->date, collect()) as $blankBuyer) {
                                                $shareKey = $blankRow->date . '|' . strtoupper($blankBuyer);

                                                $qaExpanded->push((object) [
                                                    'date'        => $blankRow->date,
                                                    'buyer'       => $blankBuyer,
                                                    'third_party' => null,
                                                    'expanded'    => true,
                                                ]);

                                                // QA LEADER memegang SELURUH buyer; buyer yang pecah >= 2 third_party pada tanggal tsb (MUJI: PQC + TENTAC)
                                                // sudah dibagi per third_party oleh staf QA masing-masing, jadi leader TIDAK dibagi jumlah staf.
                                                // Pembagi staf hanya untuk buyer tanpa pecahan third_party (SUKO, GAP, dst).
                                                $qaShareByDateBuyer[$shareKey] = ($assignment->role === 'qa_leader' && $qaThirdPartyCountByDateBuyer->get($shareKey, 0) >= 2)
                                                    ? 1
                                                    : $qaOtherStaff->get($shareKey, 0) + 1;
                                            }
                                        }

                                        // Assignment eksplisit ditaruh DULU supaya unique() mempertahankan baris eksplisit
                                        // (tidak dibagi) kalau buyer+tanggal yang sama juga muncul dari expand buyer kosong.
                                        $qaRaw = $qaRaw->concat($qaExpanded)->values();
                                    }


                                    // third_party yang dipegang NPK ini per buyer.
                                    $qaThirdPartyByBuyer = $qaRaw
                                        ->filter(fn($row) => $row->third_party !== null)
                                        ->groupBy(fn($row) => strtoupper($row->buyer))
                                        ->map(fn($rows) => $rows->pluck('third_party')
                                            ->unique(fn($tp) => strtoupper($tp))
                                            ->values());

                                    // Assignment kosong ikut third_party NPK (jika ada), lalu DISTINCT.
                                    $qaAssignments = $qaRaw
                                        ->flatMap(function ($row) use ($qaThirdPartyByBuyer) {
                                            if ($row->third_party !== null) {
                                                return [$row];
                                            }

                                            $tps = $qaThirdPartyByBuyer->get(strtoupper($row->buyer));

                                            if ($tps && $tps->isNotEmpty()) {
                                                return $tps->map(fn($tp) => (object) [
                                                    'date'        => $row->date,
                                                    'buyer'       => $row->buyer,
                                                    'third_party' => $tp,
                                                    'expanded'    => $row->expanded ?? false,
                                                ])->all();
                                            }

                                            return [$row];
                                        })
                                        ->unique(fn($row) => $row->date . '|' . strtoupper($row->buyer) . '|' . strtoupper((string) $row->third_party))
                                        ->values();

                                    if ($qaAssignments->isEmpty()) {
                                        continue;
                                    }

                                    // Semua qc_efficiencies yang dibutuhkan, sekali query.
                                    $qaEffByKey = DB::table('qc_efficiencies')
                                        ->where('period_id', $period->id)
                                        ->where('dept', 'qa')
                                        ->whereIn('date', $qaAssignments->pluck('date')->unique()->all())
                                        ->whereIn('buyer', $qaAssignments->pluck('buyer')->unique()->all())
                                        ->get()
                                        ->groupBy(fn($row) => substr((string) $row->date, 0, 10) . '|' . strtoupper(trim((string) $row->buyer)));

                                    // Buyer yang punya baris third party di periode ini (mis. MUJI).
                                    $qaBuyerHasThirdParty = DB::table('qc_efficiencies')
                                        ->where('period_id', $period->id)
                                        ->where('dept', 'qa')
                                        ->whereIn('buyer', $qaAssignments->pluck('buyer')->unique()->all())
                                        ->whereNotNull('third_party')
                                        ->where('third_party', '!=', '')
                                        ->pluck('buyer')
                                        ->mapWithKeys(fn($buyer) => [strtoupper(trim((string) $buyer)) => true]);

                                    $qaByDate = collect([]);
                                    $allLineNumbers = collect([]);

                                    foreach ($qaAssignments as $qaAssignment) {

                                        $buyerHasThirdParty = $qaBuyerHasThirdParty->has(strtoupper($qaAssignment->buyer));

                                        $effRows = $qaEffByKey->get(
                                            $qaAssignment->date . '|' . strtoupper($qaAssignment->buyer),
                                            collect()
                                        );

                                        $linesOfDay = $effRows
                                            ->filter(function ($row) use ($qaAssignment, $buyerHasThirdParty) {
                                                // third_party terisi => baris buyer + third_party tsb
                                                if ($qaAssignment->third_party !== null) {
                                                    return strcasecmp(trim((string) ($row->third_party ?? '')), $qaAssignment->third_party) === 0;
                                                }

                                                // third_party kosong, buyer punya third party (MUJI) => hanya line_number NULL
                                                if ($buyerHasThirdParty) {
                                                    return $row->line_number === null || $row->line_number === '';
                                                }

                                                // third_party kosong, buyer tanpa third party (GAP, SUKO) => semua baris buyer
                                                return true;
                                            })
                                            // DISTINCT per tanggal (+ third_party): 1 defect rate = 1 baris.
                                            ->unique(fn($row) => strtoupper(trim((string) ($row->third_party ?? ''))) . '|' . (float) $row->efficiency)
                                            ->values();

                                        if ($linesOfDay->isEmpty()) {
                                            continue;
                                        }

                                        $qaByDate->push((object) [
                                            'date'        => $qaAssignment->date,
                                            'buyer'       => $qaAssignment->buyer,
                                            'third_party' => $qaAssignment->third_party,
                                            'lines'       => $linesOfDay,
                                            'share'       => ($qaAssignment->expanded ?? false)
                                                ? ($qaShareByDateBuyer[$qaAssignment->date . '|' . strtoupper($qaAssignment->buyer)] ?? 1)
                                                : 1,
                                        ]);

                                        $allLineNumbers = $allLineNumbers->merge($linesOfDay->pluck('line_number')->filter(fn($n) => $n !== null));
                                    }

                                    if ($qaByDate->isEmpty()) {
                                        continue;
                                    }

                                    $allLineNumbers = $allLineNumbers->unique()->values()->all();

                                    // Jumlah third_party per tanggal (pembagi QA LEADER).
                                    $qaThirdPartyCountByDate = [];

                                    foreach ($qaByDate as $row) {
                                        if ($row->third_party !== null) {
                                            $qaThirdPartyCountByDate[(string) $row->date . '|' . strtoupper($row->buyer)][strtoupper($row->third_party)] = true;
                                        }
                                    }

                                    $collectionDay = collect([]);

                                    // Proses PER TANGGAL: 1 tanggal bisa punya >1 entry (beda third_party).
                                    foreach ($qaByDate->groupBy(fn($entry) => (string) $entry->date) as $entries) {

                                        $date = $entries->first()->date;

                                        if ($tkkDate && $date >= $tkkDate) {
                                            continue;
                                        }

                                        if (!$isValidOvertime($date)) {
                                            continue;
                                        }

                                        $dayAmount = 0;

                                        foreach ($entries as $entry) {

                                            $totalLineInsentif = 0;

                                            foreach ($entry->lines as $line) {
                                                // Cutoff di luar tier tertinggi sudah ditangani getInsentifByDefectRate().
                                                $totalLineInsentif +=
                                                    $this->getInsentifByDefectRate($line->efficiency, $qcInsentifFormula);
                                            }

                                            $entryAmount = $this->calculateQaQcInsentif(
                                                $assignment->role,
                                                $totalLineInsentif,
                                                $this->qcViolationPercentageByBuyer($period, $entry->buyer)
                                            );

                                            // FIX MULTI BUYER: QA LEADER dibagi jumlah third_party pada tanggal + buyer ENTRY ini
                                            // (bukan seluruh third_party di tanggal tsb), lalu hasil tiap buyer diakumulasi.
                                            if ($assignment->role === 'qa_leader') {
                                                $jumlahThirdParty = max(count($qaThirdPartyCountByDate[(string) $date . '|' . strtoupper($entry->buyer)] ?? []), 1);
                                                $entryAmount = $entryAmount / $jumlahThirdParty;
                                            }

                                            // FIX BUYER KOSONG: buyer hasil expand dibagi jumlah staf QA di buyer tsb
                                            $entryAmount = $entryAmount / max((int) ($entry->share ?? 1), 1);

                                            $dayAmount += $entryAmount;
                                        }


                                        $amount += $dayAmount;

                                        $collectionDay->push($amount);
                                    }
                                } else {

                                    $section = DB::table('sections')
                                        ->whereRaw('id = ?', [(int) $employee->SECTION])
                                        ->select('line_start', 'line_end', 'blank_line')
                                        ->first();

                                    if (!$section) {
                                        continue;
                                    }

                                    $lineStart = $section->line_start;
                                    $lineEnd   = $section->line_end;

                                    $grouped = DB::table('employee_qc_assignments as ela')
                                        ->join('qc_efficiencies as le', function ($join) {
                                            $join->on('le.period_id', '=', 'ela.period_id')
                                                ->on('le.date', '=', 'ela.start_date')
                                                ->where('le.dept', '=', 'qc');
                                        })

                                        ->where('ela.npk', $employee->NPK)
                                        ->where('ela.period_id', $period->id)
                                        // FIX ROLE GANDA: hanya tanggal assignment role ini (chief/spv)
                                        ->where('ela.role', $assignment->role)

                                        ->whereBetween('ela.start_date', [
                                            $period->start_date,
                                            $period->end_date
                                        ])

                                        ->whereBetween('le.line_number', [
                                            $lineStart,
                                            $lineEnd
                                        ])

                                        ->select(
                                            'le.date'
                                        )

                                        ->groupBy(
                                            'le.date'
                                        )

                                        ->orderBy('le.date')
                                        ->get();

                                    // NOTE: reuses sewing_violations (sama seperti Line Insentif)
                                    // karena belum ada tabel violations khusus QC.
                                    $lineViolations = $countSewingViolationsForLineRange($lineStart, $lineEnd);

                                    $collectionDay = collect([]);
                                    $collectionLines = collect([]);

                                    // jumlahLine = panjang range section (lineEnd -
                                    // lineStart + 1), sama seperti
                                    // QcInsentifMasterController::calculateQc() —
                                    // BUKAN COUNT(DISTINCT line_number) dari
                                    // qc_efficiencies (yang bisa lebih kecil dari
                                    // panjang range kalau ada line tanpa data).
                                    // Pembagi = jumlah line di range section dikurangi sections.blank_line
                                    // (mis. 67-78 => 12; blank 72 => 11; blank 72,74 => 10), sama seperti QcInsentifMasterController.
                                    $jumlahLine = $this->qcSectionLineCount($lineStart, $lineEnd, $section->blank_line ?? null);

                                    foreach ($grouped as $day) {

                                        if ($tkkDate && $day->date >= $tkkDate) {
                                            continue;
                                        }

                                        if (!$isValidOvertime($day->date)) {
                                            continue;
                                        }

                                        $lines = DB::table('qc_efficiencies')
                                            ->where('period_id', $period->id)
                                            ->where('dept', 'qc')
                                            ->where('date', $day->date)
                                            ->whereBetween('line_number', [$lineStart, $lineEnd])
                                            ->get();

                                        $totalLineInsentif = 0;

                                        foreach ($lines as $line) {

                                            // Cutoff di luar tier tertinggi sudah
                                            // ditangani oleh getInsentifByDefectRate()
                                            // sendiri, sama seperti controller.
                                            $totalLineInsentif +=
                                                $this->getInsentifByDefectRate($line->efficiency, $qcInsentifFormula);

                                            if ($totalLineInsentif <= 0) {
                                                continue;
                                            }

                                            $collectionLines->push($totalLineInsentif);
                                        }

                                        // CHIEF / SPV: (total insentif semua line section / jumlah line) x faktor role
                                        // (chief 7/10, spv 5/10), lalu dipotong qc_violation. Sama dengan controller.
                                        $amount += $this->calculateChiefSpvQcInsentif(
                                            $assignment->role,
                                            $totalLineInsentif,
                                            $jumlahLine,
                                            $qcViolationPercentage
                                        );

                                        $collectionDay->push($amount);
                                    }
                                }
                            }
                        }
                    } else if ($component->code === 'pad_insentif') {
                        // Disamakan dengan PadInsentifMasterController::check()+calculatePad():
                        // 1) Hanya karyawan dengan TKK kosong atau TKK di dalam periode
                        //    (controller: whereNull(TKK) OR TKK BETWEEN start & end).
                        // 2) Hanya role yang terdaftar di insentif_role_formulas
                        //    (controller: joinSub insentif_role_formulas).
                        // 3) Dihitung SEKALI PER role milik NPK ini di pad_efficiencies
                        //    periode ini (assignment difilter per role), lalu dijumlah
                        //    tanpa pembulatan (controller: mergeInsentifByNpk).
                        $amount = 0;

                        $padTkkOk = empty($employee->TKK)
                            || (
                                Carbon::parse($employee->TKK)->format('Y-m-d') >= Carbon::parse($period->start_date)->format('Y-m-d')
                                && Carbon::parse($employee->TKK)->format('Y-m-d') <= Carbon::parse($period->end_date)->format('Y-m-d')
                            );

                        if ($padTkkOk) {
                            $padRolesForNpk = DB::table('pad_efficiencies')
                                ->where('period_id', $period->id)
                                ->where('npk', $employee->NPK)
                                ->whereIn('role', function ($q) {
                                    $q->select('role')->from('insentif_role_formulas');
                                })
                                ->pluck('role')
                                ->filter()
                                // Case/trailing-space insensitive, sama seperti DISTINCT +
                                // collation SQL Server di controller.
                                ->unique(fn($r) => mb_strtolower(trim($r)));

                            foreach ($padRolesForNpk as $padRole) {
                                $amount += (float) $this->calculatePadFromController(
                                    $employee,
                                    $period,
                                    $padInsentifFormula,
                                    $padRole,
                                    $isValidPadOvertime
                                );
                            }
                        }
                    } else if ($component->code === 'line_jumper_insentif') {
                        // Disamakan dengan LineJumperInsentifMasterController::check():
                        // 1) Hanya karyawan dengan TKK kosong atau TKK di dalam periode.
                        // 2) Jumlah operasi unik per NPK dari line_jumper_operations.
                        // 3) Tier dari payroll_components, dipotong qc_violation
                        //    (formula role jumper), lalu dibulatkan (round komponen di bawah).
                        // 4) Tidak masuk (MA/P1 di overtimes): 1x => insentif dipotong 50%, 2x atau lebih => 0.
                        $amount = 0;

                        $jumperTkkOk = empty($employee->TKK)
                            || (
                                Carbon::parse($employee->TKK)->format('Y-m-d') >= Carbon::parse($period->start_date)->format('Y-m-d')
                                && Carbon::parse($employee->TKK)->format('Y-m-d') <= Carbon::parse($period->end_date)->format('Y-m-d')
                            );

                        $jumperTotalOperation = $lineJumperOperationCounts[mb_strtoupper(trim((string) $employee->NPK))] ?? 0;

                        if ($jumperTkkOk && $jumperTotalOperation > 0) {
                            $amount = $this->calculateLineJumperInsentif(
                                $jumperTotalOperation,
                                $lineJumperInsentifFormula,
                                $lineJumperRoleFormula,
                                $qcViolationPercentage,
                                $lineJumperMangkirCounts[mb_strtoupper(trim((string) $employee->NPK))] ?? 0
                            );
                        }
                    } else if ($component->code === 'cutting_insentif') {
                        // Disamakan dengan CuttingInsentifMasterController::check()+
                        // calculateCutting(): dipanggil SEKALI PER role yang benar-benar
                        // dimiliki NPK ini di employee_cutting_assignments periode ini,
                        // lalu dijumlah — bukan setiap baris efisiensi dikali setiap role
                        // (bug lama: kalau NPK punya >1 role, tiap efisiensi ikut dihitung
                        // ulang untuk role lain juga sehingga amount jadi berlipat).
                        // Disamakan dengan CuttingInsentifMasterController::check():
                        // 1) Hanya karyawan dengan TKK kosong atau TKK di dalam periode
                        //    (controller: whereNull(TKK) OR TKK BETWEEN start & end).
                        // 2) Hanya role yang terdaftar di insentif_role_formulas
                        //    (controller: joinSub insentif_role_formulas).
                        // 3) Dibulatkan per role sebelum dijumlah
                        //    (controller: round per baris, lalu mergeInsentifByNpk).
                        $amount = 0;

                        $cuttingTkkOk = empty($employee->TKK)
                            || (
                                Carbon::parse($employee->TKK)->format('Y-m-d') >= Carbon::parse($period->start_date)->format('Y-m-d')
                                && Carbon::parse($employee->TKK)->format('Y-m-d') <= Carbon::parse($period->end_date)->format('Y-m-d')
                            );

                        if ($cuttingTkkOk) {
                            $rolesForNpk = DB::table('employee_cutting_assignments')
                                ->where('period_id', $period->id)
                                ->where('npk', $employee->NPK)
                                ->whereIn('role', function ($q) {
                                    $q->select('role')->from('insentif_role_formulas');
                                })
                                ->pluck('role')
                                ->filter()
                                // Case/trailing-space insensitive, sama seperti DISTINCT +
                                // collation SQL Server di controller. Tanpa ini 'fushing' &
                                // 'FUSHING' dianggap 2 role berbeda oleh PHP sehingga
                                // dihitung 2x (double count).
                                ->unique(fn($r) => mb_strtolower(trim($r)));

                            foreach ($rolesForNpk as $roleForNpk) {
                                $roleAmount = round((float) $this->calculateCuttingFromController(
                                    $employee,
                                    $period,
                                    $cuttingInsentifFormula,
                                    $roleForNpk
                                ), 0);

                                if ($roleAmount <= 0) continue;

                                $amount += $roleAmount;
                            }
                        }
                    } else if ($component->code === 'heat_insentif') {

                        // Disamakan dengan HeatInsentifMasterController::check():
                        // dihitung per baris (role) milik NPK ini, dibulatkan, yang
                        // <= 0 dilewati, lalu dijumlah (mergeInsentifByNpk).
                        $amount = 0;

                        $heatRows = $heatEmployeeRows->get(
                            mb_strtoupper(trim((string) $employee->NPK)),
                            collect()
                        );

                        foreach ($heatRows as $heatRow) {
                            $roleAmount = round((float) $this->calculateHeatFromController(
                                $heatRow,
                                $period,
                                $heatInsentifFormula,
                                $heatRow->role
                            ), 0);

                            if ($roleAmount <= 0) continue;

                            $amount += $roleAmount;
                        }
                    } else {
                        $amount = $this->evaluateFormula($component->formula, $results, $inputVariables);
                    }
                }

                // 🔹 PERBAIKAN: bulatkan setiap komponen
                $amount = round((float) $amount, 0);

                /*
                |--------------------------------------------------------------------------
                | GUARD: absence_deduction TIDAK BOLEH NEGATIF
                |--------------------------------------------------------------------------
                | absence_deduction adalah komponen bertipe "deduction" yang secara
                | semantik selalu diperlakukan sebagai nilai yang DIKURANGKAN dari
                | grandTotal (lihat blok "if earning / else deduction" di bawah:
                | $grandTotal -= $amount).
                |
                | Kalau formula-nya menghasilkan angka NEGATIF (mis. -500000), maka
                | $grandTotal -= (-500000) akan menjadi $grandTotal + 500000 —
                | tanda minus ketemu minus jadi PLUS, sehingga gaji malah naik alih-
                | alih dipotong (mis. 1000000 - (-500000) = 1500000, padahal
                | seharusnya tetap 1000000 / tidak dipotong).
                |
                | Fix: kalau absence_deduction hasilnya negatif, jangan dihitung —
                | anggap 0, supaya tidak terbalik jadi penambahan.
                |--------------------------------------------------------------------------
                */
                // if ($component->code === 'absence_deduction' && $amount < 0) {
                //     $amount = 0;
                // }

                $results[$component->code] = $amount;

                if ($component->type === 'earning') {
                    $grandTotal += $amount;
                } else {
                    $grandTotal -= $amount;
                }
            }

            $grandTotal = round($grandTotal, 0);

            $componentsWithType = [];
            foreach ($results as $code => $amount) {
                $componentsWithType[$code] = [
                    'amount' => $amount,
                    'type'   => $componentTypeMap[$code] ?? null,
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | OVERRIDE BASIC_SALARY UNTUK EXPAT + DAILY
            |--------------------------------------------------------------------------
            | Jika karyawan expat & daily, nilai yang disimpan ke components
            | (dan otomatis ikut ke payroll_run_details.components) untuk
            | basic_salary diganti pakai salary_daily_contract, bukan hasil
            | formula/basic_salary hasil kalkulasi biasa. total_salary /
            | $grandTotal TIDAK diubah — hanya representasi nilai basic_salary
            | yang disimpan di kolom components.
            |--------------------------------------------------------------------------
            */
            if ($salaryDailyContract !== null && isset($componentsWithType['basic_salary'])) {
                $componentsWithType['basic_salary']['amount'] = $salaryDailyContract;
            }

            if (!$isCheck) {
                $batchSize = 250;
                $payrollRunDetailRows[] = [
                    'run_id'        => $run->id,
                    'employee_npk'  => $employee->NPK,
                    'employee_name' => $employee->NAMA_KARYAWAN,
                    'employee_dept' => $employee->payroll_dept,
                    'components' => json_encode($componentsWithType),
                    'total_salary'  => $grandTotal,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ];

                // Flush batch insert tiap 500 baris supaya tidak terlalu besar
                // dalam satu query, sambil tetap jauh lebih sedikit query
                // dibanding insert satu-satu seperti sebelumnya.
                if (count($payrollRunDetailRows) >= $batchSize) {
                    PayrollRunDetail::insert($payrollRunDetailRows);
                    $payrollRunDetailRows = [];
                }
            }

            $totalPayroll += $grandTotal;

            if ($isCheck) {
                $payrollResults[] = [
                    'is_contract' => Str::ucfirst(Str::lower($employee->type)) === 'Contract' ? 1 : 0,
                    'is_daily'    => Str::ucfirst(Str::lower($employee->type)) === 'Daily' ? 1 : 0,
                    'is_expat'       => $employee->IS_EXPAT == '1' ? 1 : 0,
                    'salary_daily_contract' => $salaryDailyContract,
                    'absence_days_asli'   => (float) $absenceDaysRaw,
                    'absence_days'   => (float) $absenceDays,
                    'br_days_auto'   => (float) $autoBrDays,
                    'out_days_auto'  => (float) $autoOutDays,
                    'sick_days'   => (float) $employee->sick_days,
                    'count_days'    => $count_days,
                    'meal_days'     => (float) $mealDays,
                    'first_kurs'    => (float) $firstKurs,
                    'type' => Str::ucfirst(Str::lower($employee->type)),
                    'dept' => $employee->DEPARTEMENT,
                    'id_dept' => $employee->ID_DEPT,
                    'employee_dept' => $employee->payroll_dept,
                    'tmk' => $employee->TMK,
                    'period_start'  => $periodStart,
                    'period_end'  => $periodEnd,
                    'tkk' => $employee->TKK,
                    'late_summary' => $employee->total_telat,
                    'violation_percentage' => (float) $employee->violation_percentage,
                    'total_ijin'     => (float) $employee->total_ijin_minutes,
                    'night_shift_count' => (float) $employee->night_shift_count,
                    'is_sewing'       => $employee->IS_SEWING == '1' ? 1 : 0,
                    'is_staff'       => $employee->IS_STAFF == '1' ? 1 : 0,
                    'bpjskesex' => $employee->percentkes === null ? 1 : (float) $employee->percentkes,
                    'bpjsketex' => (float) $employee->percentket,
                    'is_excepkes'  => $employee->is_excepkes === null ? 0 : (float) $employee->is_excepkes,
                    'is_exceptk'  => $employee->is_exceptk === null ? 0 : (float) $employee->is_exceptk,
                    'percentage'     => (float) $employee->percentage,
                    'tkk_month' => $tkk ? $tkk->month : null,
                    'tmk_month' => $tmk ? $tmk->month : null,
                    'bpjs_base' => (
                        ($employee->IS_STAFF == '1' || $employee->IS_EXPAT == '1')
                        ? (
                            Str::ucfirst(Str::lower($employee->type)) === 'Contract'
                            ? ((float) $employee->salary)
                            : ((float) $employee->salary)
                            // Str::ucfirst(Str::lower($employee->type)) === 'Contract'
                            // ? (float) $employee->salary
                            // : ((float) $employee->daily_salary * (float) $count_days)
                        )
                        : (
                            (
                                Str::ucfirst(Str::lower($employee->type)) === 'Contract'
                                ? (float) $employee->salary
                                : ((float) $employee->daily_salary * (float) $count_days)
                            )
                            + (float) $employee->allowance
                        )
                    ),
                    'bpjsjpex' => $employee->IS_EXPAT == '1' ? 0 : 1,
                    'bpjsjhtex' => 2,
                    // BARU — dipakai formula bpjs_kesehatan untuk aturan cut-off tanggal 20
                    'tkk_in_period' => $isTkkInPeriod,
                    'tkk_day'        => $tkk ? (float) $tkk->day : 0,
                    'has_tkk'        => $tkk ? 1 : 0,
                    // BARU — dipakai formula pinalty_deduction (karyawan SPD)
                    'is_spd'         => $isSpdPinalty,
                    'is_agreement_signed' => $isAgreementSigned,
                    'pinalty_salary' => (float) $employee->salary,
                    'pinalty_months' => (float) $pinaltyMonths,
                    'pinalty_days'   => (float) $pinaltyDays,
                    'employee_npk'  => $employee->NPK,
                    'employee_name' => $employee->NAMA_KARYAWAN,
                    'tanggungan' => $employee->TANGGUNGAN,
                    'keterangan' => $employee->KETERANGAN,
                    'components' => $componentsWithType,
                    'payroll_adjustment_details' => ($payrollAdjustmentDetails[$employee->NPK] ?? collect())
                        ->values(),

                    'payroll_adjustment_total' => (float) $employee->adjusment,
                    'overtime_details' => ($overtimeDetails[$employee->NPK] ?? collect())
                        ->values(),
                    'late_details' => ($lateDetails[$employee->NPK] ?? collect())
                        ->values(),
                    'ijin_details' => ($ijinDetails[$employee->NPK] ?? collect())->values(),
                    'night_shift_details' => ($nightShiftDetails[$employee->NPK] ?? collect())
                        ->values(),
                    // Detail komponen Pinalty Deduction (untuk modal di blade).
                    // Nominal DIAMBIL dari hasil evaluasi formula payroll_components
                    // (code pinalty_deduction) di $results, bukan dihitung ulang di sini.
                    'pinalty_details' => $isSpdPinalty
                        ? [[
                            'NPK'             => $employee->NPK,
                            'NAMA_KARYAWAN'   => $employee->NAMA_KARYAWAN,
                            'basic_salary'    => (float) $employee->salary,
                            'contract_months' => (int) $pinaltyMonths,
                            'contract_days'   => (int) $pinaltyDays,
                            'pinalty_amount'  => (float) ($results['pinalty_deduction'] ?? 0),
                        ]]
                        : [],
                    'total_salary'  => $grandTotal
                ];
            }
        }

        // Flush sisa baris yang belum mencapai batch size 500
        if (!$isCheck && !empty($payrollRunDetailRows)) {
            PayrollRunDetail::insert($payrollRunDetailRows);
            $payrollRunDetailRows = [];
        }

        if (!$isCheck) {
            $run->update([
                'employee_count' => $employees->count(),
                'total_payroll'  => round($totalPayroll, 0),
                'progress'       => 100,
                'status'         => 'Payroll calculation completed'
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | CREATE APPROVAL PAYROLL
        |--------------------------------------------------------------------------
        */

        if (!$isCheck) {
            $existsApprove = PayrollApprove::where('payroll_run_id', $run->id)->exists();

            if (!$existsApprove) {
                $settings = PayrollSetting::where('component', 'payroll')->get();

                if ($settings->count() > 0) {
                    $approvals = $settings->pluck('approval')->toArray();

                    $progress = collect($approvals)->map(function ($npk) {
                        $npkList = is_array($npk) ? $npk : json_decode($npk, true);
                        if (!is_array($npkList)) $npkList = [$npk];
                        $statusList = array_fill(0, count($npkList), 'waiting');
                        return [
                            'npk' => json_encode($npkList),
                            'status' => json_encode($statusList)
                        ];
                    })->values();

                    PayrollApprove::create([
                        'payroll_run_id' => $run->id,
                        'approval'       => $approvals,
                        'progress'       => $progress,
                        'approved_at'    => [],
                        'status'         => 'pending'
                    ]);
                }
            }

            DB::transaction(function () use ($periodStart, $periodEnd, $overtimeDetails) {

                /*
                |----------------------------------------------------------------
                | SYNC overtimes_payroll (UPDATE OR CREATE)
                |----------------------------------------------------------------
                | Sebelumnya JUMLAH_JAM_LEMBUR & OVERTIME_DATE di-copy langsung
                | dari tabel `overtimes` (delete lalu insertUsing). Sekarang
                | overtime_hours & special_overtime_hours sudah TIDAK lagi
                | berasal dari tabel `overtimes`, melainkan hasil kalkulasi
                | attendance (att_log) yang sudah tersedia di $overtimeDetails
                | (lihat $overtimeMergedSql di atas).
                |
                | Kolom identitas (NAMA_KARYAWAN, BAGIAN, DAY, DEPT_GROUP) tetap
                | bersumber dari tabel `overtimes` seperti sebelumnya. Kolom
                | JUMLAH_JAM_LEMBUR asli dari `overtimes` HANYA dipakai sebagai
                | penentu boleh/tidaknya baris ini di-update:
                | - null ATAU angka -> boleh di-update, nilainya diganti dengan
                |   (overtime_hours + special_overtime_hours) dari $overtimeDetails.
                | - string kode (MA, CT, BR, OUT, P1, H, SD, dll) -> SKIP, baris
                |   tidak disentuh sama sekali (data manual tetap dipertahankan).
                |----------------------------------------------------------------
                */

                // Index $overtimeDetails (grouped by NPK) menjadi lookup
                // "NPK|Y-m-d" -> row, supaya pencarian per source row O(1).
                $overtimeDetailsByKey = [];
                foreach ($overtimeDetails as $npk => $rows) {
                    foreach ($rows as $ot) {
                        $key = $npk . '|' . Carbon::parse($ot->OVERTIME_DATE)->toDateString();
                        $overtimeDetailsByKey[$key] = $ot;
                    }
                }

                $sourceOvertimes = DB::table('overtimes')
                    ->select(
                        'NPK',
                        'NAMA_KARYAWAN',
                        'BAGIAN',
                        'OVERTIME_DATE',
                        'JUMLAH_JAM_LEMBUR',
                        'DAY',
                        'DEPT_GROUP',
                    )
                    ->whereBetween('OVERTIME_DATE', [$periodStart, $periodEnd])
                    ->get();

                $now = Carbon::now();

                foreach ($sourceOvertimes as $source) {

                    $originalLembur = $source->JUMLAH_JAM_LEMBUR;

                    // String kode (MA, CT, BR, OUT, P1, H, SD, dll) -> skip,
                    // jangan update baris ini sama sekali.
                    if ($originalLembur !== null && $originalLembur !== '' && !is_numeric($originalLembur)) {
                        continue;
                    }

                    $dateKey = $source->NPK . '|' . Carbon::parse($source->OVERTIME_DATE)->toDateString();
                    $detail  = $overtimeDetailsByKey[$dateKey] ?? null;

                    $jumlahJamLembur = $detail
                        ? ((float) ($detail->overtime_hours ?? 0) + (float) ($detail->special_overtime_hours ?? 0))
                        : 0;

                    $existing = DB::table('overtimes_payroll')
                        ->where('NPK', $source->NPK)
                        ->where('OVERTIME_DATE', $source->OVERTIME_DATE)
                        ->first();

                    if ($existing) {
                        DB::table('overtimes_payroll')
                            ->where('NPK', $source->NPK)
                            ->where('OVERTIME_DATE', $source->OVERTIME_DATE)
                            ->update([
                                'NAMA_KARYAWAN'     => $source->NAMA_KARYAWAN,
                                'BAGIAN'            => $source->BAGIAN,
                                'JUMLAH_JAM_LEMBUR' => $jumlahJamLembur,
                                'DAY'               => $source->DAY,
                                'DEPT_GROUP'        => $source->DEPT_GROUP,
                                'updated_at'        => $now,
                            ]);
                    } else {
                        DB::table('overtimes_payroll')->insert([
                            'NPK'               => $source->NPK,
                            'NAMA_KARYAWAN'     => $source->NAMA_KARYAWAN,
                            'BAGIAN'            => $source->BAGIAN,
                            'OVERTIME_DATE'     => $source->OVERTIME_DATE,
                            'JUMLAH_JAM_LEMBUR' => $jumlahJamLembur,
                            'created_at'        => $now,
                            'updated_at'        => $now,
                            'DAY'               => $source->DAY,
                            'DEPT_GROUP'        => $source->DEPT_GROUP,
                        ]);
                    }
                }
            });
        }
        if ($isCheck) {
            return $payrollResults;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PINALTY SPD — SISA KONTRAK
    |--------------------------------------------------------------------------
    | Menghitung sisa kontrak dari TKK sampai end_date kontrak aktif.
    |
    | - Bulan "genap" (cut off) jatuh setiap tanggal end_date kontrak, dihitung
    |   MUNDUR dari end_date. Contoh end_date 2027-05-07 => cut off tiap
    |   tanggal 7 (07 Mei, 07 Apr, 07 Mar, dst).
    | - sisa_bulan = jumlah cut off penuh antara TKK dan end_date.
    | - sisa_hari  = selisih hari kalender (weekend & libur ikut dihitung)
    |                dari TKK ke cut off terdekat setelah TKK.
    | - TKK dianggap hari pertama tidak bekerja (konsisten dengan hitungan OUT).
    |
    | Contoh: TKK 2026-10-20, end_date 2027-05-07
    |   cut off: 07 Nov, 07 Des, 07 Jan, 07 Feb, 07 Mar, 07 Apr, 07 Mei = 6 bulan
    |   sisa hari: 20 Okt -> 07 Nov = 18 hari
    |
    | @return array [sisa_bulan, sisa_hari]
    */
    private function calculateContractRemaining(Carbon $tkk, Carbon $contractEnd): array
    {
        $tkk = $tkk->copy()->startOfDay();
        $end = $contractEnd->copy()->startOfDay();

        if ($tkk->gte($end)) {
            return [0, 0];
        }

        $months = 0;
        $anchor = $end->copy();

        while (true) {
            // subMonthsNoOverflow dari end_date (bukan iteratif) supaya hari
            // cut off tetap konsisten, mis. end_date tgl 31 -> 28/29 Feb.
            $prev = $end->copy()->subMonthsNoOverflow($months + 1);

            if ($prev->lt($tkk)) {
                break;
            }

            $months++;
            $anchor = $prev;
        }

        $days = (int) floor(abs($tkk->diffInDays($anchor)));

        return [$months, $days];
    }

    private function evaluateFormula($formula, $results, $inputVariables)
    {
        $variables = array_merge($inputVariables, $results);

        foreach ($variables as $key => $value) {
            $formula = preg_replace('/\b' . $key . '\b/', $value, $formula);
        }

        try {
            return eval("return $formula;");
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | HELPER SEWING INSENTIF (SAMA DENGAN LineInsentifMasterController)
    |--------------------------------------------------------------------------
    | - workHoursRatio : rasio jam kerja operator / SPV. SPV yang jam kerjanya
    |   >= SPV_FULL_DAY_MIN_HOURS tidak dipotong (dihitung penuh).
    | - whereLineHasOperator / activeLineEfficiencies : hanya line yang benar-
    |   benar jalan (ada operator/SPV pada tanggal tsb) yang ikut dihitung
    |   untuk chief / mekanik / mekanik_leader / section_head.
    */
    private const SPV_FULL_DAY_MIN_HOURS = 8;

    private function workHoursRatio($role, $workHours, $maxWorkHours)
    {
        $workHours    = (float) $workHours;
        $maxWorkHours = (float) $maxWorkHours;

        if ($maxWorkHours <= 0) {
            return 1;
        }

        if (strtolower((string) $role) === 'supervisor' && $workHours >= self::SPV_FULL_DAY_MIN_HOURS) {
            return 1;
        }

        return $workHours / $maxWorkHours;
    }

    private function whereLineHasOperator($query)
    {
        return $query->whereExists(function ($sub) {
            $sub->select(DB::raw(1))
                ->from('employee_line_assignments as opr')
                ->whereColumn('opr.period_id', 'le.period_id')
                ->whereColumn('opr.line_number', 'le.line_number')
                ->whereColumn('opr.start_date', 'le.date')
                ->whereIn('opr.role', ['operator', 'supervisor']);
        });
    }

    private function activeLineEfficiencies($periodId, $lineStart, $lineEnd)
    {
        $query = DB::table('line_efficiencies as le')
            ->where('le.period_id', $periodId)
            ->whereBetween('le.line_number', [$lineStart, $lineEnd]);

        return $this->whereLineHasOperator($query);
    }

    private function getInsentifByEfficiency($efficiency, $rules)
    {
        krsort($rules);

        foreach ($rules as $threshold => $value) {
            if ($efficiency >= $threshold) {
                return $value;
            }
        }

        return 0;
    }

    /*
    |--------------------------------------------------------------------------
    | QC: arah tier terbalik dari sewing — makin KECIL defect rate makin
    | BESAR insentif. Formula qc_insentif dibaca sebagai upper-bound tiap
    | tier, jadi harus ascending + "<=".
    |--------------------------------------------------------------------------
    */
    private function getInsentifByDefectRate($efficiency, $rules)
    {
        ksort($rules);

        foreach ($rules as $threshold => $value) {
            if ($efficiency <= $threshold) {
                return $value;
            }
        }

        return 0;
    }

    /*
    |--------------------------------------------------------------------------
    | QC VIOLATION PER BUYER (qc_violations) - sama dengan QcInsentifMasterController
    |--------------------------------------------------------------------------
    | Jika tabel qc_violations punya kolom `buyer`, baris dengan buyer kosong
    | berlaku untuk semua buyer dan baris ber-buyer hanya untuk buyer tsb.
    | Tanpa kolom `buyer` => total percentage periode.
    */
    private array $qcViolationBuyerCache = [];

    private function qcViolationPercentageByBuyer($period, $buyer = null): float
    {
        $periodId = is_object($period) ? $period->id : $period;
        $buyerKey = strtoupper(trim((string) $buyer));
        $cacheKey = $periodId . '|' . $buyerKey;

        if (isset($this->qcViolationBuyerCache[$cacheKey])) {
            return $this->qcViolationBuyerCache[$cacheKey];
        }

        $query = DB::table('qc_violations')->where('period_id', $periodId);

        if (Schema::hasColumn('qc_violations', 'buyer')) {
            $query->where(function ($q) use ($buyerKey) {
                $q->whereNull('buyer')
                    ->orWhere('buyer', '')
                    ->orWhereRaw('UPPER(buyer) = ?', [$buyerKey]);
            });
        }

        return $this->qcViolationBuyerCache[$cacheKey] = min(100, max(0, (float) $query->sum('percentage')));
    }

    /*
    |--------------------------------------------------------------------------
    | JUMLAH LINE SECTION (pembagi CHIEF / SPV QC)
    |--------------------------------------------------------------------------
    | Jumlah line = (line_end - line_start + 1) dikurangi line yang tercantum di
    | sections.blank_line (satu atau beberapa nilai, dipisah koma / spasi / titik koma).
    | Hanya blank line yang berada di dalam range section yang dihitung (distinct).
    | Contoh: 67-78 => 12; blank 72 => 11; blank 72,74 => 10.
    | Sama seperti QcInsentifMasterController.
    */
    private array $qcSectionLineCountCache = [];

    private function qcSectionLineCount($lineStart, $lineEnd, $blankLine = null): int
    {
        $lineStart = (int) $lineStart;
        $lineEnd   = (int) $lineEnd;
        $blankKey  = trim((string) $blankLine);
        $cacheKey  = $lineStart . '-' . $lineEnd . '|' . $blankKey;

        if (isset($this->qcSectionLineCountCache[$cacheKey])) {
            return $this->qcSectionLineCountCache[$cacheKey];
        }

        $blanks = [];
        if ($blankKey !== '') {
            foreach (preg_split('/[\s,;]+/', $blankKey, -1, PREG_SPLIT_NO_EMPTY) as $b) {
                if (is_numeric($b)) {
                    $n = (int) $b;
                    if ($n >= $lineStart && $n <= $lineEnd) {
                        $blanks[$n] = true;
                    }
                }
            }
        }

        $count = max(($lineEnd - $lineStart + 1) - count($blanks), 1);

        return $this->qcSectionLineCountCache[$cacheKey] = $count;
    }

    /*
    |--------------------------------------------------------------------------
    | INSENTIF QA / QA LEADER QC
    |--------------------------------------------------------------------------
    | qa        : (total * 5 / 10) * ((100 - qc_violation) / 100)
    | qa_leader : (total * 7 / 10) * ((100 - qc_violation) / 100)
    */
    private function calculateQaQcInsentif($role, $totalLineInsentif, $qcViolation = 0)
    {
        return $this->evaluateQcRoleFormula($role, $totalLineInsentif, 1, $qcViolation, fn() => $totalLineInsentif
            * ($role === 'qa_leader' ? 0.7 : 0.5)
            * ((100 - (float) ($qcViolation ?? 0)) / 100));
    }

    /*
    |--------------------------------------------------------------------------
    | INSENTIF CHIEF / SPV QC
    |--------------------------------------------------------------------------
    | chief : ((total / jumlahLine) * 7 / 10) * ((100 - qc_violation) / 100)
    | spv   : ((total / jumlahLine) * 5 / 10) * ((100 - qc_violation) / 100)
    */
    private function calculateChiefSpvQcInsentif($role, $totalLineInsentif, $jumlahLine, $qcViolation = 0)
    {
        $jumlahLine = max((int) $jumlahLine, 1);

        return $this->evaluateQcRoleFormula($role, $totalLineInsentif, $jumlahLine, $qcViolation, fn() => ($totalLineInsentif / $jumlahLine)
            * ($role === 'chief' ? 0.7 : 0.5)
            * ((100 - (float) ($qcViolation ?? 0)) / 100));
    }

    private function evaluateQcRoleFormula($role, $totalLineInsentif, $jumlahLine, $qcViolation, callable $fallback)
    {
        $formula = Cache::remember(
            "insentif_formula_qc_{$role}",
            300,
            function () use ($role) {
                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', 'qc')
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $fallback();
        }

        $formula = strtr($formula, array_map(fn($v) => (string) $v, [
            'totalLineInsentif' => $totalLineInsentif,
            'jumlahLine'        => $jumlahLine,
            'qc_violation'      => (float) ($qcViolation ?? 0),
            'insentif'          => $totalLineInsentif,
        ]));

        try {
            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {
            return $fallback();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ROLE QC OPERATOR (inline / endline / fqc)
    |--------------------------------------------------------------------------
    | Disalin 1:1 dari QcInsentifMasterController::calculateRoleQcInsentif().
    | Rumus role dept 'qc' di insentif_role_formulas dievaluasi; jika tidak ada
    | rumus, nominal dikembalikan apa adanya (tanpa potongan qc_violation).
    */
    private function calculateRoleQcInsentif(
        $role,
        $dept,
        $totalLineInsentif,
        $jumlahLine,
        $violationsCount,
        $employeeViolations,
        $qcViolation = 0,
    ) {

        $jumlahLine = max($jumlahLine, 1);

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $totalLineInsentif;
        }

        $variables = [
            'totalLineInsentif' => $totalLineInsentif,
            'jumlahLine'        => $jumlahLine,
            'violationsCount'   => $violationsCount ?? 0,
            'violation_percentage' => $employeeViolations ?? 0,
            'qc_violation'      => $qcViolation ?? 0,
            'insentif'          => $totalLineInsentif,
        ];

        $formula = strtr($formula, array_map(fn($v) => (string) $v, $variables));

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalLineInsentif;
        }
    }

    private function calculateRoleSewingInsentif(
        $role,
        $dept,
        $totalLineInsentif,
        $jumlahLine,
        $violationsCount,
        $employeeViolations,
        $qcViolation = 0
    ) {

        $jumlahLine = max($jumlahLine, 1);

        // QC: nominal dasar langsung dipotong qc_violations (persen), rumus role
        // di insentif_role_formulas (dept 'qc') tidak dievaluasi.
        if ($dept === 'qc') {
            return $totalLineInsentif * ((100 - ($qcViolation ?? 0)) / 100);
        }

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $totalLineInsentif;
        }

        $variables = [
            'totalLineInsentif' => $totalLineInsentif,
            'jumlahLine'        => $jumlahLine,
            'violationsCount'   => $violationsCount ?? 0,
            'violation_percentage' => $employeeViolations ?? 0,
            // Variable khusus formula role QC (dept 'qc'):
            // - qc_violation : persentase potongan dari tabel qc_violations
            // - insentif     : alias totalLineInsentif (dipakai role operator QC)
            'qc_violation'      => $qcViolation ?? 0,
            'insentif'          => $totalLineInsentif,
        ];

        // strtr() mengganti dari key terpanjang dan tidak me-scan ulang hasil
        // penggantian, jadi 'totalLineInsentif' tidak bentrok dengan 'insentif'.
        $formula = strtr($formula, array_map(fn($v) => (string) $v, $variables));

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalLineInsentif;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | LINE JUMPER INSENTIF (COPY LineJumperInsentifMasterController)
    |--------------------------------------------------------------------------
    | Tier {"3":450000,"4":600000,"5":750000}: 5 atau lebih => 750.000,
    | 4 => 600.000, 3 => 450.000, kurang dari 3 => 0.
    */
    private function getLineJumperInsentifByOperation(int $totalOperation, array $tiers)
    {
        krsort($tiers, SORT_NUMERIC);

        foreach ($tiers as $threshold => $value) {
            if ($totalOperation >= (int) $threshold) {
                return $value;
            }
        }

        return 0;
    }

    private function calculateLineJumperInsentif(int $totalOperation, array $tiers, ?string $roleFormula, float $qcViolation, int $mangkirCount = 0)
    {
        $insentif = (float) $this->getLineJumperInsentifByOperation($totalOperation, $tiers);

        // Tidak masuk (MA/P1 di overtimes): 2x atau lebih => 0, 1x => dipotong 50%
        if ($mangkirCount >= 2) {
            return 0;
        }

        if ($mangkirCount === 1) {
            $insentif = $insentif * 0.5;
        }

        if ($insentif <= 0) {
            return 0;
        }

        // tidak ada formula di insentif_role_formulas -> insentif apa adanya
        if (!$roleFormula) {
            return $insentif;
        }

        $formula = strtr($roleFormula, [
            'qc_violation' => sprintf('%.4F', $qcViolation),
            'insentif'     => sprintf('%.4F', $insentif),
        ]);

        try {
            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {
            return $insentif;
        }
    }

    private function calculateRolePadInsentif(
        $role,
        $dept,
        $totalDeptInsentif,
        $jumlahOperator
    ) {

        $jumlahOperator = max($jumlahOperator, 1);

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $totalDeptInsentif;
        }

        $variables = [
            'totalDeptInsentif' => $totalDeptInsentif,
            'jumlahOperator'    => $jumlahOperator,
        ];

        foreach ($variables as $key => $value) {
            $formula = str_replace($key, $value, $formula);
        }

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalDeptInsentif;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PAD PRINT INSENTIF (DIPORT DARI PadInsentifMasterController::
    | calculatePad + getInsentifByEfficiency, supaya job selalu identik dengan
    | hasil controller/live check). Dipanggil SEKALI PER (npk, role). Method
    | getInsentifByEfficiency() milik sewing TIDAK diubah; pad memakai versi
    | sendiri di bawah (normalisasi efficiency persen -> desimal).
    |--------------------------------------------------------------------------
    */
    private function getPadInsentifByEfficiency($efficiency, $rules)
    {
        if (!is_array($rules) || empty($rules)) {
            return 0;
        }

        // pad_efficiencies menyimpan efficiency dalam persen (contoh 81.33),
        // sedangkan MASTER PIECE Excel menggunakan desimal (0.85).
        // Normalisasi dilakukan hanya bila threshold formula menggunakan desimal.
        $thresholds = array_map('floatval', array_keys($rules));
        $maxThreshold = max($thresholds);
        $normalizedEfficiency = (float) $efficiency;
        if ($maxThreshold <= 1) {
            $normalizedEfficiency = $normalizedEfficiency > 1
                ? $normalizedEfficiency / 100
                : $normalizedEfficiency;
        }

        uksort($rules, static fn($a, $b) => (float) $b <=> (float) $a);

        foreach ($rules as $threshold => $value) {
            if ($normalizedEfficiency >= (float) $threshold) {
                return (float) $value;
            }
        }

        return 0;
    }

    private function calculatePadFromController($employee, $period, $formula, $role, $isValidOvertime)
    {
        $amount = 0;

        $tkkDate = !empty($employee->TKK)
            ? Carbon::parse($employee->TKK)->format('Y-m-d')
            : null;

        // Assignment difilter berdasarkan $role yang sedang dihitung, supaya
        // tanggal role lain (mis. operator lalu jadi leader) tidak tercampur.
        $assignments = DB::table('pad_efficiencies')
            ->where('npk', $employee->NPK)
            ->where('period_id', $period->id)
            ->where('role', $role)
            ->whereBetween('date', [$period->start_date, $period->end_date])
            ->get();

        if ($role === 'operator') {
            foreach ($assignments as $assignment) {
                if ($tkkDate && $assignment->date >= $tkkDate) {
                    continue;
                }

                if (!$isValidOvertime($assignment->npk, $assignment->date)) {
                    continue;
                }

                $rate = $this->getPadInsentifByEfficiency(
                    $assignment->efficiency,
                    $formula
                );

                $amount += $rate * $assignment->piece;
            }

            return $amount;
        }

        // Mengikuti workbook NOVEMBER (sheet INSENTIF PER PERSON), sama persis
        // dengan PadInsentifMasterController::calculatePad():
        // - SPV/ADM  = AVERAGE seluruh operator selama 1 periode (B44).
        // - Leader/Ink Making/Helper = AVERAGE operator di TIM-nya saja selama
        //   1 periode penuh (B43 untuk Tim 1, N43 untuk Tim 2).
        // Tidak ada lagi pemisahan "tgl 1-7 semua operator + tgl 8-akhir per tim"
        // dan tidak ada aturan khusus helper paruh kedua (itu rumus workbook Oktober).
        $employeeAssignments = $assignments->sortBy('date')->values();

        // Roster operator adalah denominator tetap (kolom B:W di Excel), mencakup
        // operator tanpa hasil (nilai 0), bukan hanya yang punya piece positif.
        $operatorRoster = DB::table('pad_efficiencies')
            ->where('period_id', $period->id)
            ->where('role', 'operator')
            ->select('npk')
            ->selectRaw('MAX(tim) as team')
            ->groupBy('npk')
            ->get();

        $averageForWindow = function ($startDate, $endDate, $team = null) use (
            $period,
            $formula,
            $isValidOvertime,
            $operatorRoster
        ) {
            $roster = $operatorRoster->filter(function ($operator) use ($team) {
                return $team === null || (string) $operator->team === (string) $team;
            });

            $denominator = $roster->count();
            if ($denominator === 0) {
                return 0;
            }

            $perOperator = $roster->mapWithKeys(fn($operator) => [
                (string) $operator->npk => 0.0,
            ])->all();

            $operatorRows = DB::table('pad_efficiencies')
                ->where('period_id', $period->id)
                ->where('role', 'operator')
                ->whereBetween('date', [$startDate, $endDate])
                ->when($team !== null, fn($q) => $q->where('tim', $team))
                ->get();

            foreach ($operatorRows as $operator) {
                if (!array_key_exists((string) $operator->npk, $perOperator)) {
                    continue;
                }

                if (!$isValidOvertime($operator->npk, $operator->date)) {
                    continue;
                }

                $rate = $this->getPadInsentifByEfficiency(
                    $operator->efficiency,
                    $formula
                );

                $perOperator[(string) $operator->npk] +=
                    $rate * (float) ($operator->piece ?? 0);
            }

            return array_sum($perOperator) / $denominator;
        };

        if (in_array($role, ['supervisor', 'admin'], true)) {
            $amount = $averageForWindow(
                $period->start_date,
                $period->end_date
            );
        } else {
            // Tentukan tim dari assignment employee (1 NPK = 1 tim).
            // Untuk role yang memiliki assignment beberapa tim, gunakan tim
            // pertama yang terisi.
            $team = $employeeAssignments->pluck('tim')
                ->first(fn($value) => $value !== null && $value !== '');

            // Excel B43 / N43 = AVERAGE total insentif operator tim terkait
            // selama SATU PERIODE PENUH (bukan dipecah 1-7 dan 8-akhir).
            $amount = $averageForWindow(
                Carbon::parse($period->start_date)->format('Y-m-d'),
                Carbon::parse($period->end_date)->format('Y-m-d'),
                $team
            );
        }

        // Formula role tetap dari insentif_role_formulas (contoh Helper/ADM 0.75).
        return $this->calculateRolePadInsentif($role, 'pad', $amount, 1);
    }

    /*
    |--------------------------------------------------------------------------
    | HEAT SEAL INSENTIF (DISALIN DARI HeatInsentifMasterController)
    | Isi method di bawah sama dengan controller. Yang berbeda hanya nama:
    | calculateHeat() -> calculateHeatFromController()
    | getInsentifByEfficiency() -> getHeatInsentifByEfficiency()
    | (getInsentifByEfficiency() milik job tetap dipakai insentif lain).
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | DAFTAR BARIS HEAT (SAMA DENGAN HeatInsentifMasterController::check())
    | Satu baris = satu (karyawan, TKK, role). Role diambil dari
    | insentif_role_formulas, TKK hanya yang kosong / di dalam periode.
    | Di-query sekali per run, lalu dikelompokkan per NPK.
    |--------------------------------------------------------------------------
    */
    private function getHeatEmployeeRows($period, $npk = null)
    {
        $periodStart = $period->start_date;
        $periodEnd   = $period->end_date;

        $assignmentNpk = DB::table(DB::raw("
        (
            SELECT * FROM heat_efficiencies
        ) he
    "))->where('he.period_id', $period->id);


        /*
    |--------------------------------------------------------------------------
    | EMPLOYEE SOURCE (TETAP SAMA LOGIC)
    |--------------------------------------------------------------------------
    */

        $employeeBase = DB::connection('cii')
            ->table('PKWT as p')

            ->join(DB::raw("
        (
            SELECT NPK, NAMA_KARYAWAN, ID_DEPT, SECTION FROM BIODATA
            UNION ALL
            SELECT NPK, NAMA_KARYAWAN, ID_DEPT, SECTION FROM BIODATA_KELUAR
        ) emp
    "), 'p.NPK', '=', 'emp.NPK')

            ->leftJoinSub($assignmentNpk, 'anpk', function ($join) {
                $join->on('p.NPK', '=', 'anpk.npk');
            })
            ->leftJoin('DEPT as d', 'emp.ID_DEPT', '=', 'd.ID_DEPT')
            ->joinSub(
                DB::table('insentif_role_formulas')
                    ->select('role')
                    ->distinct(),
                'irf',
                function ($join) {
                    $join->on('anpk.role', '=', 'irf.role');
                }
            )
            ->where(function ($q) use ($periodStart, $periodEnd) {
                $q->whereNull('p.TKK')
                    ->orWhereBetween('p.TKK', [$periodStart, $periodEnd]);
            })

            ->select(
                'p.NPK',
                'emp.NAMA_KARYAWAN',
                'p.TMK',
                'p.TKK as tkk',
                'emp.ID_DEPT',
                'd.DEPARTEMENT as DEPARTEMENT',
                'irf.role as role',
                'emp.SECTION as SECTION'
            );

        return DB::connection('cii')
            ->query()
            ->fromSub($employeeBase, 'emp')
            ->distinct()
            ->when($npk, function ($query) use ($npk) {
                $query->where('emp.NPK', $npk);
            })
            ->get()
            ->groupBy(fn($row) => mb_strtoupper(trim((string) $row->NPK)));
    }

    private function getHeatInsentifByEfficiency($efficiency, $rules)
    {
        $rules = is_array($rules) ? $rules : [];
        $efficiency = (float) $efficiency;

        krsort($rules, SORT_NUMERIC);

        foreach ($rules as $threshold => $value) {
            if ($efficiency >= $threshold) {
                return $value;
            }
        }

        return 0;
    }

    private function calculateHeatFromController($employee, $period, $formula, $role)
    {
        $amount = 0;

        /*
        |--------------------------------------------------------------------------
        | TKK (RESIGN DATE)
        |--------------------------------------------------------------------------
        */
        $tkkDate = !empty($employee->tkk)
            ? Carbon::parse($employee->tkk)->format('Y-m-d')
            : null;

        /*
        |--------------------------------------------------------------------------
        | KONTEKS PERIODE (OPERATOR, DI-LOAD SEKALI PER PERIODE)
        |--------------------------------------------------------------------------
        */
        $ctx = &$this->getHeatContext($period);

        /*
        |--------------------------------------------------------------------------
        | LOAD ASSIGNMENT
        |--------------------------------------------------------------------------
        | Difilter berdasarkan $role yang sedang dihitung. Karyawan bisa punya
        | lebih dari satu role dalam 1 periode, dan calculateHeat() dipanggil
        | terpisah per (npk, role) dari check().
        |--------------------------------------------------------------------------
        */
        $assignments = DB::table('heat_efficiencies')
            ->where('npk', $employee->NPK)
            ->where('period_id', $period->id)
            ->where('role', $role)
            ->whereBetween('date', [$period->start_date, $period->end_date])
            ->get();

        /*
        |--------------------------------------------------------------------------
        | OPERATOR
        |--------------------------------------------------------------------------
        */
        if ($role === 'operator') {
            foreach ($assignments as $assignment) {

                $dateKey = $this->heatDateKey($assignment->date);

                // CHECK RESIGN
                if ($tkkDate && $dateKey >= $tkkDate) {
                    continue;
                }

                $rate = $this->getHeatInsentifByEfficiency(
                    $assignment->efficiency,
                    $formula
                );

                $amount += $rate * $assignment->piece;
            }

            return $amount;
        }

        /*
        |--------------------------------------------------------------------------
        | NON OPERATOR (SPV / LEADER / HELPER / ADMIN / REPAIR)
        |--------------------------------------------------------------------------
        | Mengikuti Excel "INSENTIF PER PERSON": non operator tidak dihitung per
        | hari, tetapi dari RATA-RATA insentif operator per segmen.
        |
        | Excel membagi periode menjadi dua rentang per group:
        |   - SEBELUM tanggal pemisah  -> "TIM TIDAK DITULIS" (semua operator
        |     dianggap satu kelompok)
        |   - SETELAH tanggal pemisah  -> rata-rata per TIM
        |
        | Tanggal pemisah = tanggal pertama di mana group tsb punya lebih dari
        | satu tim pada operatornya (tidak ada tanggal yang di-hardcode).
        |
        |   1) SEGMEN TANPA TIM
        |        - baris employee sebelum tanggal pemisah, atau baris ber-tim
        |          kosong/0, masuk segmen ini (nilai tim di DB pada rentang
        |          sebelum pemisah diabaikan, karena di Excel "tim tidak ditulis")
        |        - total   = insentif SEMUA operator group pada SELURUH tanggal
        |                    rentang tsb (bukan hanya tanggal hadir employee,
        |                    Excel tidak memprorata hari absen)
        |        - pembagi = semua operator unik group
        |
        |   2) SEGMEN TIM n  (setelah tanggal pemisah)
        |        - total   = insentif operator ber-tim n, setelah tanggal pemisah
        |        - pembagi = operator unik ber-tim n
        |        - tim operator = tim yang paling dominan setelah tanggal pemisah
        |          (1 baris salah input tim tidak memindahkan operator)
        |
        | Rata-rata tiap segmen dikalikan faktor role (insentif_role_formulas,
        | dept 'heat') lewat calculateRoleHeatInsentif(), lalu semua segmen
        | dijumlahkan. Employee resign (TKK) hanya dihitung sampai sebelum TKK.
        |--------------------------------------------------------------------------
        */

        /*
        |--------------------------------------------------------------------------
        | SEGMEN MILIK EMPLOYEE  (key: group|tim)
        |--------------------------------------------------------------------------
        */
        $segments = [];

        foreach ($assignments as $assignment) {

            $dateKey = $this->heatDateKey($assignment->date);

            // CHECK RESIGN
            if ($tkkDate && $dateKey >= $tkkDate) {
                continue;
            }

            $group = $this->normalizeHeatGroup($assignment->group);
            $split = $this->getHeatSplitDate($ctx, $group);

            $isPre = ($split !== null && $dateKey < $split);
            $tim   = $isPre ? null : $this->normalizeHeatTim($assignment->tim);

            $segKey = (is_null($group) ? 'null' : $group) . '|' . (is_null($tim) ? 'null' : (string) $tim);

            if (!isset($segments[$segKey])) {
                $segments[$segKey] = [
                    'group' => $group,
                    'tim'   => $tim,
                    'pre'   => false,
                    'post'  => false,
                ];
            }

            if (is_null($tim)) {
                $segments[$segKey][$isPre ? 'pre' : 'post'] = true;
            }
        }

        /*
        |--------------------------------------------------------------------------
        | HITUNG TIAP SEGMEN LALU JUMLAHKAN
        |--------------------------------------------------------------------------
        */
        foreach ($segments as $segment) {

            $group = $segment['group'];
            $split = $this->getHeatSplitDate($ctx, $group);

            $total = 0;
            $npks  = [];

            if (is_null($segment['tim'])) {

                foreach ($ctx['operators'] as $operator) {

                    if (!is_null($group) && $operator->group_key !== $group) {
                        continue;
                    }

                    // pembagi: semua operator group
                    $npks[$operator->npk] = true;

                    $isPre = ($split !== null && $operator->date_key < $split);

                    if (!($isPre ? $segment['pre'] : $segment['post'])) {
                        continue;
                    }

                    if ($tkkDate && $operator->date_key >= $tkkDate) {
                        continue;
                    }

                    $total += $this->getHeatInsentifByEfficiency($operator->efficiency, $formula)
                        * $operator->piece;
                }
            } else {

                $operatorTims = $this->getHeatOperatorTims($ctx, $group);

                foreach ($ctx['operators'] as $operator) {

                    if (!is_null($group) && $operator->group_key !== $group) {
                        continue;
                    }

                    if (($operatorTims[$operator->npk] ?? null) !== (string) $segment['tim']) {
                        continue;
                    }

                    // pembagi: semua operator ber-tim n (satu kolom di Excel)
                    $npks[$operator->npk] = true;

                    if ($split !== null && $operator->date_key < $split) {
                        continue;
                    }

                    if ($tkkDate && $operator->date_key >= $tkkDate) {
                        continue;
                    }

                    $total += $this->getHeatInsentifByEfficiency($operator->efficiency, $formula)
                        * $operator->piece;
                }
            }

            $amount += $this->calculateRoleHeatInsentif(
                $role,
                'heat',
                $total,
                count($npks)
            );
        }

        return $amount;
    }

    /*
    |--------------------------------------------------------------------------
    | KONTEKS PERIODE (CACHE PER REQUEST)
    |--------------------------------------------------------------------------
    | Seluruh baris operator periode di-load SEKALI, lalu dipakai
    | untuk semua employee (sebelumnya di-query ulang per employee per role).
    |--------------------------------------------------------------------------
    */

    // pemisah "tim tidak ditulis" -> "per tim": tiap tim min. 2 operator pada
    // hari itu, dan kondisi tsb bertahan min. 3 hari kerja berturut-turut
    private const HEAT_SPLIT_MIN_OPERATORS = 2;
    private const HEAT_SPLIT_SUSTAIN_DAYS  = 3;

    private $heatContext = [];

    private function &getHeatContext($period): array
    {
        if (isset($this->heatContext[$period->id])) {
            return $this->heatContext[$period->id];
        }

        $operators = DB::table('heat_efficiencies')
            ->where('period_id', $period->id)
            ->where('role', 'operator')
            ->get();

        foreach ($operators as $operator) {
            $operator->date_key  = $this->heatDateKey($operator->date);
            $operator->group_key = $this->normalizeHeatGroup($operator->group);
            $operator->tim_key   = $this->normalizeHeatTim($operator->tim);
            $operator->efficiency = (float) $operator->efficiency;
            $operator->piece      = (float) $operator->piece;
        }

        $this->heatContext[$period->id] = [
            'operators' => $operators,
            'split'     => [],
            'tims'      => [],
        ];

        return $this->heatContext[$period->id];
    }

    /*
    |--------------------------------------------------------------------------
    | TANGGAL PEMISAH "TIM TIDAK DITULIS" -> "PER TIM"
    |--------------------------------------------------------------------------
    | Tanggal pertama di mana operator group tsb terdiri dari > 1 tim.
    | null = group tidak pernah punya lebih dari 1 tim (tidak ada pemisahan).
    |--------------------------------------------------------------------------
    */

    private function getHeatSplitDate(array &$ctx, ?string $group): ?string
    {
        $key = is_null($group) ? '' : $group;

        if (array_key_exists($key, $ctx['split'])) {
            return $ctx['split'][$key];
        }

        // tanggal => [tim => [npk => true]]
        $timsByDate = [];

        foreach ($ctx['operators'] as $operator) {
            if (!is_null($group) && $operator->group_key !== $group) {
                continue;
            }

            if (is_null($operator->tim_key)) {
                continue;
            }

            $timsByDate[$operator->date_key][(string) $operator->tim_key][$operator->npk] = true;
        }

        ksort($timsByDate);

        $dates   = array_keys($timsByDate);
        $isSplit = [];

        foreach ($timsByDate as $tims) {
            $bigTims = 0;

            foreach ($tims as $npks) {
                if (count($npks) >= self::HEAT_SPLIT_MIN_OPERATORS) {
                    $bigTims++;
                }
            }

            $isSplit[] = $bigTims > 1;
        }

        // Tanggal pertama yang "bertim banyak" DAN bertahan beberapa hari
        // berturut-turut. Baris salah input di tanggal awal tidak dianggap pemisah.
        $split = null;
        $count = count($dates);

        for ($i = 0; $i < $count; $i++) {
            if (!$isSplit[$i]) {
                continue;
            }

            $sustained = true;

            for ($j = $i; $j < min($i + self::HEAT_SPLIT_SUSTAIN_DAYS, $count); $j++) {
                if (!$isSplit[$j]) {
                    $sustained = false;
                    break;
                }
            }

            if ($sustained) {
                $split = (string) $dates[$i];
                break;
            }
        }

        return $ctx['split'][$key] = $split;
    }

    /*
    |--------------------------------------------------------------------------
    | TIM TIAP OPERATOR (SETELAH TANGGAL PEMISAH)
    |--------------------------------------------------------------------------
    | Tim dominan (jumlah baris terbanyak, seri -> tanggal terakhir). Di Excel
    | 1 operator = 1 kolom = 1 tim, jadi 1 baris salah input tim tidak boleh
    | memindahkan operator ke tim lain / menambah jumlah operator.
    |--------------------------------------------------------------------------
    */

    private function getHeatOperatorTims(array &$ctx, ?string $group): array
    {
        $key = is_null($group) ? '' : $group;

        if (isset($ctx['tims'][$key])) {
            return $ctx['tims'][$key];
        }

        $split = $this->getHeatSplitDate($ctx, $group);
        $stat  = [];

        foreach ($ctx['operators'] as $operator) {
            if (!is_null($group) && $operator->group_key !== $group) {
                continue;
            }

            if (is_null($operator->tim_key)) {
                continue;
            }

            if ($split !== null && $operator->date_key < $split) {
                continue;
            }

            $tim = (string) $operator->tim_key;

            if (!isset($stat[$operator->npk][$tim])) {
                $stat[$operator->npk][$tim] = ['count' => 0, 'last' => ''];
            }

            $stat[$operator->npk][$tim]['count']++;

            if ($operator->date_key > $stat[$operator->npk][$tim]['last']) {
                $stat[$operator->npk][$tim]['last'] = $operator->date_key;
            }
        }

        $result = [];

        foreach ($stat as $npk => $tims) {
            $bestTim = null;
            $best    = null;

            foreach ($tims as $tim => $info) {
                if (
                    $best === null
                    || $info['count'] > $best['count']
                    || ($info['count'] === $best['count'] && $info['last'] > $best['last'])
                ) {
                    $best    = $info;
                    $bestTim = (string) $tim;
                }
            }

            $result[$npk] = $bestTim;
        }

        /*
        | Operator yang TIDAK punya baris setelah tanggal pemisah (mis. pindah
        | jadi helper, atau berhenti produksi) tetap satu kolom di Excel, jadi
        | tetap dihitung di pembagi tim-nya, memakai tim dominan sebelum
        | tanggal pemisah.
        */
        if ($split !== null) {
            $before = [];

            foreach ($ctx['operators'] as $operator) {
                if (!is_null($group) && $operator->group_key !== $group) {
                    continue;
                }

                if (is_null($operator->tim_key) || $operator->date_key >= $split) {
                    continue;
                }

                if (isset($result[$operator->npk])) {
                    continue;
                }

                $tim = (string) $operator->tim_key;
                $before[$operator->npk][$tim] = ($before[$operator->npk][$tim] ?? 0) + 1;
            }

            foreach ($before as $npk => $counts) {
                arsort($counts);
                $result[$npk] = (string) key($counts);
            }
        }

        return $ctx['tims'][$key] = $result;
    }

    /*
    |--------------------------------------------------------------------------
    | HELPER NORMALISASI
    |--------------------------------------------------------------------------
    */

    // '2026-11-02', '2026-11-02 00:00:00', Carbon -> '2026-11-02'
    private function heatDateKey($date): string
    {
        return substr((string) $date, 0, 10);
    }

    private function normalizeHeatGroup($group): ?string
    {
        if ($group === null) {
            return null;
        }

        $group = trim((string) $group);

        return $group === '' ? null : $group;
    }

    /*
    |--------------------------------------------------------------------------
    | NORMALISASI KOLOM TIM
    |--------------------------------------------------------------------------
    | null / '' / 0 / '0' = tim tidak ditulis -> null (tanpa tim)
    | 1, 2, ... = nomor tim
    */

    private function normalizeHeatTim($tim)
    {
        if ($tim === null) {
            return null;
        }

        if (is_numeric($tim)) {
            $tim = (int) $tim;

            return $tim > 0 ? $tim : null;
        }

        $tim = trim((string) $tim);

        return $tim === '' ? null : $tim;
    }


    /*
    |--------------------------------------------------------------------------
    | CUTTING INSENTIF (DIPORT VERBATIM DARI CuttingInsentifMasterController::
    | calculateCutting). Sama seperti Heat, dipanggil SEKALI PER (npk, role).
    |--------------------------------------------------------------------------
    */
    private function calculateCuttingFromController($employee, $period, $formula, $role)
    {
        $amount = 0;

        $tkkDate = !empty($employee->TKK)
            ? Carbon::parse($employee->TKK)->format('Y-m-d')
            : null;

        $overtimes = DB::table('overtimes')
            ->where('NPK', $employee->NPK)
            ->whereBetween('OVERTIME_DATE', [
                $period->start_date,
                $period->end_date
            ])
            ->get()
            ->keyBy(fn($o) => $o->OVERTIME_DATE);

        // Sama seperti di calculateHeatFromController: closure ini sengaja
        // dibuat identik dengan controller (1 parameter, dipanggil dengan 1
        // argumen di sini — untuk cutting controller memang konsisten
        // memanggilnya dengan 1 argumen $row->date, jadi TIDAK ada bug
        // parameter di versi cutting).
        $isValidOvertime = function ($date) use ($overtimes) {
            if (!isset($overtimes[$date])) {
                return true;
            }
            $lembur = $overtimes[$date]->JUMLAH_JAM_LEMBUR;
            if ($lembur === null || $lembur === '') {
                return true;
            }
            if (is_numeric($lembur)) {
                return true;
            }
            return false;
        };

        $employeeDates = DB::table('employee_cutting_assignments')
            ->where('period_id', $period->id)
            ->where('npk', $employee->NPK)
            ->pluck('start_date')
            ->unique()
            ->toArray();

        $cuttingEfficiencies = DB::table('cutting_efficiencies')
            ->where('period_id', $period->id)
            ->whereBetween('date', [$period->start_date, $period->end_date])
            ->whereIn('date', $employeeDates)
            ->get();

        foreach ($cuttingEfficiencies as $row) {
            if ($tkkDate && $row->date >= $tkkDate) {
                continue;
            }
            if (!$isValidOvertime($row->date)) {
                continue;
            }
            $insentif = $this->getInsentifByEfficiency($row->efficiency, $formula);
            $amount += $this->calculateRoleCuttingInsentif($role, 'cutting', $insentif);
        }

        return $amount;
    }

    private function calculateRoleHeatInsentif(
        $role,
        $dept,
        $totalDeptInsentif,
        $jumlahOperator
    ) {

        $jumlahOperator = max($jumlahOperator, 1);

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $totalDeptInsentif;
        }

        $variables = [
            'totalDeptInsentif' => $totalDeptInsentif,
            'jumlahOperator'    => $jumlahOperator,
        ];

        foreach ($variables as $key => $value) {
            $formula = str_replace($key, $value, $formula);
        }

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalDeptInsentif;
        }
    }

    private function calculateRoleCuttingInsentif(
        $role,
        $dept,
        $insentif
    ) {

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        if (!$formula) {
            return $insentif;
        }

        $variables = [
            'insentif' => $insentif,
        ];

        foreach ($variables as $key => $value) {
            $formula = str_replace($key, $value, $formula);
        }

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $insentif;
        }
    }
}