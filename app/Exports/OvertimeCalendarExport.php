<?php

namespace App\Exports;

use App\Support\OvertimeCalendarData;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel kalender lembur.
 *
 * Susunan kolom, label header, isi sel, dan pewarnaan mengikuti tabel pada
 * resources/views/overtime/calendar.blade.php:
 *   baris 1 : NPK | NAMA | BAGIAN | Week 1 (merge harian) | ... | Summary (merge 10 kolom)
 *   baris 2 : nomor tanggal (01..31) | Kehadiran | 1 | 2 | Total | Lembur Khusus | CT | MA | P1 | H | SD
 *   baris 3+: data karyawan
 */
class OvertimeCalendarExport implements FromArray, WithStrictNullComparison, WithStyles, WithTitle
{
    private const JUDUL_SUMMARY = [
        'Kehadiran', '1', '2', 'Total', 'Lembur Khusus', 'CT', 'MA', 'P1', 'H', 'SD',
    ];

    private const WARNA_INFO    = '858796';
    private const WARNA_MINGGU  = '4E73DF';
    private const WARNA_SUMMARY = '1CC88A';
    private const WARNA_LIBUR   = 'E74A3B';
    private const WARNA_LIBUR_MUDA = 'FCE4E4';
    private const WARNA_MINGGU_LEBIH = 'DC3545';
    private const WARNA_SOROT   = 'FFEEBA';
    private const WARNA_SOROT_TEKS = '856404';
    private const WARNA_TEKS_HEADER = '262626';

    protected string $month;

    protected string $type;

    /** @var string|null */
    protected $duration;

    /** @var array|null */
    private $hasil = null;

    /** Lingkup cabang aktif (lihat EmployeeCompanyScopeService::scopeForActiveCompany). */
    private ?array $lingkupCabang = null;

    public function __construct(string $month, string $type = 'all', $duration = null, ?array $lingkupCabang = null)
    {
        $this->month         = $month;
        $this->type          = $type;
        $this->duration      = ($duration === null || $duration === '') ? null : (string) $duration;
        $this->lingkupCabang = $lingkupCabang;
    }

    public function title(): string
    {
        return 'Overtime ' . $this->month;
    }

    /**
     * Data kalender dari service yang sama dengan endpoint tampilan.
     */
    private function hasil(): array
    {
        if ($this->hasil === null) {
            $this->hasil = OvertimeCalendarData::bangun($this->month, $this->duration, $this->type, $this->lingkupCabang);
        }

        return $this->hasil;
    }

    public function array(): array
    {
        $data     = $this->hasil();
        $struktur = $this->struktur($data['weeks']);

        // ── Baris 1: judul kelompok (Week n / Summary) ──
        $baris1 = ['NPK', 'NAMA', 'BAGIAN'];
        foreach ($data['weeks'] as $minggu) {
            $baris1[] = $minggu['label'];
            for ($i = 1; $i < count($minggu['days']); $i++) {
                $baris1[] = '';
            }
        }
        $baris1[] = 'Summary';
        for ($i = 1; $i < count(self::JUDUL_SUMMARY); $i++) {
            $baris1[] = '';
        }

        // ── Baris 2: nomor tanggal + nama kolom summary ──
        $baris2 = ['', '', ''];
        foreach ($data['weeks'] as $minggu) {
            foreach ($minggu['days'] as $hari) {
                $baris2[] = str_pad((string) $hari, 2, '0', STR_PAD_LEFT);
            }
        }
        foreach (self::JUDUL_SUMMARY as $judul) {
            $baris2[] = $judul;
        }

        $rows = [$baris1, $baris2];

        // ── Baris data ──
        $prefix = $struktur['prefix'];
        foreach ($data['data'] as $karyawan) {
            $baris = [
                $karyawan['NPK'] ?? '',
                $karyawan['NAMA_KARYAWAN'] ?? '',
                $karyawan['BAGIAN'] ?? '',
            ];

            foreach ($data['weeks'] as $minggu) {
                foreach ($minggu['days'] as $hari) {
                    $kunci  = $prefix . '-' . str_pad((string) $hari, 2, '0', STR_PAD_LEFT);
                    $nilai  = $karyawan[$kunci] ?? '';
                    $baris[] = $this->nilaiSel($nilai);
                }
            }

            foreach (['total_kehadiran', '1', '2', 'total', 'lembur_khusus', 'CT', 'MA', 'P1', 'H', 'SD'] as $kolom) {
                $baris[] = $this->nilaiSel($karyawan[$kolom] ?? 0);
            }

            $rows[] = $baris;
        }

        return $rows;
    }

