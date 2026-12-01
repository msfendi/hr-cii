<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Satu sumber perhitungan untuk diagram batang Analisis AI halaman hasil
 * kuesioner: dipakai modal di layar (Chart.js) dan unduhan PDF (dompdf),
 * supaya angka di layar dan di PDF tidak mungkin berbeda.
 *
 * Aturan persentase: jumlah sebutan/komentar dibagi seluruh paket submit.
 * Khusus skor terendah, pembandingnya jumlah jawaban soal itu sendiri
 * (dari tabel distribusi), karena tiap soal punya jumlah jawaban berbeda.
 */
class AnalisisAiChartData
{
    public const WARNA = ['#4e73df', '#1cc88a', '#36b9cc', '#f6c23e', '#858796'];

    /**
     * Bagian analisis yang disembunyikan sementara.
     *
     * 'persons' = Top 3 Personel Paling Banyak Dikomentari. Dimatikan karena angka
     * sebutan nama belum dianggap cukup akurat. Kosongkan array ini ([]) untuk
     * menampilkannya lagi — kartu di halaman, diagram di modal, dan bagian PDF
     * ikut hidup kembali tanpa perubahan lain.
     */
    public const DISEMBUNYIKAN = ['persons'];

    public static function tampil(string $bagian): bool
    {
        return ! in_array($bagian, self::DISEMBUNYIKAN, true);
    }

    /**
     * @param  \App\Models\SatisfactionSurveyAiAnalysis|null  $analisis
     * @param  Collection<int, array<int, int>>  $dist  distribusi skor per question_id
     */
    public static function bangun($analisis, Collection $dist, int $totalResponses): array
    {
        $isi = $analisis ? ($analisis->analysis_json ?? []) : [];
        if (! is_array($isi)) {
            $isi = [];
        }

        $jumlah = fn (array $item) => (int) ($item['evidence_count'] ?? $item['mention_count'] ?? 0);
        $pembanding = max(0, $totalResponses);

        $baris = function (array $items, $batas = null) use ($jumlah, $pembanding) {
            $hasil = [];
            foreach (array_values($items) as $i => $item) {
                if (! is_array($item)) {
                    continue;
                }
                if ($batas !== null && $i >= $batas) {
                    break;
                }
                $n = $jumlah($item);
                $hasil[] = [
                    'label'      => (string) ($item['title'] ?? ''),
                    'jumlah'     => $n,
                    'pembanding' => $pembanding,
                    'persen'     => self::persen($n, $pembanding),
                ];
            }
            return $hasil;
        };

        $barisSkor = [];
        foreach (array_values($isi['scores'] ?? []) as $i => $item) {
            if (! is_array($item) || $i >= 5) {
                continue;
            }
            $qid = (int) ($item['question_id'] ?? 0);
            $sebaran = $qid > 0 && isset($dist[$qid]) ? $dist[$qid] : null;
            $totalSoal = $sebaran ? (int) array_sum(array_map('intval', $sebaran)) : 0;
            $rendah = $sebaran ? (int) ($sebaran[1] ?? 0) + (int) ($sebaran[2] ?? 0) : 0;
            $barisSkor[] = [
                'label'      => (string) ($item['title'] ?? ''),
                'jumlah'     => $rendah,
                'pembanding' => $totalSoal,
                'persen'     => self::persen($rendah, $totalSoal),
                'total_soal' => $totalSoal,
                'rata'       => isset($item['average_score']) ? round((float) $item['average_score'], 2) : null,
                'soal'       => $qid ?: null,
            ];
        }

        $charts = [
            [
                'id' => 'aiChartEsai', 'judul' => 'Dari Jawaban Esai',
                'satuan' => 'sebutan', 'mode' => 'global', 'warna' => self::WARNA,
                'items' => $baris($isi['answers'] ?? []),
            ],
            [
                'id' => 'aiChartPermintaan', 'judul' => 'Top 3 Permintaan Karyawan',
                'satuan' => 'sebutan', 'mode' => 'global', 'warna' => self::WARNA,
                'items' => $baris($isi['requests'] ?? [], 3),
            ],
            [
                'id' => 'aiChartSkor', 'judul' => 'Dari Skor Terendah',
                'satuan' => 'jawaban skor 1-2', 'mode' => 'perItem',
                'warna' => ['#e74a3b', '#f6c23e', '#858796', '#36b9cc', '#4e73df'],
                'items' => $barisSkor,
            ],
            [
                'id' => 'aiChartDepartemen', 'judul' => 'Top 3 Departemen Paling Banyak Dikomentari',
                'satuan' => 'komentar', 'mode' => 'global', 'warna' => self::WARNA,
                'items' => $baris($isi['departments'] ?? [], 3),
            ],
        ];

        if (self::tampil('persons')) {
            $charts[] = [
                'id' => 'aiChartPersonel', 'judul' => 'Top 3 Personel Paling Banyak Dikomentari',
                'satuan' => 'komentar', 'mode' => 'global', 'warna' => self::WARNA,
                'items' => $baris($isi['persons'] ?? [], 3),
            ];
        }

        foreach ($charts as &$chart) {
            $chart['total_jumlah'] = array_sum(array_column($chart['items'], 'jumlah'));
            $chart['persen_total'] = $chart['mode'] === 'global'
                ? self::persen($chart['total_jumlah'], $pembanding)
                : null;
        }
        unset($chart);

        return [
            'sumber' => ['semua' => $pembanding],
            'charts' => $charts,
            'dibuat' => $analisis && $analisis->generated_at ? $analisis->generated_at->copy() : null,
        ];
    }

    public static function persen(int $jumlah, int $pembanding): float
    {
        if ($pembanding <= 0) {
            return 0.0;
        }

        return round($jumlah / $pembanding * 100, 2);
    }

    /** Format Indonesia: 30,41% */
    public static function persenTeks($persen): string
    {
        return number_format((float) $persen, 2, ',', '.') . '%';
    }
}
