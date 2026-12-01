<?php

namespace App\Http\Controllers;

use App\Events\NotificationEvent;
use Illuminate\Http\Request;
use App\Models\InsentifMaster;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\HeatInsentifTemplateExport;
use App\Imports\HeatInsentifImport;
use App\Models\HeatEfficiency;
use App\Models\InsentifApproval;
use App\Models\InsentifRoleFormula;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RealRashid\SweetAlert\Facades\Alert;

class HeatInsentifMasterController extends Controller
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
        $data = DB::table('heat_efficiencies as h')
            ->join('payroll_periods as pp', 'h.period_id', '=', 'pp.id')
            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('h.npk', '=', 'bio.NPK');
            })
            ->select(
                'h.id',
                'h.npk',
                'bio.NAMA_KARYAWAN as name',
                'h.role',
                'pp.name as period',
                'h.efficiency',
                'h.piece',
                'h.date',
                'h.tim',
                'h.group'
            )
            ->where('pp.is_closed', 0)
            ->orderBy('h.date')
            ->get();
        $periods = PayrollPeriod::select('id', 'name')
            ->where('is_closed', 0)
            ->orderBy('id', 'desc')
            ->get();
        // dd($data);
        return view('heat_insentif_master.index', compact('data', 'periods'));
    }

    public function getData($period)
    {
        $biodataUnion = DB::connection('cii')
            ->table('BIODATA')
            ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            ->unionAll(
                DB::connection('cii')
                    ->table('BIODATA_KELUAR')
                    ->select('NPK', 'ID_DEPT', 'SECTION', 'NAMA_KARYAWAN', 'IS_STAFF', DB::raw('CAST(BARCODE AS VARCHAR(50)) AS BARCODE'))
            );
        $data = DB::table('heat_efficiencies as h')
            ->join('payroll_periods as pp', 'h.period_id', '=', 'pp.id')

            ->leftJoinSub($biodataUnion, 'bio', function ($join) {
                $join->on('h.npk', '=', 'bio.NPK');
            })
            ->select(
                'h.id',
                'h.npk',
                'bio.NAMA_KARYAWAN as name',
                'h.role',
                'pp.name as period',
                'h.efficiency',
                'h.piece',
                'h.date',
                'h.tim',
                'h.group'
            )
            ->where('h.period_id', $period)
            ->orderBy('h.date')
            ->get();

        return response()->json($data);
    }

    public function create()
    {
        return view('heat_insentif_master.create');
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

        return redirect()->route('heat-insentif-master.index')
            ->with('success', 'Data berhasil disimpan');
    }

    public function edit($id)
    {
        $data = InsentifMaster::findOrFail($id);
        return view('heat-insentif-master.edit', compact('data'));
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

        return redirect()->route('heat-insentif-master.index')
            ->with('success', 'Data berhasil diupdate');
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $data = HeatEfficiency::findOrFail($id);
        $data->delete();

        event(new NotificationEvent(
            'Heat Seal Insentif!',
            'User : ' . $user->name . ' has deleted Heat Seal Insentif!',
            'danger'
        ));

        Alert::success('Deleted Successfully!', 'Heat Seal Insentif succesfully deleted!');

        return redirect()->route('heat-insentif-master.index')
            ->with('success', 'Data berhasil dihapus');
    }

    public function template()
    {
        return Excel::download(new HeatInsentifTemplateExport, 'template_heat_insentif_master.xlsx');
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

        $component = 'heat_insentif';

        /*
    =====================================
    JIKA INSENTIF → IMPORT EXCEL
    =====================================
    */
        // HeatEfficiency::where('period_id', $period->id)->delete();
        if ($request->is_insentif == 1) {

            Excel::import(
                new HeatInsentifImport($request->period_id),
                $request->file('file')
            );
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
            'Heat Seal Insentif!',
            'User : ' . $user->name . ' has imported Heat Seal Insentif ' . $period->name . '!',
            'success'
        ));

        return back()->with('success', 'Process berhasil dijalankan');
    }

    public function check($period_id)
    {
        $period = PayrollPeriod::findOrFail($period_id);

        $periodStart = $period->start_date;
        $periodEnd   = $period->end_date;

        // dd($periodStart, $periodEnd);


        /*
        |--------------------------------------------------------------------------
        | AMBIL NPK YANG BENAR-BENAR ADA ASSIGNMENT
        |--------------------------------------------------------------------------
        */

        $assignmentNpk = DB::table(DB::raw("
        (
            SELECT * FROM heat_efficiencies
        ) he
    "))->where('he.period_id', $period->id);

        // dd($assignmentNpk->toArray());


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
            // ->where('p.NPK', '=', 'C-00795')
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

        $employees = DB::connection('cii')
            ->query()
            ->fromSub($employeeBase, 'emp')
            ->distinct()
            ->get();

        // dd($employeeBase->get(), $employees);


        /*
    |--------------------------------------------------------------------------
    | FORMULA (TETAP)
    |--------------------------------------------------------------------------
    */

        $heatInsentifFormula = json_decode(
            PayrollComponent::where('code', 'heat_insentif')
                ->value('formula'),
            true
        );


        /*
    |--------------------------------------------------------------------------
    | CALCULATION (LOGIC TIDAK DIUBAH)
    |--------------------------------------------------------------------------
    */

        $results = [];

        foreach ($employees as $employee) {
            $status = $employee->tkk ? 'Resign' : 'Active';

            $heat = $this->calculateHeat(
                $employee,
                $period,
                $heatInsentifFormula,
                $employee->role,
            );

            // 🔹 PERBAIKAN: bulatkan hasil insentif supaya tidak selisih
            // dengan job (GeneratePayrollProcess/V2 membulatkan tiap
            // komponen sebelum dijumlahkan ke grandTotal).
            $heat = round((float) $heat, 0);

            if ($heat <= 0) continue;

            $results[] = [
                'npk' => $employee->NPK,
                'name' => $employee->NAMA_KARYAWAN,
                'heat_insentif' => $heat,
                'dept' => $employee->DEPARTEMENT,
                'role' => $employee->role,
                'tkk' => $employee->tkk,
                'status' => $status
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | GABUNGKAN PER NPK (FIX: 1 NPK 2 ROLE DALAM 1 BULAN)
        |--------------------------------------------------------------------------
        | Sebelum ini, tiap (NPK, role) jadi baris terpisah di $results, jadi
        | kalau 1 NPK punya 2 role dalam periode yang sama, insentifnya muncul
        | sebagai 2 baris berbeda dan TIDAK dijumlah. Di sini digabung jadi 1
        | baris per NPK, insentif diakumulasi, dan role ditampilkan gabungan.
        |--------------------------------------------------------------------------
        */
        $results = $this->mergeInsentifByNpk($results, 'heat_insentif');

        $response = ['data' => $results];

        // ?debug=1 -> tampilkan tanggal pemisah & tim operator yang terdeteksi
        if (request()->boolean('debug') && isset($this->heatContext[$period->id])) {
            $response['debug'] = [
                'split_date' => $this->heatContext[$period->id]['split'],
                'tims'       => $this->heatContext[$period->id]['tims'],
            ];
        }

        return response()->json($response);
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
    | ENGINE (COPY PAYROLL)
    |--------------------------------------------------------------------------
    */

    private function getInsentifByEfficiency($efficiency, $rules)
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

    /*
    |--------------------------------------------------------------------------
    | HEAT SEAL INSENTIF (COPY PAYROLL)
    |--------------------------------------------------------------------------
    */

    private function calculateHeat($employee, $period, $formula, $role)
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
        | KONTEKS PERIODE (OPERATOR + LEMBUR, DI-LOAD SEKALI PER PERIODE)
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

                if (!$this->isHeatOvertimeValid($ctx, $assignment->npk, $dateKey)) {
                    continue;
                }

                $rate = $this->getInsentifByEfficiency(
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

                    if (!$this->isHeatOvertimeValid($ctx, $operator->npk, $operator->date_key)) {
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

                    $total += $this->getInsentifByEfficiency($operator->efficiency, $formula)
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

                    if ($split !== null && $operator->date_key < $split) {
                        continue;
                    }

                    if ($tkkDate && $operator->date_key >= $tkkDate) {
                        continue;
                    }

                    if (!$this->isHeatOvertimeValid($ctx, $operator->npk, $operator->date_key)) {
                        continue;
                    }

                    $npks[$operator->npk] = true;

                    $total += $this->getInsentifByEfficiency($operator->efficiency, $formula)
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
    | Seluruh baris operator periode + data lembur di-load SEKALI, lalu dipakai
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

        // LEMBUR: [npk][Y-m-d] => JUMLAH_JAM_LEMBUR
        $npkList = DB::table('heat_efficiencies')
            ->where('period_id', $period->id)
            ->distinct()
            ->pluck('npk')
            ->all();

        $overtime = [];

        foreach (array_chunk($npkList, 500) as $chunk) {
            $rows = DB::table('overtimes')
                ->whereIn('NPK', $chunk)
                ->whereBetween('OVERTIME_DATE', [
                    $period->start_date,
                    $period->end_date
                ])
                ->get();

            foreach ($rows as $row) {
                $overtime[$row->NPK][$this->heatDateKey($row->OVERTIME_DATE)] = $row->JUMLAH_JAM_LEMBUR;
            }
        }

        $this->heatContext[$period->id] = [
            'operators' => $operators,
            'overtime'  => $overtime,
            'split'     => [],
            'tims'      => [],
        ];

        return $this->heatContext[$period->id];
    }

    /*
    |--------------------------------------------------------------------------
    | VALIDASI LEMBUR / KEHADIRAN
    |--------------------------------------------------------------------------
    | Tidak ada record / kosong / angka -> tetap dihitung.
    | Kode (MA / CT / BR / S1 dll)       -> dilewati.
    | (Sebelumnya closure hanya menerima 1 parameter tetapi dipanggil dengan
    |  2 argumen, sehingga validasi ini tidak pernah bekerja.)
    |--------------------------------------------------------------------------
    */

    private function isHeatOvertimeValid(array $ctx, $npk, string $dateKey): bool
    {
        if (!isset($ctx['overtime'][$npk][$dateKey])) {
            return true;
        }

        $lembur = $ctx['overtime'][$npk][$dateKey];

        if ($lembur === null || $lembur === '') {
            return true;
        }

        return is_numeric($lembur);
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


    private function calculateRoleHeatInsentif(
        $role,
        $dept,
        $totalDeptInsentif,
        $jumlahOperator
    ) {

        $jumlahOperator = max($jumlahOperator, 1);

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
            return $totalDeptInsentif;
        }

        /*
    |--------------------------------------------------------------------------
    | VARIABLE REPLACEMENT
    |--------------------------------------------------------------------------
    */

        $variables = [
            'totalDeptInsentif' => $totalDeptInsentif,
            'jumlahOperator'    => $jumlahOperator,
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

            // hanya izinkan karakter matematika
            if (!preg_match('/^[0-9\.\+\-\*\/\(\) ]+$/', $formula)) {
                throw new \Exception('Invalid formula');
            }

            return eval("return {$formula};");
        } catch (\Throwable $e) {

            return $totalDeptInsentif;
        }
    }
}