<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeaveTypes extends Model
{
    use HasFactory;

    protected $table = 'leave_types';

    /**
     * Jenis cuti yang WAJIB melampirkan dokumen pendukung.
     */
    public const ATTACH_REQUIRED_CODES = [
        'menikah',
        'menikahkan_anak',
        'menghitankan_babtis_anak',
        'suami_istri_meninggal',
        'keluarga_meninggal',
        'anak_meninggal',
        'menantu_meninggal',
        'orang_tua_meninggal',
    ];

    /**
     * Rentang maksimum (hari kalender) dari tanggal pertama untuk pengajuan
     * bermode tanggal bebas.
     */
    public const DATE_WINDOW_DAYS = 30;

    protected $fillable = [
        'name',
        'code',
        'default_days',
        'is_active',
        'gender_type',
        'count_calendar_days',
        'max_requests',
        'duration_months',
        'duration_extra_days',
        'uses_balance',
        'employee_scope',
    ];

    protected $casts = [
        'is_active'           => 'boolean',
        'count_calendar_days' => 'boolean',
        'max_requests'        => 'integer',
        'duration_months'     => 'integer',
        'duration_extra_days' => 'integer',
        'uses_balance'        => 'boolean',
    ];

    public function reasons()
    {
        return $this->hasMany(LeaveReason::class, 'leave_type_id');
    }

    /**
     * Apakah jenis cuti ini memakai saldo (balance) tahunan.
     *
     * Dibaca dari kolom `uses_balance` — bukan hardcode `code = 'tahunan'` —
     * supaya tipe bersaldo lain (mis. Cuti Khusus Expat) ikut terbawa ke semua
     * jalur: validasi pengajuan, pemotongan saldo saat approve, layar admin,
     * riwayat, dan blok saldo di pesan WhatsApp.
     */
    public function usesBalance(): bool
    {
        return (bool) $this->uses_balance;
    }

    /**
     * Lingkup karyawan yang boleh memakai jenis cuti ini.
     *
     * all | expat | non_expat — nilai tak dikenal dianggap `all`.
     */
    public function employeeScope(): string
    {
        $scope = strtolower(trim((string) ($this->employee_scope ?? '')));

        return in_array($scope, ['expat', 'non_expat'], true) ? $scope : 'all';
    }

    /**
     * Apakah jenis cuti ini berlaku untuk karyawan dengan status expat tertentu.
     *
     * $isExpat diisi nilai mentah BIODATA.IS_EXPAT (nvarchar: '1' / '0').
     */
    public function appliesToEmployee(?string $isExpat): bool
    {
        $isExpat = trim((string) $isExpat) === '1';

        return match ($this->employeeScope()) {
            'expat'     => $isExpat,
            'non_expat' => !$isExpat,
            default     => true,
        };
    }

    /**
     * Apakah jenis cuti ini "Cuti Pribadi (Unpaid)".
     */
    public function isPersonal(): bool
    {
        return strtolower(trim((string) $this->code)) === 'pribadi';
    }

    /**
     * Apakah perhitungan hari cuti menghitung hari kalender
     * (termasuk akhir pekan & hari libur). Contoh: melahirkan & keguguran.
     */
    public function countsCalendarDays(): bool
    {
        return (bool) $this->count_calendar_days;
    }

    /**
     * Apakah jangka waktu cuti ini berbasis bulan, bukan jumlah hari.
     *
     * Contoh: Cuti Melahirkan = 3 bulan, Cuti Keguguran = 1 bulan 15 hari.
     * Untuk jenis ini `default_days` bukan batas yang benar, karena "3 bulan"
     * berjalan 89-92 hari tergantung bulan yang dilalui (Februari 28 hari).
     */
    public function isMonthBased(): bool
    {
        return (int) ($this->duration_months ?? 0) > 0;
    }

    /**
     * Label jangka waktu untuk tampilan, mis. "3 bulan" atau "1 bulan 15 hari".
     */
    public function durationLabel(): string
    {
        if (!$this->isMonthBased()) {
            return (int) $this->default_days . ' hari';
        }

        $parts  = [];
        $months = (int) $this->duration_months;
        $extra  = (int) ($this->duration_extra_days ?? 0);

        if ($months > 0) {
            $parts[] = $months . ' bulan';
        }

        if ($extra > 0) {
            $parts[] = $extra . ' hari';
        }

        return implode(' ', $parts);
    }

    /**
     * Tanggal selesai maksimum untuk pengajuan yang mulai pada $start.
     *
     * Inclusive: "3 bulan" dari 6 Nov 2026 berakhir 5 Feb 2027.
     * `addMonthsNoOverflow` dipakai supaya 31 Jan + 3 bulan tidak melewati
     * batas bulan (jatuh 30 Apr, bukan 1 Mei).
     *
     * Null kalau jenis cuti ini tidak berbasis bulan.
     */
    public function expectedEndDate(Carbon $start): ?Carbon
    {
        if (!$this->isMonthBased()) {
            return null;
        }

        return $start->copy()
            ->addMonthsNoOverflow((int) $this->duration_months)
            ->addDays((int) ($this->duration_extra_days ?? 0))
            ->subDay();
    }

    /**
     * Apakah jenis cuti ini memakai pemesanan tanggal bebas (custom dates)?
     *
     * - Cuti Tahunan: memakai tanggal bebas (jumlah hari mengikuti sisa saldo).
     * - Cuti Mel particulate & Cuti Keguguran: memakai rentang tanggal (hitung hari kalender).
     * - Jenis cuti lainnya: memakai tanggal bebas (tidak harus berurutan).
     */
    public function usesCustomDates(): bool
    {
        return !$this->countsCalendarDays();
    }

    /**
     * Jenis cuti tanpa batas sama sekali (Cuti Pribadi / Unpaid):
     * tidak ada batas hari per pengajuan, tidak ada batas jumlah pengajuan,
     * dan tidak ada batas rentang tanggal.
     */
    public function isUnlimited(): bool
    {
        return $this->isPersonal() || (int) $this->default_days <= 0;
    }

    /**
     * Apakah jumlah hari per pengajuan WAJIB persis sama dengan default_days.
     *
     * Berlaku untuk cuti non-saldo, non-kalender, dan bukan unlimited
     * (mis. Cuti Menikah = 3 hari, Cuti Keluarga Meninggal = 2 hari).
     */
    public function requiresExactDays(): bool
    {
        return $this->usesCustomDates()
            && !$this->usesBalance()
            && !$this->isUnlimited();
    }

    /**
     * Apakah semua tanggal yang dipilih harus berada dalam rentang
     * {@see self::DATE_WINDOW_DAYS} hari dari tanggal pertama.
     *
     * Berlaku untuk semua jenis cuti bermode tanggal bebas, kecuali Cuti Pribadi
     * (Unpaid) yang tidak memiliki batasan.
     */
    public function requiresDateWindow(): bool
    {
        return $this->usesCustomDates() && !$this->isUnlimited();
    }

    /**
     * Panjang jendela waktu (hari kalender) yang diizinkan.
     */
    public function dateWindowDays(): int
    {
        return self::DATE_WINDOW_DAYS;
    }

    /**
     * Batas maksimal hari dalam SATU pengajuan untuk jenis cuti non-saldo.
     * Nilai 0 berarti tanpa batas (unlimited).
     *
     * Catatan: untuk jenis cuti berbasis bulan ({@see self::isMonthBased()}),
     * nilai ini BUKAN batas yang berlaku — pakai {@see self::expectedEndDate()}.
     * Kolom `default_days` sengaja dibiarkan apa adanya untuk laporan lama.
     */
    public function maxDaysPerRequest(): int
    {
        if ($this->isUnlimited()) {
            return 0;
        }

        return (int) $this->default_days;
    }

    /**
     * Batas jumlah pengajuan untuk jenis cuti ini (seumur hidup).
     * Null berarti belum ada batas.
     */
    public function maxRequests(): ?int
    {
        if ($this->max_requests === null) {
            return null;
        }

        $max = (int) $this->max_requests;

        return $max > 0 ? $max : null;
    }

    /**
     * Apakah jenis cuti ini wajib melampirkan dokumen pendukung?
     */
    public function requiresAttachment(): bool
    {
        return in_array((string) $this->code, self::ATTACH_REQUIRED_CODES, true);
    }
}
