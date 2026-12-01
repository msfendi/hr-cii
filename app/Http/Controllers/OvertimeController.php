<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Exports\OvertimeCalendarExport;
use App\Exports\OvertimeCalendarTemplateExport;
use App\Exports\OvertimeTemplateExport;
use App\Models\Overtime;
use App\Imports\OvertimeImport;
use App\Models\PayrollPeriod;
use App\Support\OvertimeCalendarData;
use App\Models\PKWT;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Facades\Excel;

class OvertimeController extends Controller
{
    public function index()
    {
        $departments = Overtime::select('BAGIAN')->distinct()->get();
        $payrollPeriods = PayrollPeriod::where('is_closed', 0)->get();

        return view('overtime.index', compact('departments', 'payrollPeriods'));
    }

    public function calendarOvertime()
    {
        return view('overtime.calendar');
    }

    public function downloadTemplateOvertime(Request $request)
    {
        $date = $request->input('date');
        $type = $request->input('type', 'sewing');

        if (!$date) {
            return redirect()->back()->with('error', 'Silahkan pilih tanggal.');
        }

        if (!in_array($type, ['sewing', 'non_sewing', 'staff', 'all'])) {
            return redirect()->back()->with('error', 'Silahkan pilih tipe template.');
        }

        $filename = 'template_overtime_' . $type . '_' . $date . '.xlsx';

        return Excel::download(new OvertimeTemplateExport($date, $type), $filename);
    }

