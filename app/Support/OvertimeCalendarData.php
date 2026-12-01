<?php

namespace App\Support;

use App\Models\Overtime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Sumber data tunggal untuk kalender lembur (/overtime/calendar).
 *
 * Dipakai oleh OvertimeController::calendarDisplay (tampilan blade) dan
 * OvertimeCalendarExport (unduhan Excel) supaya isi file benar-benar sama
 * dengan yang terlihat di layar — bukan hasil salin-tempel yang bisa menyimpang.
 */
class OvertimeCalendarData
{
    /**
     * @return array{data: \Illuminate\Support\Collection, weeks: array, holidays: array}
     */
    public static function bangun(string $bulan, $duration = null, $deptGroup = null): array
    {
        $tanggalAwal  = Carbon::parse($bulan)->startOfMonth();
        $tanggalAkhir = $tanggalAwal->copy()->endOfMonth();
        $jumlahHari   = $tanggalAkhir->day;

        // ▸ LANGKAH 1: Kelompokkan tanggal ke dalam minggu sesuai kalender
        $grupMinggu = [];
        for ($hari = 1; $hari <= $jumlahHari; $hari++) {
            $tanggal    = Carbon::create($tanggalAwal->year, $tanggalAwal->month, $hari);
            $awalMinggu = $tanggal->copy()->startOfWeek(Carbon::SUNDAY)->format('Y-m-d');
            $grupMinggu[$awalMinggu][] = $hari;
        }
        ksort($grupMinggu);

        $rangeMinggu  = [];
        $metaMinggu   = [];
        $urutanMinggu = 0;
        foreach ($grupMinggu as $awalMinggu => $daftarHari) {
            $urutanMinggu++;
            $rangeMinggu[] = ['days' => $daftarHari];

            $daysWithMeta = [];
            foreach ($daftarHari as $hari) {
                $tglObj = Carbon::create($tanggalAwal->year, $tanggalAwal->month, $hari);
                $daysWithMeta[] = [
                    'day'         => $hari,
                    'day_of_week' => $tglObj->dayOfWeek, // 0=Sunday, 6=Saturday
                ];
            }

            $metaMinggu[] = [
                'label'     => 'Week ' . $urutanMinggu,
                'key'       => 'week_' . $urutanMinggu . '_sum',
                'days'      => $daftarHari,
                'days_meta' => $daysWithMeta,
            ];
        }

        // ▸ LANGKAH 2: Ambil data lembur dari database
        $queryLembur = Overtime::select('overtimes.*', 'PKWT.TMK', 'PKWT.TKK')
            ->leftJoin('PKWT', 'PKWT.NPK', '=', 'overtimes.NPK')
            ->whereBetween('overtimes.OVERTIME_DATE', [$tanggalAwal->format('Y-m-d'), $tanggalAkhir->format('Y-m-d')]);

        if ($deptGroup && $deptGroup !== 'all') {
            $queryLembur->where('overtimes.DEPT_GROUP', $deptGroup);
        }

        $dataLembur = $queryLembur->get();

        // Filter berdasarkan durasi jam lembur atau label kode (1 jam, 2 jam, MA, CT, P1, H, SD, SDR, dll)
        if ($duration) {
            $durationStr = trim((string) $duration);
            $monthStr    = $tanggalAwal->format('Y-m');
            $npkCocok    = [];
            foreach ($dataLembur as $r) {
                $raw = trim((string) $r->JUMLAH_JAM_LEMBUR);
                if (is_numeric($durationStr) && is_numeric($raw)) {
                    if ((float) $raw == (float) $durationStr) {
                        $npkCocok[$r->NPK] = true;
                    }
                } elseif (!is_numeric($durationStr)) {
                    $targetCode = strtoupper($durationStr);
                    $rowCode    = strtoupper($raw);

                    if ($rowCode === $targetCode) {
                        $npkCocok[$r->NPK] = true;
                    } elseif ($targetCode === 'BR' && !empty($r->TMK) && substr((string) $r->TMK, 0, 7) === $monthStr) {
                        $npkCocok[$r->NPK] = true;
                    } elseif ($targetCode === 'OUT' && !empty($r->TKK) && substr((string) $r->TKK, 0, 7) === $monthStr) {
                        $npkCocok[$r->NPK] = true;
                    }
                }
            }
            $dataLembur = $dataLembur->whereIn('NPK', array_keys($npkCocok));
        }

        // ▸ LANGKAH 3: Ambil data hari libur nasional (cache 24 jam)
        $hariLibur = Cache::remember('holidays_calendar', 86400, function () {
            try {
                $json = file_get_contents(storage_path('app/calendar.json'));

                return json_decode($json, true) ?? [];
            } catch (\Exception $e) {
                return [];
            }
        });

        // ▸ PRE-COMPUTE: Setup cache meta per tanggal untuk menghindari loop parsing DateTime
        $dateMeta          = [];
        $prefixBulan       = $tanggalAwal->format('Y-m');
        $holidaysThisMonth = [];

        for ($d = 1; $d <= $jumlahHari; $d++) {
            $tglObj    = Carbon::create($tanggalAwal->year, $tanggalAwal->month, $d);
            $dateStr   = $tglObj->format('Y-m-d');
            $isWeekend = $tglObj->isWeekend();

            $holidayData = $hariLibur[$dateStr] ?? null;
            $isHoliday   = false;
            if ($holidayData && ($holidayData['holiday'] ?? false) === true) {
                $summary = $holidayData['summary'] ?? [];
                if (!str_contains(implode(' ', (array) $summary), 'Cuti')) {
                    $isHoliday            = true;
                    $holidaysThisMonth[$d] = $summary;
                }
            }

            $dateMeta[$dateStr] = [
                'is_weekend' => $isWeekend,
                'is_holiday' => $isHoliday,
                'hari_kerja' => !$isWeekend,
            ];
        }

        // Pre-compute days untuk perhitungan '_sum' per minggu
        $validDaysPerWeek = [];
        foreach ($rangeMinggu as $idx => $minggu) {
            $validDays = [];
            foreach ($minggu['days'] as $hari) {
                $keyDate = $prefixBulan . '-' . str_pad($hari, 2, '0', STR_PAD_LEFT);
                if (isset($dateMeta[$keyDate]) && !$dateMeta[$keyDate]['is_weekend'] && !$dateMeta[$keyDate]['is_holiday']) {
                    $validDays[] = $keyDate;
                }
            }
            $validDaysPerWeek['week_' . ($idx + 1) . '_sum'] = $validDays;
        }

        // ▸ LANGKAH 4: Pivot data — satu row per karyawan (NPK)
        $hasilPivot = $dataLembur->groupBy('NPK')->map(function ($grupKaryawan) use ($dateMeta, $validDaysPerWeek, $jumlahHari, $prefixBulan) {

            $employee = $grupKaryawan->first();
            $row      = [
                'NPK'           => $employee->NPK,
                'NAMA_KARYAWAN' => $employee->NAMA_KARYAWAN,
                'BAGIAN'        => $employee->BAGIAN,
            ];

            $jumlahHariLembur = 0;
            $totalJamLebih    = 0;
            $jumlahHariLebih  = 0;
            $totalKehadiran   = 0;
            $lemburKhusus     = 0;
            $lemburKarakter   = [];

            $tmkDate = !empty($employee->TMK) ? Carbon::parse($employee->TMK)->format('Y-m-d') : null;
            $tkkDate = !empty($employee->TKK) ? Carbon::parse($employee->TKK)->format('Y-m-d') : null;

            for ($d = 1; $d <= $jumlahHari; $d++) {
                $tglStr = $prefixBulan . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                if ($tmkDate && $tglStr < $tmkDate) {
                    $row[$tglStr] = 'BR';
                    $lemburKarakter['BR'] = ($lemburKarakter['BR'] ?? 0) + 1;
                } elseif ($tkkDate && $tglStr >= $tkkDate) {
                    $row[$tglStr] = 'OUT';
                    $lemburKarakter['OUT'] = ($lemburKarakter['OUT'] ?? 0) + 1;
                }
            }

            // ── Kalkulasi hanya dalam SATU loop tiap karyawan untuk performance ──
            foreach ($grupKaryawan as $record) {
                $tglValue = $record->OVERTIME_DATE;
                $tglStr   = $tglValue instanceof \DateTimeInterface ? $tglValue->format('Y-m-d') : substr((string) $tglValue, 0, 10);

                if (isset($row[$tglStr]) && ($row[$tglStr] === 'BR' || $row[$tglStr] === 'OUT')) {
                    continue;
                }

                $jamLembur    = $record->JUMLAH_JAM_LEMBUR;
                $row[$tglStr] = $jamLembur;

                $meta      = $dateMeta[$tglStr] ?? ['is_weekend' => false, 'is_holiday' => false, 'hari_kerja' => true];
                $isWeekend = $meta['is_weekend'];
                $isHoliday = $meta['is_holiday'];
                $hariKerja = $meta['hari_kerja'];

                if (is_numeric($jamLembur)) {
                    $jamLemburFloat = (float) $jamLembur;

                    // Lembur Resmi
                    if ($hariKerja && !$isHoliday && $jamLemburFloat >= 1 && $jamLemburFloat <= 8) {
                        $jumlahHariLembur++;
                        if ($jamLemburFloat > 1) {
                            $totalJamLebih += $jamLemburFloat;
                            $jumlahHariLebih++;
                        }
                    }

                    // Hitung jika jam lembur 0.5
                    if ($jamLemburFloat == 0.5) {
                        $jumlahHariLembur = $jumlahHariLembur + 0.5;
                    }

                    // Lembur Khusus
                    if (($isWeekend || $isHoliday)) {
                        $lemburKhusus += $jamLemburFloat;
                    }

                    // Total Kehadiran
                    if ($hariKerja && !$isHoliday) {
                        $totalKehadiran++;
                    }
                } else {
                    // Total Kehadiran jika jam lembur string kosong atau null
                    if (($jamLembur === null || $jamLembur === '') && $hariKerja && !$isHoliday) {
                        $totalKehadiran++;
                    }

                    // Hitung Kode Karakter (CT, MA, dll)
                    $kode = strtoupper(trim((string) $jamLembur));
                    if ($kode !== '') {
                        $lemburKarakter[$kode] = ($lemburKarakter[$kode] ?? 0) + 1;
                    }
                }
            }

            foreach ($lemburKarakter as $kode => $count) {
                $row[$kode] = ($row[$kode] ?? 0) + $count;
            }

            $jamEkstra = $totalJamLebih - $jumlahHariLebih;

            // ── Hitung Total Lembur Per Minggu ──
            foreach ($validDaysPerWeek as $weekKey => $validDays) {
                $totalMinggu = 0;
                foreach ($validDays as $dateKey) {
                    if (isset($row[$dateKey]) && is_numeric($row[$dateKey])) {
                        $totalMinggu += (float) $row[$dateKey];
                    }
                }
                $row[$weekKey] = $totalMinggu;
            }

            // ── Isi kolom summary ──
            $row['total_kehadiran'] = $totalKehadiran;
            $row['1']               = $jumlahHariLembur;
            $row['2']               = $jamEkstra;
            $row['total']           = $jumlahHariLembur + $jamEkstra;
            $row['lembur_khusus']   = $lemburKhusus;

            return $row;
        })->sortBy('NPK')->sortBy('BAGIAN')->values();

        return [
            'data'     => $hasilPivot,
            'weeks'    => $metaMinggu,
            'holidays' => $holidaysThisMonth,
        ];
    }
}