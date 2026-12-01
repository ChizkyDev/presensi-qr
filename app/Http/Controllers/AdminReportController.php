<?php

namespace App\Http\Controllers;

use App\Models\IzinSakit;
use App\Models\Kelas;
use App\Models\Presensi;
use App\Models\SesiPresensi;
use App\Models\Siswa;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AdminReportController extends Controller
{
    private const REPORT_TYPES = ['monthly', 'class', 'risk', 'leave', 'subject', 'monthly-summary', 'custom'];

    public function index(Request $request)
    {
        $tab = in_array($request->get('tab'), ['overview', 'class', 'subject', 'export'], true)
            ? $request->get('tab')
            : 'overview';

        $now        = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd   = $now->copy()->endOfMonth();

        // ── Bulan ini vs bulan lalu ──
        $sessionsMonth = $this->sessionsBetween($monthStart, $monthEnd);
        $thisMonth     = $this->summarize($sessionsMonth);

        $lastStart = $now->copy()->subMonthNoOverflow()->startOfMonth();
        $lastMonth = $this->summarize($this->sessionsBetween($lastStart, $lastStart->copy()->endOfMonth()));

        // ── 4 kartu statistik ──
        $schoolAvgRate = $thisMonth['expected'] > 0 ? $thisMonth['rate'] : null;
        $rateDelta = ($thisMonth['expected'] > 0 && $lastMonth['expected'] > 0)
            ? round($thisMonth['rate'] - $lastMonth['rate'], 1)
            : null;

        $atRiskByKelas  = $this->atRiskByKelas();
        $atRiskStudents = array_sum($atRiskByKelas);

        $totalSessions     = SesiPresensi::count();
        $sessionsThisMonth = SesiPresensi::where('created_at', '>=', $monthStart)->count();

        // Izin yang disetujui
        $approvedStatuses = ['diterima', 'approved'];
        $leaveApproved    = IzinSakit::whereIn('status_approve', $approvedStatuses)->count();
        $leaveThisMonth   = IzinSakit::whereIn('status_approve', $approvedStatuses)
            ->whereMonth('tanggal', $now->month)
            ->whereYear('tanggal', $now->year)
            ->count();

        // ── Laporan per kelas (bulan ini) ──
        $classReports = $sessionsMonth->groupBy('kelas_id')->map(function ($group) use ($atRiskByKelas) {
            $kelas = $group->first()->kelas;
            $sum   = $this->summarize($group);

            return [
                'nama_kelas'  => $kelas->nama_lengkap ?? '-',
                'total'       => $kelas->siswa_count ?? 0,
                'present'     => $sum['present'],
                'late'        => $sum['late'],
                'absent'      => $sum['absent'],
                'present_pct' => $sum['present_pct'],
                'late_pct'    => $sum['late_pct'],
                'absent_pct'  => $sum['absent_pct'],
                'rate'        => $sum['rate'],
                'at_risk'     => $atRiskByKelas[$group->first()->kelas_id] ?? 0,
                'status'      => $sum['rate'] >= 90 ? 'Good' : ($sum['rate'] >= 80 ? 'Fair' : 'Poor'),
            ];
        })->sortByDesc('rate')->values()->all();

        $topClasses = array_slice($classReports, 0, 5);

        // ── Laporan per mata pelajaran (bulan ini) ──
        $subjectReports = $sessionsMonth
            ->groupBy(fn ($s) => $this->normalizeSubject($s->mapel))
            ->map(function ($group, $name) {
                $sum = $this->summarize($group);
                return [
                    'name'     => $name,
                    'sessions' => $sum['sessions'],
                    'rate'     => $sum['rate'],
                    'color'    => $this->rateColor($sum['rate']),
                ];
            })->sortByDesc('rate')->values()->all();

        // ── 6 bulan terakhir: tren + mata pelajaran per bulan ──
        $months   = collect(range(5, 0))->map(fn ($i) => $now->copy()->startOfMonth()->subMonths($i));
        $rangeAll = $this->sessionsBetween($months->first(), $monthEnd);
        $byMonth  = $rangeAll->groupBy(fn ($s) => $s->created_at->format('Y-m'));

        $trendLabels = $trendPresent = $trendLate = $trendAbsent = [];
        foreach ($months as $m) {
            $sum = $this->summarize($byMonth->get($m->format('Y-m'), collect()));
            $trendLabels[]  = $m->format('M');
            $trendPresent[] = $sum['present_pct'];
            $trendLate[]    = $sum['late_pct'];
            $trendAbsent[]  = $sum['absent_pct'];
        }
        $trendRange = $months->first()->format('M') . ' – ' . $months->last()->format('M Y');

        $subjectOf   = fn ($s) => $this->normalizeSubject($s->mapel);
        $topSubjects = $rangeAll->groupBy($subjectOf)->map->count()->sortDesc()->take(5)->keys();
        $palette     = ['#1d4ed8', '#2563eb', '#60a5fa', '#93c5fd', '#bfdbfe'];

        $subjectMonthSeries = $topSubjects->values()->map(function ($name, $i) use ($rangeAll, $months, $subjectOf, $palette) {
            $data = $months->map(function ($m) use ($rangeAll, $name, $subjectOf) {
                $group = $rangeAll->filter(fn ($s) =>
                    $subjectOf($s) === $name && $s->created_at->format('Y-m') === $m->format('Y-m'));
                return $this->summarize($group)['rate'];
            })->all();

            return ['name' => $name, 'color' => $palette[$i] ?? '#94a3b8', 'data' => $data];
        })->all();

        // ── Minggu ini (Senin–Jumat) ──
        $weekStart    = $now->copy()->startOfWeek();
        $weekSessions = $this->sessionsBetween($weekStart, $weekStart->copy()->addDays(4)->endOfDay())
            ->groupBy(fn ($s) => $s->created_at->format('Y-m-d'));

        $weekly = [];
        foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri'] as $i => $dayName) {
            $date     = $weekStart->copy()->addDays($i);
            $weekly[] = ['day' => $dayName] + $this->summarize($weekSessions->get($date->format('Y-m-d'), collect()));
        }
        $weekRange = $weekStart->format('M j') . '–' . $weekStart->copy()->addDays(4)->format('j, Y');

        $statusSplit = $thisMonth;
        $kelasList   = Kelas::orderBy('kelas')->orderBy('jurusan')->orderBy('nomor_kelas')->get();

        return view('Dashboard.admin.reports', compact(
            'tab',
            'schoolAvgRate', 'rateDelta', 'atRiskStudents', 'totalSessions', 'sessionsThisMonth',
            'leaveApproved', 'leaveThisMonth',
            'classReports', 'topClasses', 'subjectReports',
            'trendLabels', 'trendPresent', 'trendLate', 'trendAbsent', 'trendRange',
            'subjectMonthSeries', 'months',
            'weekly', 'weekRange', 'statusSplit', 'kelasList'
        ));
    }

    /**
     * Unduh laporan: isi tergantung 'type', format 'pdf' atau 'xlsx'.
     */
    public function exportData(Request $request)
    {
        $request->validate([
            'type'     => ['nullable', 'in:' . implode(',', self::REPORT_TYPES)],
            'format'   => ['nullable', 'in:pdf,xlsx'],
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date', 'after_or_equal:from'],
            'class_id' => ['nullable', 'exists:kelas,id'],
        ]);

        $type    = $request->get('type', 'monthly');
        $format  = $request->get('format', 'xlsx');
        $from    = $request->filled('from') ? Carbon::parse($request->from)->startOfDay() : now()->startOfMonth();
        $to      = $request->filled('to') ? Carbon::parse($request->to)->endOfDay() : now()->endOfDay();
        $classId = $request->filled('class_id') ? (int) $request->class_id : null;

        $report = match ($type) {
            'class'           => $this->classReport($from, $to, $classId),
            'risk'            => $this->riskReport($classId),
            'leave'           => $this->leaveReport($from, $to, $classId),
            'subject'         => $this->subjectReport($from, $to, $classId),
            'monthly-summary' => $this->trendReport(),
            'custom'          => $this->recordsReport($from, $to, $classId),
            default           => $this->monthlyReport($from, $to, $classId),
        };

        $filename = 'attendly-' . $type . '-' . now()->format('Ymd-His') . '.' . $format;

        return $format === 'pdf'
            ? $this->downloadPdf($report, $filename)
            : $this->downloadXlsx($report, $filename);
    }

    // ───────────────────────── Isi tiap laporan ─────────────────────────

    /** Rekap kehadiran per siswa pada periode. */
    private function monthlyReport(Carbon $from, Carbon $to, ?int $classId): array
    {
        $sessions = SesiPresensi::whereBetween('created_at', [$from, $to])
            ->when($classId, fn ($q) => $q->where('kelas_id', $classId))
            ->get(['id', 'kelas_id']);

        $perKelas = $sessions->groupBy('kelas_id')->map->count();

        $counts = Presensi::whereIn('sesi_presensi_id', $sessions->pluck('id'))
            ->select(
                'siswa_id',
                DB::raw("SUM(CASE WHEN status = 'hadir' THEN 1 ELSE 0 END) AS hadir"),
                DB::raw("SUM(CASE WHEN status = 'telat' THEN 1 ELSE 0 END) AS telat")
            )
            ->groupBy('siswa_id')
            ->get()
            ->keyBy('siswa_id');

        $rows = Siswa::with('kelas')
            ->when($classId, fn ($q) => $q->where('kelas_id', $classId))
            ->orderBy('kelas_id')->orderBy('nama')
            ->get()
            ->map(function ($s) use ($perKelas, $counts) {
                $total = $perKelas[$s->kelas_id] ?? 0;
                if ($total === 0) {
                    return null;
                }
                $hadir  = (int) ($counts[$s->id]->hadir ?? 0);
                $telat  = (int) ($counts[$s->id]->telat ?? 0);
                $absent = max(0, $total - $hadir - $telat);

                return [
                    $s->kelas->nama_lengkap ?? '-',
                    (string) $s->nis,
                    $s->nama,
                    $total,
                    $hadir,
                    $telat,
                    $absent,
                    round(($hadir + $telat) / $total * 100, 1),
                ];
            })
            ->filter()->values()->all();

        return [
            'title'    => 'Monthly Attendance Summary',
            'subtitle' => $this->periodLabel($from, $to),
            'headings' => ['Class', 'NIS', 'Student', 'Sessions', 'Present', 'Late', 'Absent', 'Rate (%)'],
            'rows'     => $rows,
        ];
    }

    /** Ringkasan per kelas pada periode. */
    private function classReport(Carbon $from, Carbon $to, ?int $classId): array
    {
        $sessions = $this->sessionsBetween($from, $to, $classId)->groupBy('kelas_id');
        $atRisk   = $this->atRiskByKelas();

        $rows = Kelas::withCount('siswa')
            ->when($classId, fn ($q) => $q->where('id', $classId))
            ->orderBy('kelas')->orderBy('jurusan')->orderBy('nomor_kelas')
            ->get()
            ->map(function ($k) use ($sessions, $atRisk) {
                $sum = $this->summarize($sessions->get($k->id, collect()));
                if ($sum['sessions'] === 0) {
                    return null;
                }

                return [
                    $k->nama_lengkap,
                    $k->siswa_count,
                    $sum['sessions'],
                    $sum['present'],
                    $sum['late'],
                    $sum['absent'],
                    $sum['rate'],
                    $atRisk[$k->id] ?? 0,
                ];
            })
            ->filter()->values()->all();

        return [
            'title'    => 'Per-Class Breakdown Report',
            'subtitle' => $this->periodLabel($from, $to),
            'headings' => ['Class', 'Students', 'Sessions', 'Present', 'Late', 'Absent', 'Rate (%)', 'At Risk (<75%)'],
            'rows'     => $rows,
        ];
    }

    /** Siswa dengan kehadiran di bawah 75% dari seluruh sesi kelasnya. */
    private function riskReport(?int $classId): array
    {
        $sessionsPerKelas = SesiPresensi::select('kelas_id', DB::raw('count(*) as total'))
            ->groupBy('kelas_id')->pluck('total', 'kelas_id');

        $attended = Presensi::whereIn('status', ['hadir', 'telat'])
            ->select('siswa_id', DB::raw('count(*) as total'))
            ->groupBy('siswa_id')->pluck('total', 'siswa_id');

        $rows = Siswa::with('kelas')
            ->when($classId, fn ($q) => $q->where('kelas_id', $classId))
            ->get()
            ->map(function ($s) use ($sessionsPerKelas, $attended) {
                $expected = $sessionsPerKelas[$s->kelas_id] ?? 0;
                if ($expected === 0) {
                    return null;
                }
                $count = $attended[$s->id] ?? 0;
                $rate  = round($count / $expected * 100, 1);
                if ($rate >= 75) {
                    return null;
                }

                return [$s->kelas->nama_lengkap ?? '-', (string) $s->nis, $s->nama, $expected, $count, $rate];
            })
            ->filter()
            ->sortBy(fn ($r) => $r[5])
            ->values()->all();

        return [
            'title'    => 'Student Risk Report',
            'subtitle' => 'Students below 75% attendance (all sessions)',
            'headings' => ['Class', 'NIS', 'Student', 'Sessions', 'Attended', 'Rate (%)'],
            'rows'     => $rows,
        ];
    }

    /** Log pengajuan izin dari tabel izin_sakits. */
    private function leaveReport(Carbon $from, Carbon $to, ?int $classId): array
    {
        $statusLabel = ['pending' => 'Pending', 'diterima' => 'Approved', 'ditolak' => 'Rejected'];

        $rows = IzinSakit::with('siswa.kelas')
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()])
            ->when($classId, fn ($q) => $q->whereHas('siswa', fn ($s) => $s->where('kelas_id', $classId)))
            ->orderByDesc('tanggal')->orderByDesc('id')
            ->get()
            ->map(fn ($r) => [
                $r->kode,
                $r->siswa->nama ?? '-',
                (string) ($r->siswa->nis ?? '-'),
                $r->siswa->kelas->nama_lengkap ?? '-',
                $r->jenis_label,
                Carbon::parse($r->tanggal)->format('Y-m-d'),
                Carbon::parse($r->tanggal_selesai ?? $r->tanggal)->format('Y-m-d'),
                (int) ($r->jumlah_hari ?: 1),
                (string) $r->keterangan,
                $r->kontak_darurat
                    ? $r->kontak_darurat . ($r->hubungan_kontak ? ' (' . $r->hubungan_kontak . ')' : '')
                    : '-',
                $statusLabel[$r->status_approve] ?? ucfirst((string) $r->status_approve),
                $r->created_at?->format('Y-m-d H:i') ?? '-',
            ])
            ->values()->all();

        return [
            'title'    => 'Leave Request Log',
            'subtitle' => $this->periodLabel($from, $to) . ' (by leave start date)',
            'headings' => ['Code', 'Student', 'NIS', 'Class', 'Type', 'Start', 'End', 'Days', 'Reason', 'Emergency Contact', 'Status', 'Submitted'],
            'rows'     => $rows,
        ];
    }

    /** Kehadiran per mata pelajaran dan guru. */
    private function subjectReport(Carbon $from, Carbon $to, ?int $classId): array
    {
        $rows = $this->sessionsBetween($from, $to, $classId)
            ->groupBy(fn ($s) => $this->normalizeSubject($s->mapel) . '|' . $s->guru_id)
            ->map(function ($group) {
                $first   = $group->first();
                $sum     = $this->summarize($group);
                $teacher = $first->guru->nama ?? $first->guru->name ?? '-';

                return [
                    $this->normalizeSubject($first->mapel),
                    $teacher,
                    $sum['sessions'],
                    $sum['present'],
                    $sum['late'],
                    $sum['absent'],
                    $sum['rate'],
                ];
            })
            ->sortBy(fn ($r) => $r[0] . $r[1])
            ->values()->all();

        return [
            'title'    => 'Subject Attendance Report',
            'subtitle' => $this->periodLabel($from, $to),
            'headings' => ['Subject', 'Teacher', 'Sessions', 'Present', 'Late', 'Absent', 'Rate (%)'],
            'rows'     => $rows,
        ];
    }

    /** Total kehadiran per bulan, 6 bulan terakhir. */
    private function trendReport(): array
    {
        $now    = Carbon::now();
        $months = collect(range(5, 0))->map(fn ($i) => $now->copy()->startOfMonth()->subMonths($i));

        $byMonth = $this->sessionsBetween($months->first(), $now->copy()->endOfMonth())
            ->groupBy(fn ($s) => $s->created_at->format('Y-m'));

        $rows = $months->map(function ($m) use ($byMonth) {
            $sum = $this->summarize($byMonth->get($m->format('Y-m'), collect()));

            return [
                $m->format('M Y'),
                $sum['sessions'],
                $sum['expected'],
                $sum['present'],
                $sum['late'],
                $sum['absent'],
                $sum['rate'],
            ];
        })->values()->all();

        return [
            'title'    => 'Monthly Trend Summary',
            'subtitle' => 'Last 6 months',
            'headings' => ['Month', 'Sessions', 'Expected', 'Present', 'Late', 'Absent', 'Rate (%)'],
            'rows'     => $rows,
        ];
    }

    /** Catatan presensi mentah pada rentang tanggal. */
    private function recordsReport(Carbon $from, Carbon $to, ?int $classId): array
    {
        $statusLabel = ['hadir' => 'Present', 'telat' => 'Late', 'izin' => 'Excused', 'sakit' => 'Sick', 'alpha' => 'Absent'];

        $rows = Presensi::with(['siswa.kelas', 'sesiPresensi'])
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()])
            ->when($classId, fn ($q) => $q->whereHas('siswa', fn ($s) => $s->where('kelas_id', $classId)))
            ->orderByDesc('tanggal')->orderByDesc('id')
            ->get()
            ->map(fn ($r) => [
                $r->id,
                $r->siswa->nama ?? 'N/A',
                (string) ($r->siswa->nis ?? '-'),
                $r->siswa->kelas->nama_lengkap ?? '-',
                (string) $r->tanggal,
                (string) ($r->jam_scan ?? '-'),
                $statusLabel[$r->status] ?? ucfirst((string) $r->status),
                $r->sesiPresensi->mapel ?? '-',
            ])
            ->values()->all();

        return [
            'title'    => 'Attendance Records',
            'subtitle' => $this->periodLabel($from, $to),
            'headings' => ['ID', 'Student', 'NIS', 'Class', 'Date', 'Time', 'Status', 'Subject'],
            'rows'     => $rows,
        ];
    }

    // ───────────────────────── Pembuat file ─────────────────────────

    private function downloadXlsx(array $report, string $filename)
    {
        if (!class_exists(Spreadsheet::class)) {
            return back()->with('error', 'Package Excel belum terpasang. Jalankan: composer require phpoffice/phpspreadsheet');
        }

        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\:\[\]]/', ' ', $report['title']), 0, 31));

        $sheet->setCellValue('A1', $report['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', $report['subtitle']);
        $sheet->setCellValue('A3', 'Generated: ' . now()->format('d M Y H:i'));

        $headerRow = 5;
        foreach ($report['headings'] as $i => $heading) {
            $coord = Coordinate::stringFromColumnIndex($i + 1) . $headerRow;
            $sheet->setCellValueExplicit($coord, $heading, DataType::TYPE_STRING);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($report['headings']));
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
        ]);

        foreach ($report['rows'] as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                $coord = Coordinate::stringFromColumnIndex($c + 1) . ($headerRow + 1 + $r);
                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValue($coord, $value);
                } else {
                    // string eksplisit: NIS tidak kehilangan angka nol di depan, teks tidak dibaca sebagai rumus
                    $sheet->setCellValueExplicit($coord, (string) $value, DataType::TYPE_STRING);
                }
            }
        }

        foreach (range(1, count($report['headings'])) as $index) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index))->setAutoSize(true);
        }
        $sheet->freezePane('A' . ($headerRow + 1));

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function downloadPdf(array $report, string $filename)
    {
        if (!class_exists(Pdf::class)) {
            return back()->with('error', 'Package PDF belum terpasang. Jalankan: composer require barryvdh/laravel-dompdf');
        }

        $paper = count($report['headings']) > 7 ? 'landscape' : 'portrait';

        return Pdf::loadView('Dashboard.admin.report_pdf', [
                'title'       => $report['title'],
                'subtitle'    => $report['subtitle'],
                'headings'    => $report['headings'],
                'rows'        => $report['rows'],
                'generatedAt' => now()->format('d M Y H:i'),
            ])
            ->setPaper('a4', $paper)
            ->download($filename);
    }

    private function periodLabel(Carbon $from, Carbon $to): string
    {
        return 'Period: ' . $from->format('d M Y') . ' – ' . $to->format('d M Y');
    }

    // ───────────────────────── Helper perhitungan ─────────────────────────

    /** Sesi dalam rentang waktu, lengkap dengan jumlah siswa kelas dan hitungan hadir/telat. */
    private function sessionsBetween(Carbon $from, Carbon $to, ?int $classId = null)
    {
        return SesiPresensi::whereBetween('created_at', [$from, $to])
            ->when($classId, fn ($q) => $q->where('kelas_id', $classId))
            ->with(['kelas' => fn ($q) => $q->withCount('siswa'), 'guru'])
            ->withCount([
                'presensis as hadir_count' => fn ($q) => $q->where('status', 'hadir'),
                'presensis as telat_count' => fn ($q) => $q->where('status', 'telat'),
            ])
            ->get();
    }

    /** Ringkasan sekumpulan sesi: jumlah dan persentase hadir, telat, absent. */
    private function summarize($sessions): array
    {
        $expected = $sessions->sum(fn ($s) => $s->kelas->siswa_count ?? 0);
        $present  = $sessions->sum('hadir_count');
        $late     = $sessions->sum('telat_count');
        $absent   = max(0, $expected - $present - $late);
        $pct      = fn ($n) => $expected > 0 ? round($n / $expected * 100, 1) : 0;

        return [
            'sessions'    => $sessions->count(),
            'expected'    => $expected,
            'present'     => $present,
            'late'        => $late,
            'absent'      => $absent,
            'present_pct' => $pct($present),
            'late_pct'    => $pct($late),
            'absent_pct'  => $pct($absent),
            'rate'        => $pct($present + $late),
        ];
    }

    /** Jumlah siswa berisiko (kehadiran < 75% dari seluruh sesi kelasnya), per kelas. */
    private function atRiskByKelas(): array
    {
        $sessionsPerKelas = SesiPresensi::select('kelas_id', DB::raw('count(*) as total'))
            ->groupBy('kelas_id')->pluck('total', 'kelas_id');

        $attended = Presensi::whereIn('status', ['hadir', 'telat'])
            ->select('siswa_id', DB::raw('count(*) as total'))
            ->groupBy('siswa_id')->pluck('total', 'siswa_id');

        $result = [];
        foreach (Siswa::get(['id', 'kelas_id']) as $s) {
            $expected = $sessionsPerKelas[$s->kelas_id] ?? 0;
            if ($expected > 0 && (($attended[$s->id] ?? 0) / $expected * 100) < 75) {
                $result[$s->kelas_id] = ($result[$s->kelas_id] ?? 0) + 1;
            }
        }

        return $result;
    }

    private function normalizeSubject($mapel): string
    {
        $name = trim((string) $mapel);
        return $name === '' ? 'Unknown' : mb_convert_case($name, MB_CASE_TITLE, 'UTF-8');
    }

    private function rateColor($rate): string
    {
        return $rate >= 90 ? '#16a34a' : ($rate >= 80 ? '#2563eb' : ($rate >= 70 ? '#f59e0b' : '#ef4444'));
    }
}