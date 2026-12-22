<?php

namespace App\Http\Controllers;

use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\StudentSession;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class LookupController extends Controller
{
    /**
     * Số ngày cuối tháng mà tháng hiện tại được coi như ĐÃ CHỐT.
     * Trong khoảng này phụ huynh thấy luôn tiền tháng này ở mục "cần đóng",
     * không phải đợi sang tháng sau. 2 = ngày áp chót + ngày cuối tháng.
     */
    private const FEE_CLOSE_DAYS = 2;

    /* Trang tra cứu (nhập mã) */
    public function search()
    {
        return view('parent.search', [
            'navActive' => 'p-search',
            'stageTitle' => 'Trang tra cứu phụ huynh',
        ]);
    }

    public function find(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string']]);
        $code = trim($data['code']);

        $student = Student::where('student_code', $code)->first();
        if (! $student) {
            return $this->respondError($request, 'code', 'Không tìm thấy học sinh với mã này.');
        }

        return $this->respondOk($request, 'Đã tìm thấy', route('parent.info', $code));
    }

    /* Thông tin học sinh */
    public function show(string $slug)
    {
        $student = $this->resolve($slug);

        // Đếm lượt phụ huynh tra cứu (bỏ qua khi chính GV đang đăng nhập mở preview).
        // increment() = 1 UPDATE atomic, an toàn khi nhiều PH mở cùng lúc.
        if (! auth()->check()) {
            $student->increment('lookup_count', 1, ['last_viewed_at' => now()]);
        }

        $info = $this->studentInfo($student);
        $weeks = $this->buildWeeks($student, 1, 1);

        // Nhận thông báo Zalo (nhiều bot, xoay theo chỗ trống):
        //  - Đã liên kết → hiện huy hiệu "đã đăng ký" (dùng bot mà HS đang gắn).
        //  - Chưa liên kết → lấy bot CÒN CHỖ (activeZaloBot) để mời đăng ký; hết chỗ → không hiện.
        $teacher = $student->teacher;
        $zaloActive = $teacher && $teacher->zaloActive();
        $linked = $student->zaloLinked();
        $activeBot = $linked ? $student->zaloBot : ($teacher ? $teacher->activeZaloBot() : null);

        $zaloLinked = $linked && $activeBot;
        $zaloReady = ! $linked && $activeBot && ! empty($activeBot->bot_link);
        $zaloCode = $zaloReady ? $student->student_code : null;

        return view('parent.info', array_merge($info, $this->feeOverview($student), [
            'slug' => $slug,
            'navActive' => 'p-info',
            'stageTitle' => 'Thông tin học sinh',
            'weeks' => $weeks,
            'weekIndex' => 1,
            'zaloReady' => $zaloReady,
            'zaloLinked' => $zaloLinked,
            'zaloLink' => $zaloReady ? $activeBot->bot_link : null,
            'zaloCode' => $zaloCode,
            'zaloQrUrl' => route('parent.zalo.qr', $slug),
        ]));
    }

    /** Ảnh QR (PNG) mã hoá link mở bot — bot HS đang gắn, hoặc bot còn chỗ nếu chưa liên kết. */
    public function zaloQr(Request $request, string $slug)
    {
        $student = Student::where('student_code', $slug)->with('teacher')->firstOrFail();
        $teacher = $student->teacher;
        $bot = $student->zaloLinked() ? $student->zaloBot : ($teacher ? $teacher->activeZaloBot() : null);
        abort_unless($bot && ! empty($bot->bot_link), 404);

        $qr = new QrCode(
            data: $bot->bot_link,
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 320,
            margin: 12,
        );
        $result = (new PngWriter())->write($qr);

        $headers = ['Content-Type' => $result->getMimeType()];
        if ($request->boolean('dl')) {
            $headers['Content-Disposition'] = 'attachment; filename="zalo-bot-qr.png"';
        }

        return response($result->getString(), 200, $headers);
    }

    /** Fragment: danh sách chi tiết học phí theo tháng (load thêm khi cuộn). */
    public function feeMonths(Request $request, string $slug)
    {
        $student = $this->resolve($slug);
        $perPage = 5;
        $page = max(0, (int) $request->get('page', 0));

        $alloc = $this->allocateByMonth($this->chargedByMonth($student), $this->paidByMonth($student));
        $monthsDesc = collect($alloc)->keys()->sortDesc()->values();

        $slice = $monthsDesc->slice($page * $perPage, $perPage)->values()->all();
        $months = $this->feeMonthDetail($student, $slice, $alloc);

        return response()->json([
            'html' => view('parent.partials.fee-months', compact('months'))->render(),
            'hasMore' => ($page + 1) * $perPage < $monthsDesc->count(),
        ]);
    }

    /* Lịch sử học (theo tuần) */
    public function history(string $slug)
    {
        $student = $this->resolve($slug);
        $info = $this->studentInfo($student);
        $weeks = $this->buildWeeks($student, 3, 1);

        return view('parent.history', array_merge($info, [
            'slug' => $slug,
            'navActive' => 'p-history',
            'stageTitle' => 'Lịch sử học (theo tuần)',
            'weeks' => $weeks,
            'weekIndex' => 3,
        ]));
    }

    /* ===================== Helpers ===================== */

    private function resolve(string $slug): Student
    {
        return Student::where('student_code', $slug)
            ->with(['classStudents.classroom.schedules', 'teacher', 'payments' => fn ($q) => $q->orderByDesc('paid_at')])
            ->firstOrFail();
    }

    /** Thông tin chung dùng cho cả info + history. */
    private function studentInfo(Student $student): array
    {
        $classes = $student->classStudents->map(fn ($cs) => $cs->classroom)->filter();
        $primaryClass = $classes->first();
        $price = (int) ($student->classStudents->min('price_per_session') ?: 0);

        $balance = $student->balanceDue();
        $unpaidSessions = $price > 0 ? (int) round(max($balance, 0) / $price) : 0;

        // Lịch cố định (gộp các lớp), sắp theo thứ — KHÔNG gồm buổi học bù (một lần)
        $schedules = $classes->flatMap(fn ($c) => $c->schedules->map(fn ($s) => (object) [
            'weekday' => (int) $s->weekday,
            'start' => Carbon::parse($s->start_time)->format('H:i'),
            'end' => Carbon::parse($s->end_time)->format('H:i'),
            'class' => $c->name,
        ]))->sortBy('weekday')->values();

        // Buổi học bù sắp tới (one-off, tách riêng khỏi lịch cố định)
        $makeups = ClassSession::whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->where('type', 'makeup')
            ->whereDate('date', '>=', now()->toDateString())
            ->with(['classroom', 'makeupFor'])
            ->orderBy('date')->orderBy('start_time')
            ->get()
            ->map(fn ($s) => (object) [
                'date' => Carbon::parse($s->date),
                'start' => $s->start_time ? Carbon::parse($s->start_time)->format('H:i') : '',
                'end' => $s->end_time ? Carbon::parse($s->end_time)->format('H:i') : '',
                'class' => $s->classroom?->name,
                'forDate' => $s->makeupFor ? Carbon::parse($s->makeupFor->date) : null,
            ]);

        // 3 nhận xét mới nhất của giáo viên
        $comments = $student->comments()->with('type')
            ->orderByDesc('comment_date')->orderByDesc('id')->limit(3)->get();

        // Giáo án tuần này (T2 → CN) — chỉ hiển thị ngày có title hoặc content
        $wkStart = now()->startOfWeek()->toDateString();
        $wkEnd = now()->endOfWeek()->toDateString();
        $lessons = ClassSession::whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->whereBetween('date', [$wkStart, $wkEnd])
            ->where(fn ($q) => $q->whereNotNull('title')->orWhereNotNull('content'))
            ->orderBy('date')
            ->get()
            ->map(fn ($s) => (object) [
                'id' => $s->id,
                'date' => Carbon::parse($s->date),
                'title' => $s->title,
                'content' => $s->content,
                'submitted' => (bool) $s->attendance_submitted_at,
            ]);

        return [
            'student' => $student,
            'className' => $primaryClass?->name,
            'teacherName' => $student->teacher?->name,
            'balance' => $balance,
            'price' => $price,
            'unpaidSessions' => $unpaidSessions,
            'schedules' => $schedules,
            'makeups' => $makeups,
            'payments' => $student->payments,
            'comments' => $comments,
            'lessons' => $lessons,
            'showFees' => (bool) ($student->show_fees ?? true),
        ];
    }

    /* ===================== Học phí theo tháng ===================== */

    /** [Y-m => tiền phát sinh] từ buổi điểm danh (bỏ buổi xoá mềm). */
    private function chargedByMonth(Student $student)
    {
        return $student->studentSessions()
            ->join('class_sessions', 'student_sessions.class_session_id', '=', 'class_sessions.id')
            ->whereNull('class_sessions.deleted_at')
            ->selectRaw("DATE_FORMAT(class_sessions.date, '%Y-%m') ym, COALESCE(SUM(student_sessions.amount),0) amt")
            ->groupBy('ym')->pluck('amt', 'ym');
    }

    /** [Y-m => tiền đã đóng] theo paid_at. */
    private function paidByMonth(Student $student)
    {
        return $student->payments()
            ->selectRaw("DATE_FORMAT(paid_at, '%Y-%m') ym, COALESCE(SUM(amount),0) amt")
            ->groupBy('ym')->pluck('amt', 'ym');
    }

    /**
     * Phân bổ tiền đã đóng theo FIFO (trừ tháng cũ trước) lên các tháng CÓ phát sinh.
     * Trả [Y-m => (charged, paid = phần được trừ, owed)] — tổng owed = công nợ thực lũy kế.
     */
    private function allocateByMonth($charged, $paid): array
    {
        $months = $charged->keys()->sort()->values(); // tháng có phát sinh, cũ → mới
        $pool = (int) $paid->sum();                    // tổng đã đóng, phân bổ dần
        $alloc = [];
        foreach ($months as $ym) {
            $ch = (int) $charged[$ym];
            $covered = (int) min($pool, $ch);
            $alloc[$ym] = (object) ['charged' => $ch, 'paid' => $covered, 'owed' => $ch - $covered];
            $pool -= $covered;
        }

        return $alloc;
    }

    private function ymLabel(string $ym): string
    {
        [$y, $m] = explode('-', $ym);

        return 'Tháng ' . (int) $m . '/' . $y;
    }

    /** Hôm nay đã nằm trong cửa sổ chốt sớm cuối tháng chưa? */
    private function inFeeCloseWindow(): bool
    {
        $today = now();

        return $today->day > $today->daysInMonth - self::FEE_CLOSE_DAYS;
    }

    /**
     * Số buổi trong tháng CHƯA điểm danh, tính từ hôm nay đến hết tháng.
     * Buổi đã điểm danh / đã báo nghỉ / đã xoá thì không tính — chúng không làm tiền đổi nữa.
     * Dùng cho ghi chú "số tiền có thể thay đổi" khi đã chốt sớm.
     */
    private function pendingSessionsThisMonth(Student $student): int
    {
        $today = now()->startOfDay();
        $eom = now()->endOfMonth()->startOfDay();
        $fmt = fn ($t) => $t ? Carbon::parse($t)->format('H:i:s') : '';

        // Buổi đã tạo trong khoảng (kể cả xoá mềm) — khớp theo class|ngày|giờ
        $existing = ClassSession::withTrashed()
            ->whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->whereBetween('date', [$today->toDateString(), $eom->toDateString()])
            ->get();

        $byKey = [];
        foreach ($existing as $s) {
            $byKey[$s->class_id.'|'.Carbon::parse($s->date)->toDateString().'|'.$fmt($s->start_time)] = $s;
        }

        // Buổi đã chốt rồi thì tiền không đổi nữa
        $settled = fn ($s) => $s->trashed() || $s->attendance_submitted_at || $s->type === 'off';

        $pending = 0;
        $seen = [];

        // 1) Slot từ lịch cố định của các lớp còn đang học
        foreach ($student->classStudents as $cs) {
            if (($cs->status ?? 'active') !== 'active') {
                continue;
            }
            foreach (optional($cs->classroom)->schedules ?? [] as $sch) {
                for ($d = $today->copy(); $d->lte($eom); $d->addDay()) {
                    if ($d->dayOfWeekIso !== (int) $sch->weekday) {
                        continue;
                    }
                    $key = $cs->class_id.'|'.$d->toDateString().'|'.$fmt($sch->start_time);
                    $seen[$key] = true;
                    $s = $byKey[$key] ?? null;
                    if ($s && $settled($s)) {
                        continue;
                    }
                    $pending++;
                }
            }
        }

        // 2) Buổi bù / tạo thủ công không nằm trong lịch cố định
        foreach ($existing as $s) {
            $key = $s->class_id.'|'.Carbon::parse($s->date)->toDateString().'|'.$fmt($s->start_time);
            if (isset($seen[$key]) || $settled($s)) {
                continue;
            }
            $pending++;
        }

        return $pending;
    }

    /**
     * Tháng hiện tại CÒN ĐANG DIỄN RA? = vẫn còn buổi học (lịch cố định hoặc buổi bù)
     * từ hôm nay đến hết tháng. Hết buổi rồi thì coi như đã chốt dù chưa sang tháng mới.
     *
     * Ngoại lệ: trong FEE_CLOSE_DAYS ngày cuối tháng luôn coi là đã chốt, kể cả còn
     * buổi học — để phụ huynh thấy tiền tháng này trong "cần đóng" trước khi hết tháng.
     * Khi đó trang hiện thêm ghi chú số buổi chưa diễn ra (feePendingSessions).
     */
    private function currentMonthOngoing(Student $student): bool
    {
        $today = now()->startOfDay();
        $eom = now()->endOfMonth()->startOfDay();

        // 2 ngày cuối tháng: chốt sớm, không chờ sang tháng mới.
        if ($this->inFeeCloseWindow()) {
            return false;
        }

        // Các thứ trong tuần có lịch cố định (chỉ lớp còn đang học).
        $weekdays = [];
        foreach ($student->classStudents as $cs) {
            if (($cs->status ?? 'active') !== 'active') {
                continue;
            }
            foreach (optional($cs->classroom)->schedules ?? [] as $sch) {
                $weekdays[(int) $sch->weekday] = true;
            }
        }
        for ($d = $today->copy(); $d->lte($eom); $d->addDay()) {
            if (isset($weekdays[$d->dayOfWeekIso])) {
                return true;
            }
        }

        // Hoặc còn buổi học bù (một lần) trong tháng kể từ hôm nay.
        return ClassSession::whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->where('type', 'makeup')
            ->whereBetween('date', [$today->toDateString(), $eom->toDateString()])
            ->exists();
    }

    /** Tổng quan học phí (phân bổ FIFO) cho card + trang chi tiết. */
    private function feeOverview(Student $student, int $perPage = 5): array
    {
        $alloc = $this->allocateByMonth($this->chargedByMonth($student), $this->paidByMonth($student));
        $monthsDesc = collect($alloc)->keys()->sortDesc()->values(); // tháng có phát sinh, mới → cũ

        $curYm = now()->format('Y-m');
        $cur = $alloc[$curYm] ?? (object) ['charged' => 0, 'paid' => 0, 'owed' => 0];
        // Tháng được coi là "đang diễn ra" = tháng hiện tại VÀ còn buổi học sắp tới.
        $ongoingYm = $this->currentMonthOngoing($student) ? $curYm : null;

        $unpaidMonths = $monthsDesc->filter(fn ($ym) => $alloc[$ym]->owed > 0)
            ->map(fn ($ym) => (object) [
                'ym' => $ym, 'label' => $this->ymLabel($ym),
                'owed' => (int) $alloc[$ym]->owed, 'isOngoing' => $ym === $ongoingYm,
            ])->values();

        // Nợ các tháng ĐÃ CHỐT — loại tháng đang diễn ra (tháng đã học xong vẫn được tính vào đây).
        $prevUnpaidMonths = $unpaidMonths->where('isOngoing', false)->values();

        $feeMonths = $this->feeMonthDetail($student, $monthsDesc->slice(0, $perPage)->all(), $alloc, $ongoingYm);

        // Tóm tắt tháng hiện tại: số buổi đã học, đơn giá, và buổi phát sinh mới nhất (log).
        $curDetail = collect($feeMonths)->firstWhere('ym', $curYm);
        $feeLatest = null;
        if ($curDetail) {
            $latest = $curDetail->sessions->where('billable', true)->last(); // sessions cũ→mới ⇒ last = mới nhất
            if ($latest) {
                $feeLatest = (object) [
                    'num' => $latest->num, 'date' => $latest->date,
                    'amount' => $latest->amount, 'isNew' => $latest->isNew,
                ];
            }
        }

        // Đã chốt sớm nhưng trong tháng vẫn còn buổi chưa điểm danh → tiền còn có thể tăng.
        $pendingSessions = $this->inFeeCloseWindow() ? $this->pendingSessionsThisMonth($student) : 0;

        return [
            'feeClosedEarly' => $this->inFeeCloseWindow(),
            'feePendingSessions' => $pendingSessions,
            'feeOngoing' => $ongoingYm !== null,
            'feeCurrentLabel' => $this->ymLabel($curYm),
            'feeCurrentShort' => (int) explode('-', $curYm)[1] . '/' . explode('-', $curYm)[0],
            'feeCurrentCharged' => (int) $cur->charged,
            'feeCurrentPaid' => (int) $cur->paid,
            'feeCurrentOwed' => (int) $cur->owed,
            'feeCurrentAttended' => $curDetail ? (int) $curDetail->attendedCount : 0,
            'feeCurrentPrice' => $curDetail ? $curDetail->pricePerSession : null,
            'feeLatest' => $feeLatest,
            'feeUnpaidMonths' => $unpaidMonths,
            'feeTotalOwed' => (int) $unpaidMonths->sum('owed'),
            'feePrevUnpaidMonths' => $prevUnpaidMonths,
            'feePrevOwed' => (int) $prevUnpaidMonths->sum('owed'),
            'feeMonths' => $feeMonths,
            'feeHasMore' => $monthsDesc->count() > $perPage,
        ];
    }

    /** Chi tiết từng tháng: buổi đi học (ngày/giờ) + buổi nghỉ + tiền (đã phân bổ FIFO). */
    private function feeMonthDetail(Student $student, array $monthKeys, array $alloc, ?string $ongoingYm = null): array
    {
        if (empty($monthKeys)) {
            return [];
        }

        $rows = $student->studentSessions()
            ->join('class_sessions', 'student_sessions.class_session_id', '=', 'class_sessions.id')
            ->whereNull('class_sessions.deleted_at')
            ->whereIn(\DB::raw("DATE_FORMAT(class_sessions.date, '%Y-%m')"), $monthKeys)
            ->orderBy('class_sessions.date')->orderBy('class_sessions.start_time')
            ->get([
                'student_sessions.status', 'student_sessions.amount',
                'student_sessions.created_at', 'class_sessions.date',
                'class_sessions.start_time', 'class_sessions.end_time',
            ]);
        $byMonth = $rows->groupBy(fn ($r) => Carbon::parse($r->date)->format('Y-m'));

        $out = [];
        foreach ($monthKeys as $ym) {
            $sess = $byMonth->get($ym, collect());

            // Danh sách buổi theo thời gian (cũ→mới), đánh số "Buổi N" cho buổi TÍNH TIỀN.
            $num = 0;
            $sessions = $sess->map(function ($r) use (&$num) {
                $billable = in_array($r->status, StudentSession::BILLABLE, true); // present | makeup | absent
                $n = $billable ? ++$num : null;

                return (object) [
                    'num' => $n,
                    'date' => Carbon::parse($r->date),
                    'start' => $r->start_time ? Carbon::parse($r->start_time)->format('H:i') : '',
                    'end' => $r->end_time ? Carbon::parse($r->end_time)->format('H:i') : '',
                    'status' => $r->status,
                    'statusLabel' => match ($r->status) {
                        'makeup' => 'Học bù',
                        'absent' => 'Vắng (không phép)',
                        'excused' => 'Vắng có phép — miễn',
                        default => 'Có mặt',
                    },
                    'amount' => (int) $r->amount,
                    'billable' => $billable,
                    'isNew' => $r->created_at ? Carbon::parse($r->created_at)->isToday() : false,
                ];
            })->values();

            $attendedCount = $sess->whereIn('status', ['present', 'makeup'])->count();
            // Đơn giá/buổi: nếu các buổi tính tiền (amount>0) cùng một mức giá thì trả giá đó; lệch → null.
            $prices = $sessions->where('billable', true)->where('amount', '>', 0)->pluck('amount')->unique();
            $pricePerSession = $prices->count() === 1 ? (int) $prices->first() : null;

            $a = $alloc[$ym] ?? (object) ['charged' => 0, 'paid' => 0, 'owed' => 0];
            $out[] = (object) [
                'ym' => $ym, 'label' => $this->ymLabel($ym), 'isOngoing' => $ym === $ongoingYm,
                'charged' => (int) $a->charged, 'paid' => (int) $a->paid, 'owed' => (int) $a->owed,
                'sessions' => $sessions,
                'attendedCount' => $attendedCount,
                'pricePerSession' => $pricePerSession,
            ];
        }

        return $out;
    }

    /** Sinh dữ liệu lưới tuần (khớp shape parent-week.js). */
    private function buildWeeks(Student $student, int $back, int $fwd): array
    {
        $classIds = $student->classStudents->pluck('class_id');

        // Sessions grouped by date, sort theo giờ để hiển thị ca sớm trước
        $sessByDate = [];
        foreach (ClassSession::whereIn('class_id', $classIds)->orderBy('start_time')->get() as $s) {
            $sessByDate[Carbon::parse($s->date)->toDateString()][] = $s;
        }
        // Attendance keyed theo class_session_id (không phải date) — mỗi ca có bản ghi riêng
        $attBySession = [];
        foreach ($student->studentSessions()->get() as $a) {
            $attBySession[(int) $a->class_session_id] = $a->status;
        }
        // Số ca theo từng weekday để hiển thị "sắp học" đúng số lượng cho ngày tương lai
        $wdCounts = ClassSchedule::whereIn('class_id', $classIds)
            ->get()->groupBy(fn ($s) => (int) $s->weekday)->map->count()->all();
        $firstSched = ClassSchedule::whereIn('class_id', $classIds)->orderBy('start_time')->first();
        $time = $firstSched ? Carbon::parse($firstSched->start_time)->format('H:i') : '';
        $subj = optional($student->classStudents->first()?->classroom)->name ?? '';

        $today = now()->startOfDay();
        $weeks = [];
        for ($w = -$back; $w <= $fwd; $w++) {
            $monday = now()->startOfWeek()->addWeeks($w)->startOfDay();
            $days = $mo = $st = $times = [];
            for ($i = 0; $i < 7; $i++) {
                $day = $monday->copy()->addDays($i);
                $ds = $day->toDateString();
                $days[] = $day->format('d');
                $mo[] = $day->format('m');

                $statuses = [];
                $daySlotTimes = [];
                if (! empty($sessByDate[$ds])) {
                    foreach ($sessByDate[$ds] as $sess) {
                        $statuses[] = match ($sess->type) {
                            'off' => ($sess->off_kind === 'holiday' ? 'holiday' : 'off'),
                            'makeup' => 'makeup',
                            default => match ($attBySession[(int) $sess->id] ?? 'present') {
                                'excused' => 'excused',
                                'absent' => 'absent',
                                default => 'present',
                            },
                        };
                        $daySlotTimes[] = Carbon::parse($sess->start_time)->format('H:i');
                    }
                } elseif ($day->gt($today)) {
                    $wd = $day->dayOfWeekIso;
                    $n = (int) ($wdCounts[$wd] ?? 0);
                    for ($k = 0; $k < $n; $k++) {
                        $statuses[] = 'study';
                    }
                }
                // Rỗng → giữ null để giao diện render ô "không có buổi"
                $st[] = empty($statuses) ? null : $statuses;
                $times[] = $daySlotTimes;
            }
            $weeks[] = [
                'label' => 'Tuần ' . $monday->format('d') . ' – ' . $monday->copy()->addDays(6)->format('d/m/Y'),
                'days' => $days,
                'mo' => $mo,
                'st' => $st,
                'times' => $times,
                'time' => $time,
                'subj' => $subj,
            ];
        }

        return $weeks;
    }
}
