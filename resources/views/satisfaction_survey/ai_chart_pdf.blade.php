<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Diagram Batang Analisis AI — Kuesioner Kepuasan Karyawan</title>
<style>
  @page { margin: 16mm 13mm 14mm 13mm; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #2b2d36; }
  h1 { font-size: 15px; margin: 0 0 3px; color: #1d3f86; }
  .sub { font-size: 9.5px; color: #5a5c69; margin: 0 0 10px; line-height: 1.5; }
  .meta { border-top: 2px solid #1d3f86; border-bottom: 1px solid #d1d3e2; padding: 6px 0; margin-bottom: 4px; font-size: 9px; color: #3f4254; }
  .meta span { margin-right: 14px; }
  .note { background: #f4f6fb; border-left: 3px solid #4e73df; padding: 6px 8px; font-size: 9px; color: #3f4254; margin: 8px 0 12px; line-height: 1.5; }
  .chart { margin-bottom: 12px; page-break-inside: avoid; }
  .chart h2 { font-size: 11.5px; margin: 0 0 2px; color: #1d3f86; }
  .chart .ket { font-size: 8.5px; color: #5a5c69; margin: 0 0 5px; line-height: 1.45; }
  table { border-collapse: collapse; width: 100%; }
  td { padding: 4px 5px; vertical-align: middle; border-bottom: 1px solid #eaecf4; }
  td.label { width: 31%; font-size: 9.5px; }
  td.bar { width: 47%; }
  td.pct { width: 10%; text-align: right; font-weight: bold; font-size: 9.5px; white-space: nowrap; }
  td.jml { width: 12%; text-align: right; font-size: 8.5px; color: #5a5c69; white-space: nowrap; }
  .track { width: 100%; background: #eef0f7; height: 9px; }
  .fill { height: 9px; }
  .kosong { font-size: 9px; color: #858796; font-style: italic; padding: 3px 0 6px; }
  .footer { margin-top: 10px; border-top: 1px solid #d1d3e2; padding-top: 5px; font-size: 8px; color: #858796; line-height: 1.5; }
</style>
</head>
<body>
<h1>Diagram Batang Analisis AI — Kuesioner Kepuasan Karyawan</h1>
<div class="sub">Hasil kuesioner kepuasan karyawan (anonim, tanpa NPK/nama). Diagram ini sama dengan yang tampil di modal halaman Hasil Kuesioner.</div>

<div class="meta">
  <span>Dicetak: <strong>{{ now()->format('d/m/Y H:i') }} WIB</strong></span>
  <span>Paket submit: <strong>{{ number_format($totalResponses, 0, ',', '.') }}</strong></span>
  @if(!empty($analisis->source_count))
    <span>Dianalisis AI: <strong>{{ number_format((int) $analisis->source_count, 0, ',', '.') }} paket</strong></span>
  @endif
  @if($payload['dibuat'])
    <span>Analisis dibuat: <strong>{{ $payload['dibuat']->format('d/m/Y H:i') }} WIB</strong></span>
  @endif
</div>

<div class="note">
  Pembanding persentase: <strong>semua paket submit ({{ number_format($payload['sumber']['semua'], 0, ',', '.') }})</strong>.
  Persentase = jumlah sebutan/komentar dibagi jumlah paket submit.
  Khusus skor terendah, pembandingnya jumlah jawaban pada soal itu sendiri.
</div>

@foreach($payload['charts'] as $chart)
  <div class="chart">
    <h2>{{ $loop->iteration }}. {{ $chart['judul'] }}</h2>
    @if(!count($chart['items']))
      <div class="kosong">Belum ada data pada analisis ini.</div>
    @else
      @php
        $ket = $chart['mode'] === 'perItem'
          ? 'Batang = persentase jawaban berskor 1 atau 2 pada soal tersebut (dibanding jumlah jawaban soal itu). Total ' . number_format($chart['total_jumlah'], 0, ',', '.') . ' ' . $chart['satuan'] . '.'
          : 'Total ' . number_format($chart['total_jumlah'], 0, ',', '.') . ' ' . $chart['satuan'] . ' dari ' . number_format($payload['sumber']['semua'], 0, ',', '.') . ' paket submit = ' . \App\Support\AnalisisAiChartData::persenTeks($chart['persen_total']) . ' dari keseluruhan data.';
      @endphp
      <p class="ket">{{ $ket }}</p>
      <table>
        @foreach($chart['items'] as $i => $item)
          @php
            $lebar = min(100, max(0, (float) $item['persen']));
            $warna = $chart['warna'][$i % count($chart['warna'])];
          @endphp
          <tr>
            <td class="label">{{ $item['label'] !== '' ? $item['label'] : '—' }}</td>
            <td class="bar">
              <table style="width:100%;"><tr>
                <td style="padding:0;border:0;width:{{ $lebar > 0 ? $lebar : 0.6 }}%;"><div class="fill" style="background:{{ $warna }};">&nbsp;</div></td>
                <td style="padding:0;border:0;width:{{ 100 - ($lebar > 0 ? $lebar : 0.6) }}%;"><div class="track">&nbsp;</div></td>
              </tr></table>
            </td>
            <td class="pct">{{ \App\Support\AnalisisAiChartData::persenTeks($item['persen']) }}</td>
            <td class="jml">
              {{ number_format($item['jumlah'], 0, ',', '.') }} {{ $chart['satuan'] }}
              @if($chart['mode'] === 'perItem')
                / {{ number_format($item['pembanding'], 0, ',', '.') }} jawaban
                @if($item['rata'] !== null)(rata {{ number_format($item['rata'], 2, ',', '.') }})@endif
              @else
                / {{ number_format($item['pembanding'], 0, ',', '.') }} paket
              @endif
            </td>
          </tr>
        @endforeach
      </table>
    @endif
  </div>
@endforeach

<div class="footer">
  Sumber data: kuesioner kepuasan karyawan, analisis AI tersimpan (scope: semua). Dokumen dibuat otomatis oleh sistem HR-CII PT Chutex —
  angka mengikuti data saat PDF ini diunduh.
</div>
</body>
</html>