    public function importOvertime(Request $request)
    {
        try {
            $request->validate([
                'file' => 'required|mimes:xlsx,xls',
                'dept_group' => 'required|in:sewing,non_sewing,staff',
                'month' => 'required',
            ]);

            $file = $request->file('file');
            $deptGroup = $request->input('dept_group');
            $month = Carbon::parse($request->input('month'))->format('Y-m');

            Excel::import(new OvertimeImport($deptGroup, $month), $file);

            // // INSERT UNTUK HARI HARI SEBELUM KARYAWAN BARU MASUK
            // $newEmployee = PKWT::whereMonth('TMK', Carbon::now()->month)->whereYear('TMK', Carbon::now()->year)->get();

            // foreach ($newEmployee as $employee) {
            //     $tmk = Carbon::parse($employee->TMK);
            //     for ($i = 1; $i < $tmk->day; $i++) {
            //         $loopDate = Carbon::create($tmk->year, $tmk->month, $i);
            //         Overtime::firstOrCreate(
            //             [
            //                 'NPK'          => $employee->NPK,
            //                 'OVERTIME_DATE' => $loopDate->format('Y-m-d'),
            //             ],
            //             [
            //                 'NAMA_KARYAWAN'     => $employee->NAMA_KARYAWAN,
            //                 'BAGIAN'            => $employee->BAGIAN,
            //                 'JUMLAH_JAM_LEMBUR' => 'BR',
            //                 'DAY'               => $loopDate->translatedFormat('l'),
            //                 'DEPT_GROUP'        => $deptGroup,
            //             ]
            //         );
            //     }
            // }

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'success', 'message' => 'Data overtime berhasil diimpor.']);
            }

            return redirect()->back()->with('success', 'Data overtime berhasil diimpor.');
        } catch (\Throwable $th) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['status' => 'error', 'message' => 'Gagal mengimpor data overtime: ' . $th->getMessage()], 500);
            }
            return redirect()->back()->with('error', 'Gagal mengimpor data overtime: ' . $th->getMessage());
        }
    }

    public function getData(Request $request)
    {
        $date = $request->input('date');

        $query = Overtime::query();

        if ($date) {
            $query->whereDate('OVERTIME_DATE', $date);
        }

        if ($request->department_filter) {
            $query->where('DEPT_GROUP', $request->department_filter);
        }

        $overtimes = $query->orderBy('BAGIAN')->orderBy('NPK')->get();
        return response()->json(['data' => $overtimes]);
    }

    public function update(Request $request, $id)
    {
        try {
            // $request->validate([
            //     'jumlah_jam_lembur' => 'required|numeric',
            // ]);

            $overtime = Overtime::findOrFail($id);
            $overtime->update([
                'JUMLAH_JAM_LEMBUR' => $request->jumlah_jam_lembur,
            ]);

            return response()->json(['status' => 'success', 'message' => 'Data overtime berhasil diperbarui.']);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => 'Gagal memperbarui data: ' . $e->getMessage()], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        try {
            $overtime = Overtime::findOrFail($id);
            $overtime->delete();

            return response()->json(['status' => 'success', 'message' => 'Data overtime berhasil dihapus.']);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => 'Gagal menghapus data: ' . $e->getMessage()], 500);
        }
    }

    public function destroyAll(Request $request)
    {
        try {
            $date = $request->input('date');

            if (!$date) {
                return response()->json(['status' => 'error', 'message' => 'Tanggal tidak valid.'], 400);
            }

            $count = Overtime::whereDate('OVERTIME_DATE', $date)->delete();

            return response()->json(['status' => 'success', 'message' => $count . ' data overtime berhasil dihapus.']);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => 'Gagal menghapus data: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Menampilkan data lembur dalam format kalender per bulan.
     * Data di-pivot menjadi satu row per karyawan, kolom = tanggal.
     * Termasuk perhitungan mingguan dan summary (kehadiran, lembur resmi, lembur khusus, dll).
     */
    public function calendarDisplay(Request $request)
    {
        $bulan = $request->input('month', date('Y-m'));

        $hasil = OvertimeCalendarData::bangun(
            $bulan,
            $request->input('duration'),
            $request->input('dept_group')
        );

        return response()->json([
            'data'     => $hasil['data'],
            'weeks'    => $hasil['weeks'],
            'holidays' => $hasil['holidays'],
        ]);
    }

    /**
     * Unduh kalender lembur sebagai Excel.
     *
     * Isi file memakai OvertimeCalendarData — sumber data yang sama dengan
     * tampilan /overtime/calendar — sehingga kolom, urutan baris, dan angka
     * summary selalu identik dengan yang terlihat di layar.
     */
    public function exportCalendar(Request $request)
    {
        $bulan = $request->input('month') ?: $request->input('date');

        if (!$bulan) {
            return redirect()->back()->with('error', 'Silahkan pilih bulan.');
        }

        try {
            $bulan = Carbon::parse($bulan)->format('Y-m');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Bulan tidak valid.');
        }

        // type (nama lama) dan dept_group (dari halaman kalender) sama-sama diterima
        $deptGroup = $request->input('dept_group', $request->input('type', 'all')) ?: 'all';
        if (!in_array($deptGroup, ['sewing', 'non_sewing', 'staff', 'all'], true)) {
            return redirect()->back()->with('error', 'Silahkan pilih tipe export.');
        }

        $duration = $request->input('duration');
        $duration = ($duration === null || trim((string) $duration) === '') ? null : trim((string) $duration);
        if ($duration !== null) {
            $kodeSah = ['MA', 'CT', 'P1', 'H', 'SD', 'BR', 'OUT', 'SDR'];
            $angkaSah = is_numeric($duration) && (float) $duration >= 0 && (float) $duration <= 24;
            if (!$angkaSah && !in_array(strtoupper($duration), $kodeSah, true)) {
                return redirect()->back()->with('error', 'Filter durasi tidak dikenal.');
            }
        }

        $namaBerkas = 'overtime_calendar_' . $deptGroup . '_' . $bulan
            . ($duration !== null ? '_' . strtolower($duration) : '')
            . '.xlsx';

        return Excel::download(
            new OvertimeCalendarExport($bulan, $deptGroup, $duration),
            $namaBerkas
        );
    }

    public function exportCalendarTemplate(Request $request)
    {
        $date = $request->input('date');
        $type = $request->input('type', 'all');

        if (!$date) {
            return redirect()->back()->with('error', 'Silahkan pilih bulan.');
        }

        if (!in_array($type, ['sewing', 'non_sewing', 'staff', 'all'])) {
            return redirect()->back()->with('error', 'Silahkan pilih tipe template.');
        }

        // Accept both Y-m-d and Y-m formats
        $month    = Carbon::parse($date)->format('Y-m');
        $filename = 'template_kalender_' . $type . '_' . $month . '.xlsx';

        return Excel::download(
            new OvertimeCalendarTemplateExport($month, $type),
            $filename
        );
    }
}