    /**
     * Angka tetap angka (bisa dijumlah di Excel), kode teks tetap teks.
     *
     * @param  mixed  $nilai
     * @return mixed
     */
    private function nilaiSel($nilai)
    {
        if ($nilai === null || $nilai === '') {
            return '';
        }

        if (is_bool($nilai)) {
            return $nilai;
        }

        if (is_int($nilai) || is_float($nilai)) {
            return $nilai;
        }

        $teks = trim((string) $nilai);

        return is_numeric($teks) ? $teks + 0 : $teks;
    }

    /**
     * Peta kolom: nomor kolom awal tiap minggu (1-based) + prefix tanggal.
     */
    private function struktur(array $weeks): array
    {
        $kolom = 4; // D
        $peta  = [];
        foreach ($weeks as $minggu) {
            $jumlahHari = count($minggu['days']);
            $peta[] = [
                'kolom_awal' => $kolom,
                'jumlah'     => $jumlahHari,
                'key'        => $minggu['key'],
                'days'       => $minggu['days'],
            ];
            $kolom += $jumlahHari;
        }

        return [
            'prefix'         => Carbon::parse($this->month)->format('Y-m'),
            'minggu'         => $peta,
            'kolom_summary'  => $kolom,
            'kolom_terakhir' => $kolom + count(self::JUDUL_SUMMARY) - 1,
        ];
    }

