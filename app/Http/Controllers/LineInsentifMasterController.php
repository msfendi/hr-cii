<?php

namespace App\Http\Controllers;

use App\Events\NotificationEvent;
use Illuminate\Http\Request;
use App\Models\InsentifMaster;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\InsentifMasterTemplateExport;
use App\Exports\InsentifTemplateExport;
use App\Exports\LineInsentifTemplateExport;
use App\Imports\InsentifImport;
use App\Imports\InsentifMasterImport;
use App\Imports\LineInsentifImport;
use App\Models\InsentifApproval;
use App\Models\InsentifRoleFormula;
use App\Models\LineEfficiency;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RealRashid\SweetAlert\Facades\Alert;
use Maatwebsite\Excel\Validators\ValidationException as ExcelValidationException;

class LineInsentifMasterController extends Controller
{
    public function index()
    {
        $biodataUnion = DB::connection('cii')
            ->table('BIODATA')
            ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            ->unionAll(
                DB::connection('cii')
                    ->table('BIODATA_KELUAR')
                    ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            );


        $periods = PayrollPeriod::select('id', 'name')
            ->where('is_closed', 0)
            ->orderBy('id', 'desc')
            ->get();

        $data = DB::table('employee_line_assignments as ela')

            ->leftJoin('line_efficiencies as l', function ($join) {
                $join->on('ela.period_id', '=', 'l.period_id')
                    ->on('ela.line_number', '=', 'l.line_number')
                    ->whereNotNull('ela.line_number')
                    ->whereColumn('ela.start_date', 'l.date');
            })

            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('ela.NPK', '=', 'bio.NPK');
            })

            ->leftJoin('DEPT as d', 'd.ID_DEPT', '=', 'bio.ID_DEPT')

            ->join('payroll_periods as pp', 'l.period_id', '=', 'pp.id')
            ->select(
                'ela.id',
                'pp.name as period',
                'ela.npk',
                'bio.NAMA_KARYAWAN as nama',
                'd.DEPARTEMENT as dept',
                'l.efficiency',
                'l.line_number',
                'l.date'
            )
            ->where('pp.is_closed', 0)
            ->orderBy('l.date')
            ->get();
        return view('line_insentif_master.index', compact('data', 'periods'));
    }

    public function getData($period)
    {
        $periods = PayrollPeriod::findOrFail($period);
        $periodEnd = $periods->end_date;

        $biodataUnion = DB::connection('cii')
            ->table('BIODATA')
            ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            ->unionAll(
                DB::connection('cii')
                    ->table('BIODATA_KELUAR')
                    ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            );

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

        $data = DB::table('employee_line_assignments as ela')

            ->leftJoin('line_efficiencies as l', function ($join) {
                $join->on('ela.period_id', '=', 'l.period_id')
                    ->on('ela.line_number', '=', 'l.line_number')
                    ->whereNotNull('ela.line_number')
                    ->whereColumn('ela.start_date', 'l.date');
            })

            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('ela.NPK', '=', 'bio.NPK');
            })


            ->leftJoinSub($nextMutation, 'em', function ($join) {
                $join->on('bio.NPK', '=', 'em.npk');
            })

            ->leftJoin('DEPT as d', function ($join) {
                $join->on(
                    'd.ID_DEPT',
                    '=',
                    DB::raw("
            CASE
                WHEN em.from_dept IS NOT NULL
                THEN em.from_dept
                ELSE bio.ID_DEPT
            END
        ")
                );
            })

            ->join('payroll_periods as pp', 'l.period_id', '=', 'pp.id')
            ->select(
                'ela.id',
                'pp.name as period',
                'ela.npk',
                'bio.NAMA_KARYAWAN as nama',
                'd.DEPARTEMENT as dept',
                'l.efficiency',
                'l.line_number',
                'l.date'
            )
            ->where('l.period_id', $period)
            ->orderBy('l.date')
            ->get();

        return response()->json($data);
    }

    public function create()
    {
        return view('line_insentif_master.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'npk' => 'required',
            'type' => 'required',
            'efficiency' => 'nullable|numeric',
            'piece' => 'nullable|numeric',
        ]);

        InsentifMaster::create($request->all());

        return redirect()->route('line-insentif-master.index')
            ->with('success', 'Data berhasil disimpan');
    }

    public function edit($id)
    {
        $data = InsentifMaster::findOrFail($id);
        return view('line-insentif-master.edit', compact('data'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'npk' => 'required',
            'type' => 'required',
            'efficiency' => 'nullable|numeric',
            'piece' => 'nullable|numeric',
        ]);

        $data = InsentifMaster::findOrFail($id);
        $data->update($request->all());

        return redirect()->route('line-insentif-master.index')
            ->with('success', 'Data berhasil diupdate');
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $data = LineEfficiency::findOrFail($id);
        $data->delete();

        event(new NotificationEvent(
            'Line Insentif!',
            'User : ' . $user->name . ' has deleted Line Insentif!',
            'danger'
        ));

        Alert::success('Deleted Successfully!', 'Line Insentif succesfully deleted!');

        return redirect()->route('line-insentif-master.index')
            ->with('success', 'Data berhasil dihapus');
    }

    public function template()
    {
        return Excel::download(new LineInsentifTemplateExport, 'template_line_insentif_master.xlsx');
    }

    public function import(Request $request)
    {

        $user = Auth::user();
        $period = PayrollPeriod::where('id', '=', $request->period_id)->first();
        $request->validate([
            'period_id'   => 'required|exists:payroll_periods,id',
            'is_insentif' => 'required|in:0,1',
            'file'        => 'required_if:is_insentif,1|mimes:xlsx,xls'
        ]);

        $component = 'sewing_insentif';

        /*
    =====================================
    JIKA INSENTIF → IMPORT EXCEL
    =====================================
    */
        // LineEfficiency::where('period_id', $period->id)->delete();
        if ($request->is_insentif == 1) {

            try {
                Excel::import(new LineInsentifImport($request->period_id), $request->file('file'));

                return response()->json(['message' => 'Import berhasil']);
            } catch (ExcelValidationException $e) {
                $errors = [];
                foreach ($e->failures() as $f) {
                    $errors[] = "Baris {$f->row()} kolom {$f->attribute()}: " . implode(', ', $f->errors());
                }
                return response()->json(['message' => 'Validasi gagal', 'errors' => ['file' => $errors]], 422);
            } catch (\Throwable $e) {
                report($e);
                return response()->json(['message' => $e->getMessage()], 500);
            }
        }

        /*
    =====================================
    GET APPROVAL SETTING
    =====================================
    */

        $setting = DB::table('payroll_settings')
            ->where('component', $component)
            ->first();

        if ($setting) {

            $approvalArray = json_decode($setting->approval, true);

            $approval = [
                json_encode($approvalArray)
            ];

            $waitingStatus = array_fill(
                0,
                count($approvalArray),
                'waiting'
            );

            $progress = [
                [
                    'npk' => json_encode($approvalArray),
                    'status' => json_encode($waitingStatus),
                ]
            ];

            /*
        =====================================
        STATUS AUTO FINISH JIKA NO INSENTIF
        =====================================
        */

            // $status = $request->is_insentif == 1
            //     ? 'pending'
            //     : 'finish';

            InsentifApproval::updateOrCreate(
                [
                    'period_id' => $request->period_id,
                    'payroll_component' => $component
                ],
                [
                    'approval'     => $approval,
                    'progress'     => $progress,
                    'approved_at'  => null,
                    'status'       => 'pending'
                ]
            );
        }


        event(new NotificationEvent(
            'Line Insentif!',
            'User : ' . $user->name . ' has imported Line Insentif ' . $period->name . '!',
            'success'
        ));

        return back()->with('success', 'Process berhasil dijalankan');
    }

    public function check($period_id)
    {
        $period = PayrollPeriod::findOrFail($period_id);

        $periodStart = $period->start_date;
        $periodEnd   = $period->end_date;

        /*
    |--------------------------------------------------------------------------
    | AMBIL NPK YANG ADA ASSIGNMENT
    |--------------------------------------------------------------------------
    */

        $assignmentNpk = DB::table(DB::raw("
        (
            SELECT * FROM employee_line_assignments
        ) ela
    "))->where('ela.period_id', $period->id);

        // dd($assignmentNpk->get());

        /*
    |--------------------------------------------------------------------------
    | EMPLOYEE SOURCE
    |--------------------------------------------------------------------------
    */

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

            ->leftJoinSub($nextMutation, 'em', function ($join) {
                $join->on('emp.NPK', '=', 'em.npk');
            })
            ->leftJoinSub($employeeViolationSummary, 'ev', function ($join) {
                $join->on('emp.NPK', '=', 'ev.npk');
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
            ->leftJoin('sections as s', function ($join) {
                $join->on(
                    DB::raw('TRY_CAST(emp.SECTION AS BIGINT)'),
                    '=',
                    's.id'
                )->where('s.id', '!=', 109);
            })
            ->joinSub(
                DB::table('insentif_role_formulas')
                    ->select('role')
                    ->distinct(),
                'irf',
                function ($join) {
                    $join->on('anpk.role', '=', 'irf.role');
                }
            )
            ->leftJoin('line_efficiencies as le', function ($join) {
                $join->on('le.period_id', '=', 'anpk.period_id')
                    ->on('le.line_number', '=', 'anpk.line_number')
                    ->on('le.date', '=', 'anpk.start_date');
            })
            ->where(function ($q) use ($periodStart, $periodEnd) {
                $q->whereNull('p.TKK')
                    ->orWhereBetween('p.TKK', [$periodStart, $periodEnd]);
            })

            // ->where('emp.NPK', '=', 'C-00796')

            ->select(
                'p.NPK',
                'emp.NAMA_KARYAWAN',
                'anpk.role',
                'anpk.line_number as assignment_line_number',
                'p.TMK',
                'p.TKK as tkk',
                'emp.ID_DEPT',
                'd.DEPARTEMENT as DEPARTEMENT',
                'emp.SECTION as SECTION',
                's.line_start',
                's.line_end',
                DB::raw('COALESCE(ev.violation_percentage, 0) as violation_percentage'),
                DB::raw("
                CASE
                    WHEN em.from_dept IS NOT NULL
                    THEN em.from_dept
                    ELSE emp.ID_DEPT
                END as payroll_dept
                "),
            );

        $employees = DB::connection('cii')
            ->query()
            ->fromSub($employeeBase, 'emp')
            ->distinct()
            ->get();

        // dd($employees);

        /*
    |--------------------------------------------------------------------------
    | GROUP PER NPK + ROLE (FIX DUPLIKAT ROW -> INSENTIF DIHITUNG 2X)
    |--------------------------------------------------------------------------
    | 1 NPK bisa punya beberapa row employee_line_assignments dengan role
    | yang SAMA tapi line_number berbeda (mis. line 8 di sebagian besar
    | hari lalu dipindah sementara ke line 3 di 1 hari). Karena
    | `assignment_line_number` (anpk.line_number) ikut di-SELECT dan
    | seluruh query ini di-DISTINCT, baris dengan line_number berbeda
    | TIDAK collapse jadi 1 baris — malah menghasilkan >1 baris employee
    | untuk NPK yang sama.
    |
    | calculateSewing() sendiri sudah menjumlahkan SEMUA assignment milik
    | NPK tsb untuk role itu (query di dalamnya hanya filter npk + period_id,
    | tidak filter per baris/line_number), jadi kalau baris duplikat ini
    | dibiarkan lolos ke loop di bawah, calculateSewing() akan dipanggil &
    | menghitung ulang TOTAL YANG SAMA beberapa kali — lalu dijumlahkan lagi
    | oleh mergeInsentifByNpk() → itulah sebabnya beberapa karyawan (yang
    | pindah line dalam 1 periode) insentifnya terhitung 2x (atau lebih).
    |
    | Fix: group dulu per (NPK, role) SEBELUM dihitung, supaya
    | calculateSewing() hanya dipanggil SEKALI per kombinasi NPK+role.
    | Line number dari assignment yang ke-collapse tetap dikumpulkan supaya
    | info "Line ..." di kolom line_info tidak hilang.
    |--------------------------------------------------------------------------
    */
        $employees = $employees
            ->groupBy(function ($employee) {
                return $employee->NPK . '|' . strtolower($employee->role ?? '');
            })
            ->map(function ($group) {
                $employee = $group->first();

                $employee->assignment_lines = $group
                    ->pluck('assignment_line_number')
                    ->filter(fn($line) => $line !== null && $line !== '')
                    ->unique()
                    ->sort()
                    ->values();

                return $employee;
            })
            ->values();

        /*
    |--------------------------------------------------------------------------
    | FORMULA
    |--------------------------------------------------------------------------
    */

        $sewingInsentifFormula = json_decode(
            PayrollComponent::where('code', 'sewing_insentif')->value('formula'),
            true
        );

        /*
    |--------------------------------------------------------------------------
    | CALCULATION
    |--------------------------------------------------------------------------
    */

        $results = [];
        // dd(
        //     $employees->groupBy('NPK')
        //         ->map(fn($x) => $x->count())
        //         ->filter(fn($x) => $x > 1)
        // );
        foreach ($employees as $employee) {

            $status = $employee->tkk ? 'Resign' : 'Active';

            $sewing = $this->calculateSewing(
                $employee,
                $period,
                $sewingInsentifFormula,
                $employee->role
            );

            // dd(
            //     $employee,
            //     $period,
            //     $sewingInsentifFormula,
            //     $employee->role
            // );

            // dd($sewing);

            // 🔹 PERBAIKAN: bulatkan hasil insentif supaya tidak selisih
            // dengan job (GeneratePayrollProcess/V2 membulatkan tiap
            // komponen sebelum dijumlahkan ke grandTotal).
            $sewing = round((float) $sewing, 0);

            if ($sewing <= 0) continue;

            $dept = $employee->DEPARTEMENT;

            if ($employee->line_start !== null && $employee->line_end !== null) {
                $dept .= " ({$employee->line_start}-{$employee->line_end})";
            }

            // =========================
            // KETERANGAN LINE
            // - Operator & Supervisor : line spesifik dari employee_line_assignments
            // - Role lain             : range line dari section (sections.line_start - line_end)
            // =========================
            $roleLower = strtolower($employee->role ?? '');

            if (in_array($roleLower, ['operator', 'supervisor'])) {
                $lineInfo = (isset($employee->assignment_lines) && $employee->assignment_lines->isNotEmpty())
                    ? 'Line ' . $employee->assignment_lines->implode(', ')
                    : '-';
            } else {
                $lineInfo = ($employee->line_start !== null && $employee->line_end !== null)
                    ? 'Line ' . $employee->line_start . '-' . $employee->line_end
                    : '-';
            }

            $results[] = [
                'npk' => $employee->NPK,
                'name' => $employee->NAMA_KARYAWAN,
                'dept' => $dept,
                'role' => $employee->role,
                'line_info' => $lineInfo,
                'sewing_insentif' => $sewing,
                'tkk' => $employee->tkk,
                'status' => $status
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | GABUNGKAN PER NPK (FIX: 1 NPK 2 ROLE DALAM 1 BULAN)
        |--------------------------------------------------------------------------
        | Sebelum ini, tiap (NPK, role) jadi baris terpisah di $results, jadi
        | kalau 1 NPK punya 2 role dalam periode yang sama (mis. operator lalu
        | jadi supervisor), insentifnya muncul sebagai 2 baris berbeda dan
        | TIDAK dijumlah. Di sini digabung jadi 1 baris per NPK, insentif
        | diakumulasi, dan role/line_info ditampilkan gabungan.
        |--------------------------------------------------------------------------
        */
        $results = $this->mergeInsentifByNpk($results, 'sewing_insentif');

        return response()->json([
            'data' => $results
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | GABUNGKAN HASIL INSENTIF PER NPK (SUM LINTAS ROLE)
    |--------------------------------------------------------------------------
    */

    private function mergeInsentifByNpk(array $results, string $amountKey): array
    {
        $merged = [];

        foreach ($results as $row) {
            $npk = $row['npk'];

            if (!isset($merged[$npk])) {
                $merged[$npk] = $row;
                $merged[$npk]['role'] = [$row['role']];
                if (array_key_exists('dept', $row)) {
                    $merged[$npk]['dept'] = [$row['dept']];
                }
                if (array_key_exists('line_info', $row)) {
                    $merged[$npk]['line_info'] = [$row['line_info']];
                }
                continue;
            }

            $merged[$npk][$amountKey] += $row[$amountKey];

            if (!in_array($row['role'], $merged[$npk]['role'], true)) {
                $merged[$npk]['role'][] = $row['role'];
            }

            if (array_key_exists('dept', $row) && !in_array($row['dept'], $merged[$npk]['dept'], true)) {
                $merged[$npk]['dept'][] = $row['dept'];
            }

            if (array_key_exists('line_info', $row) && !in_array($row['line_info'], $merged[$npk]['line_info'], true)) {
                $merged[$npk]['line_info'][] = $row['line_info'];
            }
        }

        return array_values(array_map(function ($row) {
            $row['role'] = implode(', ', array_filter($row['role']));

            if (array_key_exists('dept', $row) && is_array($row['dept'])) {
                $row['dept'] = implode(' | ', array_unique(array_filter($row['dept'])));
            }

            if (array_key_exists('line_info', $row) && is_array($row['line_info'])) {
                $filtered = array_filter($row['line_info'], fn($v) => $v !== null && $v !== '-' && $v !== '');
                $row['line_info'] = $filtered ? implode(' | ', array_unique($filtered)) : '-';
            }

            return $row;
        }, $merged));
    }

    /*
    |--------------------------------------------------------------------------
    | SEWING INSENTIF (COPY 1:1 PAYROLL)
    |--------------------------------------------------------------------------
    */

    private function calculateSewing($employee, $period, $formula, $role)
    {
        // dd($role);
        $amount = 0;

        $collectionLinesTest = collect([]);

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
        | LOAD THRESHOLD
        |--------------------------------------------------------------------------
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

        /*
    |--------------------------------------------------------------------------
    | LOAD OVERTIME (ONCE)
    |--------------------------------------------------------------------------
    */
        $overtimes = DB::table('overtimes')
            ->where('NPK', $employee->NPK)
            ->whereBetween('OVERTIME_DATE', [
                $period->start_date,
                $period->end_date
            ])
            ->get()
            ->keyBy(fn($o) => $o->OVERTIME_DATE);


        /*
    |--------------------------------------------------------------------------
    | FUNCTION VALIDATE OVERTIME
    |--------------------------------------------------------------------------
    */
        $isValidOvertime = function ($date) use ($overtimes) {

            if (!isset($overtimes[$date])) {
                return true; // tidak ada overtime → tetap hitung
            }

            $lembur = $overtimes[$date]->JUMLAH_JAM_LEMBUR;

            // NULL → tetap dihitung
            if ($lembur === null || $lembur === '') {
                return true;
            }

            // numeric → tetap dihitung
            if (is_numeric($lembur)) {
                return true;
            }

            // karakter (MA, CT, BR, S1, dll)
            return false;
        };


        /*
        |--------------------------------------------------------------------------
        | OPERATOR
        |--------------------------------------------------------------------------
        */
        $lineViolations = 0;
        if ($role == 'operator' || $role == 'supervisor') {

            /*
            |--------------------------------------------------------------------------
            | GET INITIAL LINE
            |--------------------------------------------------------------------------
            */
            preg_match('/\d+/', $employee->DEPARTEMENT, $matches);
            $defaultLine = $matches[0] ?? null;

            /*
            |--------------------------------------------------------------------------
            | GET ALL LINE EFFICIENCIES
            |--------------------------------------------------------------------------
            */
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

                    // work hours employee
                    'ela.work_hours',

                    // max work hours pada line & tanggal yang sama
                    'max_wh.max_work_hours'
                )

                ->orderBy('le.date')
                ->get();

            // dd($lineefficiencies);

            if (strtolower($role) == 'operator') {

                $lineViolations = DB::table('sewing_violations')
                    ->whereBetween('tanggal', [
                        $period->start_date,
                        $period->end_date
                    ])
                    ->where('id_dept', $employee->ID_DEPT)
                    ->count();
            } elseif (strtolower($role) == 'supervisor') {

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

                $lineViolations = DB::table('sewing_violations')
                    ->whereBetween('tanggal', [
                        $period->start_date,
                        $period->end_date
                    ])
                    ->where('id_dept', $lineDeptId)
                    ->count();
            } else {

                $lineViolations = 0;
            }

            // dd($employee, $lineViolations);

            foreach ($lineefficiencies as $row) {

                /*
                |--------------------------------------------------------------------------
                | CHECK RESIGN (NEW)
                |--------------------------------------------------------------------------
                */
                if ($tkkDate && $row->date >= $tkkDate) {
                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | CHECK OVERTIME
                |--------------------------------------------------------------------------
                */
                if (!$isValidOvertime($row->date)) {
                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | CALCULATE INSENTIF
                |--------------------------------------------------------------------------
                */
                $lineInsentif =
                    $this->getInsentifByEfficiency($row->efficiency, $formula)
                    * $this->workHoursRatio($role, $row->work_hours, $row->max_work_hours);

                $amount += $this->calculateRoleSewingInsentif(
                    $role,
                    'sewing',
                    $lineInsentif,
                    1, //karena hanya 1 line
                    $lineViolations,
                    $employee->violation_percentage
                );
            }
        } else {

            /*
            |--------------------------------------------------------------------------
            | CHIEF / MEKANIK / MEKANIK LEADER
            |--------------------------------------------------------------------------
            */
            $validRoles = ['chief', 'mekanik', 'mekanik_leader', 'section_head'];

            if (!in_array($role, $validRoles)) {
                return $amount;
            }


            $section = DB::table('sections')
                ->whereRaw('id = ?', [(int) $employee->SECTION])
                ->select('line_start', 'line_end')
                ->first();

            // dd($employee->SECTION, $section);

            if (!$section) {
                return $amount;
            }

            $lineStart = $section->line_start;
            $lineEnd   = $section->line_end;

            $grouped = DB::table('employee_line_assignments as ela')
                ->join('line_efficiencies as le', function ($join) {
                    $join->on('le.period_id', '=', 'ela.period_id')
                        ->on('le.date', '=', 'ela.start_date');
                })

                // FIX: hanya line yang benar-benar jalan (ada operator/SPV) pada tanggal tsb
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
                    // 'le.line_number',
                    'le.date'
                )

                ->groupBy(
                    'le.date',
                    // 'le.line_number'
                )

                ->orderBy('le.date')
                ->get();

            // dd($grouped);


            $lineViolations = DB::table('sewing_violations')
                ->leftJoin('DEPT as d', 'sewing_violations.id_dept', '=', 'd.ID_DEPT')
                ->whereBetween('sewing_violations.tanggal', [
                    $period->start_date,
                    $period->end_date
                ])
                ->where('d.DEPARTEMENT', 'like', 'LINE %')
                ->whereRaw("
                        CAST(REPLACE(d.DEPARTEMENT,'LINE ','') AS INT)
                        BETWEEN ? AND ?
                    ", [$lineStart, $lineEnd])
                ->count();

            // dd($lineViolations);

            $collectionDay = collect([]);
            $collectionTotalLines = collect([]);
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
                /*
                |--------------------------------------------------------------------------
                | CHECK RESIGN (NEW)
                |--------------------------------------------------------------------------
                */
                if ($tkkDate && $day->date >= $tkkDate) {
                    continue;
                }
                /*
                |----------------------------------
                | CHECK OVERTIME
                |----------------------------------
                */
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
                        $this->getInsentifByEfficiency($line->efficiency, $formula);

                    if ($totalLineInsentif <= 0) {
                        continue;
                    }

                    $collectionLines->push($totalLineInsentif);

                    // dd($grouped, $lines, $totalLineInsentif, $amount);
                }

                // dd($grouped, $collectionLines);

                $amount += $this->calculateRoleSewingInsentif(
                    $role,
                    'sewing',
                    $totalLineInsentif,
                    $jumlahLine->first()->jumlah_line,
                    $lineViolations,
                    $employee->violation_percentage
                );

                $collectionDay->push($amount);
                $collectionTotalLines->push($jumlahLine->first()->jumlah_line);
            }
            // dd($collectionDay->values()->toJson(), $collectionTotalLines->values()->toJson(), $collectionLines->values()->toJson());
        }
        // dd($collectionLinesTest->values()->toJson());
        return $amount;
    }


    /*
    |--------------------------------------------------------------------------
    | ENGINE (COPY PAYROLL)
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | HELPER: RASIO JAM KERJA (OPERATOR / SPV)
    |--------------------------------------------------------------------------
    | Operator : insentif dikali work_hours / max_work_hours (line & tanggal sama).
    |
    | Supervisor : mengikuti Excel "SEWING INCENTIVE" = 2x insentif line penuh.
    |   SPV yang kurang 1 jam saja dari jam kerja line (mis. 8 jam vs 9 jam)
    |   TIDAK dipotong. SPV hanya diproporsikan bila jam kerjanya di bawah
    |   SPV_FULL_DAY_MIN_HOURS (mis. setengah hari = 4.5 jam).
    |
    | Sebelumnya SPV ikut dikali 8/9 sehingga C-04121 jadi 21.333 padahal
    | seharusnya 24.000.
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

    /*
    |--------------------------------------------------------------------------
    | HELPER: LINE EFFICIENCY YANG BENAR-BENAR JALAN
    |--------------------------------------------------------------------------
    | Untuk Section Head / Chief / Mekanik / Mekanik Leader, insentif dihitung
    | dari efficiency line. Line yang tercatat di line_efficiencies tetapi pada
    | tanggal tsb TIDAK punya operator/SPV (employee_line_assignments) berarti
    | line tidak jalan dan TIDAK boleh dihitung (di Excel line tsb tidak muncul).
    |
    | Contoh: Line 12 tgl 6 Nov 2026 ada efficiency 85% (18.000) tapi tidak ada
    | operator -> sebelumnya ikut terhitung sehingga Section Head / Mekanik
    | Leader Sec A selisih (361.980 vs 351.180, 307.683 vs 298.503).
    */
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

    private function calculateRoleSewingInsentif(
        $role,
        $dept,
        $totalLineInsentif,
        $jumlahLine,
        $violationsCount,
        $employeeViolations,
    ) {

        $jumlahLine = max($jumlahLine, 1);
        // dd($violationsCount);

        /*
    |--------------------------------------------------------------------------
    | GET FORMULA FROM DB (CACHE)
    |--------------------------------------------------------------------------
    */

        $formula = Cache::remember(
            "insentif_formula_{$dept}_{$role}",
            300,
            function () use ($role, $dept) {

                return InsentifRoleFormula::where('role', $role)
                    ->where('dept', $dept)
                    ->value('formula');
            }
        );

        /*
    |--------------------------------------------------------------------------
    | DEFAULT FALLBACK
    |--------------------------------------------------------------------------
    */

        if (!$formula) {
            return $totalLineInsentif;
        }

        /*
    |--------------------------------------------------------------------------
    | VARIABLE REPLACEMENT
    |--------------------------------------------------------------------------
    */

        $variables = [
            'totalLineInsentif' => $totalLineInsentif,
            'jumlahLine'        => $jumlahLine,
            'violationsCount'   => $violationsCount ?? 0,
            'violation_percentage' => $employeeViolations ?? 0
        ];

        foreach ($variables as $key => $value) {
            $formula = str_replace($key, $value, $formula);
        }

        /*
    |--------------------------------------------------------------------------
    | SAFE EVALUATION
    |--------------------------------------------------------------------------
    */

        try {

            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalLineInsentif;
        }
    }
}