    public function styles(Worksheet $sheet)
    {
        $data     = $this->hasil();
        $struktur = $this->struktur($data['weeks']);

        $kolomTerakhir = $this->hurufKolom($struktur['kolom_terakhir']);
        $barisTerakhir = count($data['data']) + 2;

        // ── Merge header ──
        $sheet->mergeCells('A1:A2');
        $sheet->mergeCells('B1:B2');
        $sheet->mergeCells('C1:C2');

        foreach ($struktur['minggu'] as $minggu) {
            if ($minggu['jumlah'] > 1) {
                $awal = $this->hurufKolom($minggu['kolom_awal']);
                $akhir = $this->hurufKolom($minggu['kolom_awal'] + $minggu['jumlah'] - 1);
                $sheet->mergeCells("{$awal}1:{$akhir}1");
            }
        }

        $awalSummary = $this->hurufKolom($struktur['kolom_summary']);
        $akhirSummary = $this->hurufKolom($struktur['kolom_terakhir']);
        $sheet->mergeCells("{$awalSummary}1:{$akhirSummary}1");

        // ── Header dasar ──
        $sheet->getStyle("A1:{$kolomTerakhir}2")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => true,
            ],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'B7B7B7']]],
        ]);

        $sheet->getStyle('A1:C2')->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_INFO);

        foreach ($struktur['minggu'] as $minggu) {
            $awal  = $this->hurufKolom($minggu['kolom_awal']);
            $akhir = $this->hurufKolom($minggu['kolom_awal'] + $minggu['jumlah'] - 1);
            $sheet->getStyle("{$awal}1:{$akhir}1")->getFill()
                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_MINGGU);
        }

        $sheet->getStyle("{$awalSummary}1:{$akhirSummary}1")->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_SUMMARY);

        // Baris 2 kolom Summary: di blade ini <th class="text-center"> tanpa warna latar,
        // jadi latarnya putih dan teks wajib gelap. Tanpa override ini, sel judul
        // (Kehadiran/1/2/Total/Lembur Khusus/CT/MA/P1/H/SD) mewarisi font putih dari
        // gaya dasar header A1:..2 di atas → teks putih di atas putih (tak terbaca).
        $sheet->getStyle("{$awalSummary}2:{$akhirSummary}2")->getFont()
            ->setBold(true)->getColor()->setRGB(self::WARNA_TEKS_HEADER);

        // Judul "1" dan "2" harus tetap teks seperti di blade (Excel cenderung mengubahnya jadi angka)
        foreach (self::JUDUL_SUMMARY as $i => $judul) {
            $sheet->getCell($this->hurufKolom($struktur['kolom_summary'] + $i) . '2')
                ->setValueExplicit($judul, DataType::TYPE_STRING);
        }

        // ── Baris 2: nomor tanggal (merah untuk Sabtu/Minggu/libur) ──
        $kolom = $struktur['kolom_awal'] ?? 4;
        foreach ($struktur['minggu'] as $minggu) {
            foreach ($minggu['days'] as $hari) {
                $huruf = $this->hurufKolom($kolom);
                $tgl   = Carbon::parse($struktur['prefix'] . '-' . str_pad((string) $hari, 2, '0', STR_PAD_LEFT));

                if ($this->hariMerah($tgl, $hari, $data['holidays'])) {
                    $sheet->getStyle("{$huruf}2")->getFill()
                        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_LIBUR);
                    $sheet->getStyle("{$huruf}2")->getFont()->getColor()->setRGB('FFFFFF');

                    if ($barisTerakhir >= 3) {
                        $sheet->getStyle("{$huruf}3:{$huruf}{$barisTerakhir}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_LIBUR_MUDA);
                    }
                } else {
                    // Latar sel ini putih, jadi teks wajib gelap — kalau tidak, tanggal "hilang".
                    $sheet->getStyle("{$huruf}2")->getFont()->getColor()->setRGB(self::WARNA_TEKS_HEADER);
                }

                $kolom++;
            }
        }

        // ── Body ──
        if ($barisTerakhir >= 3) {
            $sheet->getStyle("A3:{$kolomTerakhir}{$barisTerakhir}")->applyFromArray([
                'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D9D9D9']]],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical'   => Alignment::VERTICAL_CENTER,
                ],
                'font'      => ['size' => 10],
            ]);

            $sheet->getStyle("A3:C{$barisTerakhir}")->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_LEFT);

            // Kolom summary ditebalkan seperti kelas font-weight-bold di blade
            $sheet->getStyle("{$awalSummary}3:{$akhirSummary}{$barisTerakhir}")->getFont()->setBold(true);
        }

        // ── Sorotan yang bergantung pada nilai (minggu > 16 jam & filter durasi) ──
        $this->sorotNilai($sheet, $struktur, $data, $barisTerakhir);

        // ── Lebar kolom ──
        $sheet->getColumnDimension('A')->setWidth(14);
        $sheet->getColumnDimension('B')->setWidth(30);
        $sheet->getColumnDimension('C')->setWidth(22);
        for ($kolom = 4; $kolom <= $struktur['kolom_terakhir']; $kolom++) {
            $huruf = $this->hurufKolom($kolom);
            $lebar = $kolom >= $struktur['kolom_summary'] ? 11 : 5;
            $sheet->getColumnDimension($huruf)->setWidth($lebar);
        }

        // ── Konfigurasi tampilan lembar ──
        $sheet->freezePane('D3');
        $sheet->getRowDimension(1)->setRowHeight(22);
        $sheet->getRowDimension(2)->setRowHeight(20);

        return [];
    }

    private function sorotNilai(Worksheet $sheet, array $struktur, array $data, int $barisTerakhir): void
    {
        if ($barisTerakhir < 3) {
            return;
        }

        $prefix      = $struktur['prefix'];
        $filterAktif = $this->duration !== null ? strtoupper(trim($this->duration)) : null;

        $baris = 3;
        foreach ($data['data'] as $karyawan) {
            foreach ($struktur['minggu'] as $minggu) {
                $totalMinggu = (float) ($karyawan[$minggu['key']] ?? 0);
                $kolom = $minggu['kolom_awal'];

                foreach ($minggu['days'] as $hari) {
                    $huruf = $this->hurufKolom($kolom);
                    $sel   = "{$huruf}{$baris}";

                    // .week-over: satu minggu tembus 16 jam
                    if ($totalMinggu > 16) {
                        $sheet->getStyle($sel)->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_MINGGU_LEBIH);
                        $sheet->getStyle($sel)->getFont()->getColor()->setRGB('000000');
                    }

                    // Sorotan sel yang cocok dengan filter durasi (blade: #ffeeba / #856404)
                    if ($filterAktif !== null) {
                        $nilaiSel = $karyawan[$prefix . '-' . str_pad((string) $hari, 2, '0', STR_PAD_LEFT)] ?? null;
                        $teksSel  = is_scalar($nilaiSel) ? strtoupper(trim((string) $nilaiSel)) : '';
                        $cocok    = is_numeric($this->duration)
                            ? (is_numeric($nilaiSel) && (float) $nilaiSel === (float) $this->duration)
                            : ($teksSel === $filterAktif);

                        if ($cocok) {
                            $sheet->getStyle($sel)->getFill()
                                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::WARNA_SOROT);
                            $sheet->getStyle($sel)->getFont()
                                ->setBold(true)->getColor()->setRGB(self::WARNA_SOROT_TEKS);
                        }
                    }

                    $kolom++;
                }
            }
            $baris++;
        }
    }

    private function hariMerah(Carbon $tanggal, int $hari, array $holidays): bool
    {
        return $tanggal->isWeekend() || array_key_exists($hari, $holidays);
    }

    private function hurufKolom(int $kolom): string
    {
        $huruf = '';
        while ($kolom > 0) {
            $sisa  = ($kolom - 1) % 26;
            $huruf = chr(65 + $sisa) . $huruf;
            $kolom = (int) (($kolom - $sisa) / 26);
        }

        return $huruf;
    }
}