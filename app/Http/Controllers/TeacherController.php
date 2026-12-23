<?php

namespace App\Http\Controllers;

use App\Models\AttendanceLog;
use App\Models\Classroom;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\ClassStudent;
use App\Models\ClassStudentPriceLog;
use App\Models\CommentTemplate;
use App\Models\CommentType;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Student;
use App\Models\StudentComment;
use App\Models\StudentSession;
use App\Models\User;
use App\Models\ZaloBotAccount;
use App\Models\ZaloFeeSchedule;
use App\Models\ZaloLog;
use App\Services\ZaloBot;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TeacherController extends Controller
{
    /**
     * Teacher ID đang thao tác.
     * - Giáo viên: chính họ.
     * - Admin: giáo viên đang được chọn xem (bộ lọc), mặc định GV đầu tiên.
     */
    /** Owner đang thao tác (theo tid). */
    private function owner(): ?User
    {
        return User::find($this->tid());
    }

    /** Nếu vượt giới hạn số lớp của gói → trả response lỗi; ngược lại null. Admin luôn bypass. */
    private function guardCanCreateClass(Request $request)
    {
        if (auth()->user()?->isSuperAdmin()) return null;
        $owner = $this->owner();
        if (! $owner || $owner->canCreateClass()) return null;

        return $this->planLimitResponse($request, $owner, 'classes');
    }

    /** Nếu vượt giới hạn số học sinh của gói → trả response lỗi; ngược lại null. Admin bypass. */
    private function guardCanAddStudent(Request $request)
    {
        if (auth()->user()?->isSuperAdmin()) return null;
        $owner = $this->owner();
        if (! $owner || $owner->canAddStudent()) return null;

        return $this->planLimitResponse($request, $owner, 'students');
    }

    /**
     * Response chặn khi chạm giới hạn gói.
     *  - AJAX → JSON 422 giàu dữ liệu (code=plan_limit) để frontend bật popup nâng cấp.
     *  - HTML → redirect /billing (fallback).
     */
    private function planLimitResponse(Request $request, User $owner, string $kind)
    {
        $plan  = $owner->currentPlan();
        $usage = $owner->usage();
        $used  = (int) ($usage[$kind] ?? 0);
        $max   = (int) ($plan->limits[$kind] ?? 0);
        $unit  = $kind === 'classes' ? 'lớp' : 'học sinh';

        // Gói gợi ý nâng cấp: gói public, active, giá cao hơn gói hiện tại (tier kế tiếp).
        $next = Plan::where('is_active', true)->where('is_public', true)
            ->where('price', '>', (int) $plan->price)
            ->orderBy('price')->first();

        $message = "Bạn đã đạt giới hạn gói {$plan->name}.";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'code'        => 'plan_limit',
                'kind'        => $kind,
                'unit'        => $unit,
                'message'     => $message,
                'plan'        => $plan->name,
                'used'        => $used,
                'max'         => $max,
                'upgrade_url' => route('billing.index'),
                'next'        => $next ? [
                    'name'     => $next->name,
                    'classes'  => $next->limits['classes'] ?? null,
                    'students' => $next->limits['students'] ?? null,
                ] : null,
                'errors'      => ['plan' => [$message]], // tương thích cũ
            ], 422);
        }

        return redirect()->route('billing.index')->withErrors(['plan' => $message]);
    }

    private function tid(): int
    {
        $u = auth()->user();
        if ($u && $u->role === 'super_admin') {
            $sel = (int) session('admin_teacher_id');
            if (! $sel || ! User::where('id', $sel)->where('role', 'owner')->exists()) {
                $sel = (int) (User::where('role', 'owner')->orderBy('id')->value('id') ?? 0);
            }

            return $sel;
        }

        return (int) auth()->id();
    }

    /**
     * Validate & normalize slots[] input cho lịch cố định (nhiều ca / thứ).
     * Trả về mảng [{weekday, start_time, end_time}, ...] sạch, không trùng khung giờ trong cùng thứ.
     * Ném ValidationException nếu sai.
     */
    private function normalizeSlots(Request $request): array
    {
        $request->validate([
            'slots' => ['required', 'array', 'min:1'],
            'slots.*.weekday' => ['required', 'integer', 'between:1,7'],
            'slots.*.start_time' => ['required', 'date_format:H:i'],
            'slots.*.end_time' => ['required', 'date_format:H:i'],
        ]);

        $slots = [];
        foreach ($request->input('slots', []) as $i => $s) {
            $wd = (int) ($s['weekday'] ?? 0);
            $st = (string) ($s['start_time'] ?? '');
            $en = (string) ($s['end_time'] ?? '');
            if ($st >= $en) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "slots.$i.end_time" => 'Giờ kết thúc phải sau giờ bắt đầu.',
                ]);
            }
            // Trùng giờ cùng thứ
            foreach ($slots as $o) {
                if ($o['weekday'] === $wd && $st < $o['end_time'] && $en > $o['start_time']) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "slots.$i.start_time" => 'Trùng khung giờ với ca khác cùng thứ.',
                    ]);
                }
            }
            $slots[] = ['weekday' => $wd, 'start_time' => $st, 'end_time' => $en];
        }

        return $slots;
    }

    /* ===================== Tổng quan ===================== */
    public function dashboard()
    {
        $tid = $this->tid();

        $classesActive = Classroom::where('teacher_id', $tid)->where('status', 'active')->count();
        $studentsCount = Student::where('teacher_id', $tid)->count();

        // Buổi hôm nay: lớp active có lịch cố định trùng thứ hôm nay HOẶC có buổi (bù/thường) đúng ngày hôm nay
        // (chỉ tính lớp đã khai giảng: start_date <= hôm nay)
        $todayWd = now()->dayOfWeekIso;
        $todayDate = now()->toDateString();
        $todayClasses = Classroom::where('teacher_id', $tid)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $todayDate))
            ->where(function ($q) use ($todayWd, $todayDate) {
                $q->whereHas('schedules', fn ($x) => $x->where('weekday', $todayWd))
                  ->orWhereHas('sessions', fn ($x) => $x->whereDate('date', $todayDate));
            })
            ->with(['schedules' => fn ($q) => $q->where('weekday', $todayWd)])
            ->withCount('classStudents')
            ->get()
            ->flatMap(function ($c) use ($todayDate) {
                // Lấy toàn bộ session hôm nay của lớp (mỗi ca sinh 1 row, key theo start_time)
                $sessions = ClassSession::where('class_id', $c->id)->whereDate('date', $todayDate)->get()
                    ->keyBy(fn ($s) => (string) $s->start_time);

                // Danh sách ca gốc từ lịch cố định (đã filter weekday = hôm nay)
                $rows = collect();
                foreach ($c->schedules as $sc) {
                    $key = (string) $sc->start_time;
                    $session = $sessions->pull($key);
                    $rows->push((object) [
                        'class' => $c,
                        'start' => $session?->start_time ?: $sc->start_time,
                        'end' => $session?->end_time ?: $sc->end_time,
                        'count' => $c->class_students_count,
                        'done' => (bool) ($session && $session->attendance_submitted_at),
                        'off' => (bool) ($session && $session->type === 'off'),
                        'holiday' => (bool) ($session && $session->type === 'off' && $session->off_kind === 'holiday'),
                        'makeup' => (bool) ($session && $session->type === 'makeup'),
                        'boost' => (bool) ($session && $session->type === 'boost'),
                        'session_id' => $session?->id,
                    ]);
                }
                // Session không match lịch cố định (buổi bù/tạo thủ công) → thêm vào dưới
                foreach ($sessions as $session) {
                    $rows->push((object) [
                        'class' => $c,
                        'start' => $session->start_time,
                        'end' => $session->end_time,
                        'count' => $c->class_students_count,
                        'done' => (bool) $session->attendance_submitted_at,
                        'off' => $session->type === 'off',
                        'holiday' => $session->type === 'off' && $session->off_kind === 'holiday',
                        'makeup' => $session->type === 'makeup',
                        'boost' => $session->type === 'boost',
                        'session_id' => $session->id,
                    ]);
                }

                return $rows;
            })
            ->sortBy('start')
            ->values();

        $revenueMonth = (int) $this->charged($tid)
            ->whereYear('class_sessions.date', now()->year)
            ->whereMonth('class_sessions.date', now()->month)
            ->sum('student_sessions.amount');

        $balances = $this->balances($tid);
        $debtTotal = (int) $balances->filter(fn ($b) => $b > 0)->sum();
        $debtorCount = $balances->filter(fn ($b) => $b > 0)->count();
        $notDoneToday = $todayClasses->filter(fn ($r) => ! $r->done && ! $r->off)->count();

        // Buổi đã báo nghỉ nhưng chưa xếp lịch học bù (bỏ qua buổi được đánh dấu không cần bù)
        $pendingMakeups = ClassSession::where('type', 'off')
            ->where('no_makeup', false)
            ->whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->whereDoesntHave('makeups')
            ->with('classroom')
            ->orderBy('date', 'desc')
            ->get();
        $pendingMakeupCount = $pendingMakeups->count();

        // Buổi học đã qua ngày nhưng CHƯA điểm danh (chưa sinh tiền -> bỏ sót doanh thu)
        $missedAttendance = ClassSession::whereIn('type', ['regular', 'makeup', 'boost'])
            ->whereDate('date', '<', $todayDate)
            ->whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->whereDoesntHave('studentSessions')
            ->with('classroom')
            ->orderBy('date', 'desc')
            ->get();
        $missedAttendanceCount = $missedAttendance->count();

        // Thời khóa biểu tuần — đổi tuần qua ?week (fragment #dash-tkb refetch)
        $weekStart = request('week') ? Carbon::parse(request('week'))->startOfWeek() : now()->startOfWeek();
        ['weekSlots' => $weekSlots, 'weekDates' => $weekDates] = $this->buildWeekSlots($tid, $weekStart);

        return view('teacher.dashboard', compact(
            'classesActive', 'studentsCount', 'todayClasses',
            'revenueMonth', 'debtTotal', 'debtorCount', 'notDoneToday',
            'pendingMakeups', 'pendingMakeupCount',
            'missedAttendance', 'missedAttendanceCount',
            'weekSlots', 'weekDates'
        ));
    }

    /** Fragment TKB tuần (đổi tuần qua ?week) — refetch #dash-tkb trên dashboard, không reload cả trang. */
    public function dashboardTkb(Request $request)
    {
        $weekStart = $request->get('week') ? Carbon::parse($request->get('week'))->startOfWeek() : now()->startOfWeek();

        return view('teacher.partials.dashboard-tkb', $this->buildWeekSlots($this->tid(), $weekStart));
    }

    /** Dựng dữ liệu TKB tuần (weekSlots + weekDates) cho 1 tuần bất kỳ — dùng chung dashboard() + dashboardTkb(). */
    private function buildWeekSlots(int $tid, Carbon $weekStart): array
    {
        $weekDates = collect(range(1, 7))->mapWithKeys(fn ($d) => [$d => $weekStart->copy()->addDays($d - 1)->toDateString()]);
        $fmtTime = fn ($t) => Carbon::parse($t)->format('H:i:s');

        $scheduleRows = ClassSchedule::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid)->where('status', 'active'))
            ->with(['classroom' => fn ($q) => $q->withCount('classStudents')])
            ->get();

        $classIds = $scheduleRows->pluck('class_id')
            ->merge(Classroom::where('teacher_id', $tid)->where('status', 'active')->pluck('id'))
            ->unique()->all();

        $weekSessions = ClassSession::whereIn('class_id', $classIds)
            ->whereBetween('date', [$weekDates[1], $weekDates[7]])
            ->with(['classroom' => fn ($q) => $q->withCount('classStudents')])
            ->get();

        $schedKeySet = $scheduleRows->mapWithKeys(fn ($sc) => [
            $sc->class_id.'|'.$sc->weekday.'|'.$fmtTime($sc->start_time) => true,
        ]);

        $weekSessionMap = $weekSessions->keyBy(
            fn ($s) => $s->class_id.'|'.Carbon::parse($s->date)->toDateString().'|'.$fmtTime($s->start_time)
        );

        $weekSlots = collect(range(1, 7))->mapWithKeys(function ($d) use ($scheduleRows, $weekSessions, $schedKeySet, $weekSessionMap, $weekDates, $fmtTime) {
            $items = collect();

            foreach ($scheduleRows->where('weekday', $d) as $sc) {
                $sess = $weekSessionMap->get($sc->class_id.'|'.$weekDates[$d].'|'.$fmtTime($sc->start_time));
                $items->push((object) [
                    'ad_hoc' => false,
                    'class_id' => $sc->class_id,
                    'classroom' => $sc->classroom,
                    'start_time' => $sc->start_time,
                    'end_time' => $sc->end_time,
                    'session' => $sess,
                    'type' => $sess?->type,
                ]);
            }

            foreach ($weekSessions as $s) {
                if (Carbon::parse($s->date)->dayOfWeekIso !== $d) {
                    continue;
                }
                $key = $s->class_id.'|'.$d.'|'.$fmtTime($s->start_time);
                if ($schedKeySet->has($key)) {
                    continue; // đã render qua schedule cố định
                }
                $items->push((object) [
                    'ad_hoc' => true,
                    'class_id' => $s->class_id,
                    'classroom' => $s->classroom,
                    'start_time' => $s->start_time,
                    'end_time' => $s->end_time,
                    'session' => $s,
                    'type' => $s->type,
                ]);
            }

            return [$d => $items->sortBy(fn ($i) => $fmtTime($i->start_time))->values()];
        });

        return compact('weekSlots', 'weekDates', 'weekStart');
    }

    /* ===================== Danh sách lớp ===================== */
    public function classes(Request $request)
    {
        return view('teacher.classes', $this->buildClassesData($request));
    }

    /** Fragment: bảng danh sách lớp (AJAX refetch). */
    public function classesPartial(Request $request)
    {
        return view('teacher.partials.classes-list', $this->buildClassesData($request));
    }

    private function buildClassesData(Request $request): array
    {
        $tid = $this->tid();
        $q = trim((string) $request->get('q'));
        $grade = (int) $request->get('grade');
        $type = $request->get('type');      // group | tutor_1on1
        $status = $request->get('status');  // active | paused

        $query = Classroom::where('teacher_id', $tid)
            ->with('schedules')
            ->withCount([
                'classStudents',
                'sessions',
                // Lock chỉ khi đã có buổi ĐÃ điểm danh — session tự sinh khi mở trang chưa tính
                'sessions as submitted_count' => fn ($q) => $q->whereNotNull('attendance_submitted_at'),
            ]);
        if ($q !== '') {
            $query->where('name', 'like', "%{$q}%");
        }
        if ($grade) {
            $query->where('grade', $grade);
        }
        if (in_array($type, ['group', 'tutor_1on1'], true)) {
            $query->where('type', $type);
        }

        // Đếm "đang hoạt động" theo bộ lọc khác (không tính lọc trạng thái) cho khỏi mâu thuẫn
        $activeCount = (clone $query)->where('status', 'active')->count();

        if (in_array($status, ['active', 'paused', 'ended'], true)) {
            $query->where('status', $status);
        }
        $classes = $query->orderBy('id')->paginate(10)
            ->withPath(route('teacher.classes'))->appends($request->query());

        return compact('classes', 'activeCount', 'q', 'grade', 'type', 'status');
    }

    /* ===================== Chi tiết lớp ===================== */
    public function classShow(int $id, Request $request)
    {
        return view('teacher.class-detail', $this->buildClassShowData($id, $request));
    }

    /** Fragment: thân trang chi tiết lớp (AJAX refetch). */
    public function classShowPartial(int $id, Request $request)
    {
        return view('teacher.partials.class-detail-body', $this->buildClassShowData($id, $request));
    }

    private function buildClassShowData(int $id, Request $request): array
    {
        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)->with('schedules')
            ->withCount(['sessions as submitted_count' => fn ($q) => $q->whereNotNull('attendance_submitted_at')])
            ->findOrFail($id);

        $students = $class->students()->get()->map(function ($s) use ($class) {
            $alloc = $this->allocateByClass($s);

            return (object) [
                'student' => $s,
                'price' => (int) $s->pivot->price_per_session,
                'balanceClass' => (int) ($alloc[$class->id]['owed'] ?? 0),
            ];
        });

        // Filter buổi theo tuần / tháng
        $period = $request->get('period') === 'week' ? 'week' : 'month';
        if ($period === 'week') {
            $from = now()->startOfWeek();
            $to = now()->endOfWeek();
            $periodLabel = 'Tuần ' . $from->format('d/m') . ' – ' . $to->format('d/m/Y');
        } else {
            $from = now()->startOfMonth();
            $to = now()->endOfMonth();
            $periodLabel = 'Tháng ' . now()->format('m/Y');
        }

        $sessions = ClassSession::where('class_id', $class->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')->get();
        $taught = $sessions->whereIn('type', ['regular', 'makeup', 'boost'])->count();
        $offs = $sessions->where('type', 'off');
        $makeups = $sessions->where('type', 'makeup');

        // Giá mặc định của lớp: ưu tiên giá lưu trên lớp, rồi tới giá HS hiện có, cuối cùng 120k
        $classDefaultPrice = (int) ($class->default_price ?: ($class->classStudents()->value('price_per_session') ?: 120000));

        return compact(
            'class', 'students', 'taught', 'offs', 'makeups', 'period', 'periodLabel', 'sessions', 'classDefaultPrice'
        );
    }

    /* ===================== Danh sách học sinh ===================== */
    public function students(Request $request)
    {
        $data = $this->buildStudentsData($request);

        return view('teacher.students', $data);
    }

    /** Fragment chỉ trả về bảng danh sách — dùng cho AJAX refetch (không kèm layout). */
    public function studentsPartial(Request $request)
    {
        $data = $this->buildStudentsData($request);

        return view('teacher.partials.students-list', $data);
    }

    /** Build data cho cả students() và studentsPartial(). */
    private function buildStudentsData(Request $request): array
    {
        $tid = $this->tid();
        $balances = $this->balances($tid);

        $classId = (int) $request->get('class_id');
        $payStatus = $request->get('pay_status'); // paid | unpaid
        $status = $request->has('status') ? $request->get('status') : 'active'; // active | inactive | '' (tất cả)
        $feeVisibility = $request->get('fee_visibility'); // shown | hidden | '' (tất cả)
        $zalo = $request->get('zalo'); // linked | unlinked | '' (tất cả)
        $q = trim((string) $request->get('q'));

        $query = Student::where('teacher_id', $tid)->with(['classStudents.classroom']);
        if ($classId) {
            $query->whereHas('classStudents', fn ($x) => $x->where('class_id', $classId));
        }
        if ($status === 'active' || $status === 'inactive') {
            $query->where('status', $status);
        }
        if ($feeVisibility === 'shown') {
            $query->where('show_fees', true);
        } elseif ($feeVisibility === 'hidden') {
            $query->where('show_fees', false);
        }
        if ($zalo === 'linked') {
            $query->whereNotNull('zalo_chat_id');
        } elseif ($zalo === 'unlinked') {
            $query->whereNull('zalo_chat_id');
        }
        if ($q !== '') {
            $query->where(fn ($x) => $x->where('full_name', 'like', "%{$q}%")->orWhere('student_code', 'like', "%{$q}%"));
        }

        $students = $query->orderBy('full_name')->get()
            ->map(function ($s) use ($balances) {
                $classes = $s->classStudents->map(fn ($cs) => $cs->classroom)->filter();

                $bal = (int) ($balances[$s->id] ?? 0);

                return (object) [
                    'student' => $s,
                    'classes' => $classes,
                    'grade' => optional($classes->first())->grade,
                    'balance' => $bal,
                    'paid' => $bal <= 0,
                ];
            });

        if ($payStatus === 'paid') {
            $students = $students->where('paid', true)->values();
        } elseif ($payStatus === 'unpaid') {
            $students = $students->where('paid', false)->values();
        }

        // Công nợ tính sau truy vấn nên phân trang thủ công trên collection (10 bản ghi/trang)
        $total = $students->count();
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
        $perPage = 10;
        $students = new \Illuminate\Pagination\LengthAwarePaginator(
            $students->forPage($page, $perPage)->values(),
            $total, $perPage, $page,
            ['path' => route('teacher.students'), 'query' => $request->query()]
        );

        $classList = Classroom::where('teacher_id', $tid)->orderBy('id')->get();
        $zaloOn = (bool) optional($this->owner())->zaloActive();

        return compact('students', 'classList', 'classId', 'status', 'payStatus', 'feeVisibility', 'zalo', 'zaloOn', 'q');
    }

    /* ===================== Hồ sơ học sinh ===================== */
    public function studentShow(int $id)
    {
        return view('teacher.student', $this->buildStudentShowData($id));
    }

    /** Fragment: thân trang hồ sơ học sinh (AJAX refetch). */
    public function studentShowPartial(int $id)
    {
        return view('teacher.partials.student-body', $this->buildStudentShowData($id));
    }

    private function buildStudentShowData(int $id): array
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)
            ->with(['classStudents.classroom', 'payments' => fn ($q) => $q->orderByDesc('paid_at')])
            ->findOrFail($id);

        $enrollments = $student->classStudents->map(fn ($cs) => (object) [
            'name' => optional($cs->classroom)->name,
            'price' => (int) $cs->price_per_session,
        ]);

        $balance = (int) ($this->balances($tid)[$student->id] ?? 0);
        $primaryPrice = (int) ($student->classStudents->min('price_per_session') ?: 0);
        $unpaidSessions = $primaryPrice > 0 ? (int) round($balance / $primaryPrice) : 0;
        $grade = optional($student->classStudents->first()?->classroom)->grade;
        $prefix = auth()->user()->account_prefix;

        // Lịch sử điểm danh (bảng chấm công): buổi nào có mặt/vắng
        $attendance = $student->studentSessions()
            ->with('classSession.classroom')->get()
            ->sortByDesc(fn ($ss) => optional($ss->classSession)->date?->toDateString())
            ->map(fn ($ss) => (object) [
                'date' => optional($ss->classSession)->date,
                'class' => optional(optional($ss->classSession)->classroom)->name,
                'status' => $ss->status,
                'amount' => (int) $ss->amount,
            ])->values();
        $attSummary = (object) [
            'present' => $attendance->where('status', 'present')->count(),
            'makeup' => $attendance->where('status', 'makeup')->count(),
            'excused' => $attendance->where('status', 'excused')->count(),
            'absent' => $attendance->where('status', 'absent')->count(),
        ];

        // Nhận xét của giáo viên, mới nhất trước
        $comments = $student->comments()->with('type')
            ->orderByDesc('comment_date')->orderByDesc('id')->get();

        // Loại + mẫu câu dùng được cho GV này (hệ thống + riêng của GV)
        $commentTypes = CommentType::usableBy($tid)->orderBy('sort')->orderBy('id')->get();
        $commentTemplates = CommentTemplate::usableBy($tid)->orderBy('sort')->orderBy('id')->get();

        // Nhật ký bật/tắt hoạt động, mới nhất trước
        $statusLogs = $student->statusLogs()->with('user')->latest('id')->get();

        return compact(
            'student', 'enrollments', 'balance', 'unpaidSessions', 'grade', 'primaryPrice', 'prefix',
            'attendance', 'attSummary', 'comments', 'commentTypes', 'commentTemplates', 'statusLogs'
        );
    }

    /** Thêm nhận xét cho học sinh (lưu theo ngày). */
    public function storeComment(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);

        $data = $request->validate([
            'comment_date' => ['required', 'date'],
            'comment_type_id' => ['nullable', 'integer'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $comment = $student->comments()->create([
            'teacher_id' => $tid,
            'comment_type_id' => $this->usableTypeId($tid, $data['comment_type_id'] ?? null),
            'comment_date' => $data['comment_date'],
            'body' => $data['body'],
        ]);

        // Báo Zalo cho phụ huynh (kèm ngày + nội dung nhận xét).
        app(ZaloBot::class)->notifyStudent(
            $student,
            '📝 Nhận xét mới về ' . $student->full_name
            . ' (ngày ' . Carbon::parse($data['comment_date'])->format('d/m/Y') . "):\n" . $data['body'],
            'comment'
        );

        return $this->respondOk($request, 'Đã lưu nhận xét.', route('teacher.student', $student->id), [
            'comment' => $this->commentPayload($comment),
        ]);
    }

    /** Nhận xét (theo loại) của học sinh cho 1 ngày — nạp vào composer đa loại. */
    public function commentsForDate(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);
        $date = $request->validate(['date' => ['required', 'date']])['date'];

        $items = $student->comments()->with('type')
            ->whereDate('comment_date', $date)
            ->whereNotNull('comment_type_id')
            ->orderByDesc('id')->get()
            ->groupBy('comment_type_id')
            ->map(fn ($g) => $g->first())
            ->map(fn ($c) => ['type_id' => (int) $c->comment_type_id, 'body' => $c->body, 'rating' => $c->rating])
            ->values();

        return response()->json(['date' => $date, 'items' => $items]);
    }

    /** Đồng bộ nhận xét đa loại cho (học sinh, ngày): mỗi loại 1 nhận xét.
     *  Loại có nội dung → tạo/cập nhật; loại bỏ chọn/để trống → xoá. */
    public function syncComments(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);

        $data = $request->validate([
            'comment_date' => ['required', 'date'],
            'items' => ['array'],
            'items.*.type_id' => ['nullable', 'integer'],
            'items.*.body' => ['nullable', 'string', 'max:2000'],
            'items.*.rating' => ['nullable', 'string', 'in:tot,kha,tb'],
        ]);
        $date = $data['comment_date'];

        $keep = [];
        foreach ($data['items'] ?? [] as $it) {
            $typeId = $this->usableTypeId($tid, $it['type_id'] ?? null);
            $body = trim((string) ($it['body'] ?? ''));
            if (! $typeId || $body === '') {
                continue;
            }
            $rating = in_array($it['rating'] ?? null, ['tot', 'kha', 'tb'], true) ? $it['rating'] : null;
            $student->comments()->updateOrCreate(
                ['teacher_id' => $tid, 'comment_date' => $date, 'comment_type_id' => $typeId],
                ['body' => $body, 'rating' => $rating]
            );
            $keep[] = $typeId;
        }

        // Xoá các loại (đã gắn loại) của ngày này không còn trong danh sách giữ
        $student->comments()->whereDate('comment_date', $date)
            ->whereNotNull('comment_type_id')
            ->whereNotIn('comment_type_id', $keep ?: [0])
            ->delete();

        $comments = $student->comments()->with('type')
            ->whereDate('comment_date', $date)
            ->whereNotNull('comment_type_id')
            ->get()
            ->sortBy(fn ($c) => $c->type?->sort ?? 999)
            ->map(fn ($c) => $this->commentPayload($c))
            ->values();

        // Báo Zalo cho phụ huynh — kèm ngày + NỘI DUNG từng nhận xét (gửi riêng cho từng phụ huynh).
        if ($keep && $comments->isNotEmpty()) {
            $lines = $comments
                ->map(fn ($c) => (! empty($c['name']) ? '• [' . $c['name'] . '] ' : '• ') . $c['body'])
                ->implode("\n");
            app(ZaloBot::class)->notifyStudent(
                $student,
                '📝 Nhận xét mới về ' . $student->full_name
                . ' (ngày ' . Carbon::parse($date)->format('d/m/Y') . "):\n" . $lines,
                'comment'
            );
        }

        return $this->respondOk($request, 'Đã lưu nhận xét.', route('teacher.student', $student->id), [
            'student_id' => $student->id,
            'date' => $date,
            'comments' => $comments,
        ]);
    }

    /** Xoá một nhận xét. */
    public function deleteComment(Request $request, int $id, int $commentId)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);
        $student->comments()->whereKey($commentId)->delete();

        return $this->respondOk($request, 'Đã xoá nhận xét.', route('teacher.student', $student->id));
    }

    /** Payload gọn của 1 nhận xét (cho JS cập nhật badge tại chỗ ở trang điểm danh). */
    private function commentPayload(StudentComment $c): array
    {
        $c->loadMissing('type');

        return [
            'id' => $c->id,
            'student_id' => $c->student_id,
            'type_id' => $c->comment_type_id,
            'icon' => $c->type?->icon,
            'name' => $c->type?->name,
            'color' => $c->type?->color,
            'body' => $c->body,
            'rating' => $c->rating,
            'rating_label' => $c->ratingLabel(),
            'rating_chip' => $c->ratingChip(),
        ];
    }

    /** Xác thực loại nhận xét: chỉ chấp nhận loại hệ thống hoặc loại của chính GV. */
    private function usableTypeId(int $tid, $typeId): ?int
    {
        if (! $typeId) {
            return null;
        }
        $ok = CommentType::whereKey($typeId)
            ->where(fn ($q) => $q->whereNull('teacher_id')->orWhere('teacher_id', $tid))
            ->exists();

        return $ok ? (int) $typeId : null;
    }

    /** Thêm loại nhận xét riêng của giáo viên. */
    public function storeCommentType(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);

        $type = CommentType::create([
            'teacher_id' => $tid,
            'name' => $data['name'],
            'icon' => '📝',
            'color' => 'n',
            'sort' => 99,
            'is_active' => true,
        ]);

        return $this->respondOk($request, 'Đã thêm loại nhận xét.', null, [
            'type' => [
                'id' => $type->id,
                'name' => $type->name,
                'icon' => $type->icon,
                'color' => $type->color,
                'style' => $type->paletteStyle(),
            ],
        ]);
    }

    /** Xoá loại nhận xét của giáo viên (chỉ loại do chính GV tạo). */
    public function deleteCommentType(Request $request, int $id)
    {
        $tid = $this->tid();
        CommentType::where('teacher_id', $tid)->whereKey($id)->delete();

        return $this->respondOk($request, 'Đã xoá loại nhận xét.');
    }

    /** Lưu một mẫu câu riêng của giáo viên. */
    public function storeCommentTemplate(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate([
            'comment_type_id' => ['nullable', 'integer'],
            'body' => ['required', 'string', 'max:500'],
        ]);

        $tpl = CommentTemplate::create([
            'teacher_id' => $tid,
            'comment_type_id' => $this->usableTypeId($tid, $data['comment_type_id'] ?? null),
            'body' => $data['body'],
            'sort' => 99,
            'is_active' => true,
        ]);

        return $this->respondOk($request, 'Đã lưu mẫu câu.', null, [
            'template' => ['id' => $tpl->id, 'type_id' => $tpl->comment_type_id, 'body' => $tpl->body],
        ]);
    }

    /** Xoá một mẫu câu của giáo viên (chỉ mẫu do chính GV tạo). */
    public function deleteCommentTemplate(Request $request, int $id)
    {
        $tid = $this->tid();
        CommentTemplate::where('teacher_id', $tid)->whereKey($id)->delete();

        return $this->respondOk($request, 'Đã xoá mẫu câu.');
    }

    /* ===================== Điểm danh ===================== */
    public function attendance(Request $request)
    {
        return view('teacher.attendance', $this->buildAttendanceData($request));
    }

    /** Fragment: thân trang điểm danh (AJAX refetch). */
    public function attendancePartial(Request $request)
    {
        return view('teacher.partials.attendance-body', $this->buildAttendanceData($request));
    }

    private function buildAttendanceData(Request $request): array
    {
        $tid = $this->tid();
        $classList = Classroom::where('teacher_id', $tid)->where('status', 'active')
            ->with('schedules')->orderBy('id')->get();

        $classId = (int) ($request->get('class_id') ?: $classList->first()?->id);
        $class = $classList->firstWhere('id', $classId) ?: $classList->first();

        // Tuần đang xem
        $weekStart = $request->get('week')
            ? Carbon::parse($request->get('week'))->startOfWeek()
            : now()->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();
        $weekLabel = 'Tuần ' . $weekStart->format('d/m') . ' – ' . $weekEnd->format('d/m/Y');

        $sessions = collect();
        $session = null;
        $rows = collect();
        $logs = collect();
        if ($class) {
            // Tự sinh buổi học theo lịch cố định cho tuần đang xem (tới hết tuần hiện tại)
            $genLimit = now()->endOfWeek();
            foreach ($class->schedules as $sc) {
                $day = $weekStart->copy()->addDays(((int) $sc->weekday) - 1);
                if ($class->start_date && $day->lt($class->start_date->copy()->startOfDay())) {
                    continue;
                }
                if ($day->gt($genLimit)) {
                    continue;
                }
                // Key theo (class_id, date, start_time). Dùng withTrashed để KHÔNG tái sinh
                // buổi đã xóa mềm (giữ nguyên trạng thái "đã xóa" để GV khôi phục).
                $exists = ClassSession::withTrashed()
                    ->where('class_id', $class->id)
                    ->whereDate('date', $day->toDateString())
                    ->where('start_time', $sc->start_time)
                    ->exists();
                if (! $exists) {
                    ClassSession::create([
                        'class_id' => $class->id,
                        'date' => $day->toDateString(),
                        'start_time' => $sc->start_time,
                        'end_time' => $sc->end_time,
                        'type' => 'regular',
                    ]);
                }
            }

            $sessions = ClassSession::withTrashed()
                ->where('class_id', $class->id)
                ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->withCount('makeups')
                ->with('makeupFor')
                ->orderBy('date')->orderBy('start_time')->get();

            $sessionId = (int) ($request->get('session_id') ?: $sessions->first()?->id);
            $session = $sessions->firstWhere('id', $sessionId) ?: $sessions->first();

            if ($session) {
                $existing = StudentSession::where('class_session_id', $session->id)->pluck('status', 'student_id');
                // Chỉ hiển thị học sinh đang hoạt động (đã ngừng hoạt động thì không điểm danh)
                $activeStudents = $class->students()->where('students.status', 'active')->get();

                // Nhận xét đã có của từng HS cho ĐÚNG ngày của buổi này — mỗi loại 1 cái
                $commentByStudent = StudentComment::with('type')
                    ->where('teacher_id', $tid)
                    ->whereIn('student_id', $activeStudents->pluck('id'))
                    ->whereDate('comment_date', Carbon::parse($session->date)->toDateString())
                    ->whereNotNull('comment_type_id')
                    ->orderByDesc('id')->get()
                    ->groupBy('student_id')
                    ->map(fn ($g) => $g->unique('comment_type_id')->sortBy(fn ($c) => $c->type?->sort ?? 999)->values());

                $rows = $activeStudents->map(fn ($s) => (object) [
                    'student' => $s,
                    'price' => (int) $s->pivot->price_per_session,
                    'status' => $existing[$s->id] ?? 'present',
                    'comments' => $commentByStudent->get($s->id) ?? collect(),
                ]);
                $logs = $session->logs()->with('user')->latest('id')->get();
            }
        }
        $total = $rows->whereIn('status', StudentSession::BILLABLE)->sum('price');

        // Tiền ĐÃ CHỐT của buổi (snapshot lúc điểm danh) — dùng cho cảnh báo khi hoàn tác.
        // Khác $total ở trên: $total tính theo đơn giá hiện tại, số này là tiền thật đã ghi sổ.
        $chargedTotal = $session
            ? (int) StudentSession::where('class_session_id', $session->id)->sum('amount')
            : 0;

        // Buổi nghỉ chưa được xếp bù (dùng cho modal "+ Tạo buổi thủ công" khi chọn type=makeup)
        $pendingOffs = collect();
        if ($class) {
            $pendingOffs = ClassSession::where('class_id', $class->id)
                ->where('type', 'off')
                ->where('no_makeup', false)
                ->whereDoesntHave('makeups')
                ->orderByDesc('date')->orderBy('start_time')
                ->get();
        }

        // Loại + mẫu câu nhận xét (cho modal "Nhận xét nhanh" khi điểm danh)
        $commentTypes = CommentType::usableBy($tid)->orderBy('sort')->orderBy('id')->get();
        $commentTemplates = CommentTemplate::usableBy($tid)->orderBy('sort')->orderBy('id')->get();

        return compact(
            'classList', 'class', 'sessions', 'session', 'rows', 'total', 'chargedTotal',
            'weekStart', 'weekEnd', 'weekLabel', 'logs', 'pendingOffs',
            'commentTypes', 'commentTemplates'
        );
    }

    /** Lưu điểm danh: cập nhật student_sessions, ghi submitted_at + log lịch sử */
    public function submitAttendance(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->with('classroom')->findOrFail($sessionId);

        $statuses = (array) $request->input('status', []);
        // Chỉ điểm danh học sinh đang hoạt động — bỏ qua học sinh đã ngừng hoạt động
        $prices = ClassStudent::where('class_id', $session->class_id)
            ->whereHas('student', fn ($q) => $q->where('status', 'active'))
            ->pluck('price_per_session', 'student_id');

        $wasSubmitted = ! is_null($session->attendance_submitted_at);
        $presentCount = 0;
        $totalAmount = 0;
        $snapshot = [];
        $absent = []; // [student_id => status] các em vắng/nghỉ — để báo Zalo cho phụ huynh

        foreach ($prices as $studentId => $price) {
            $st = $statuses[$studentId] ?? 'present';
            if (! in_array($st, StudentSession::STATUSES, true)) {
                $st = 'present';
            }
            $amount = in_array($st, StudentSession::BILLABLE, true) ? (int) $price : 0;

            StudentSession::updateOrCreate(
                ['class_session_id' => $session->id, 'student_id' => $studentId],
                ['status' => $st, 'session_units' => 1, 'amount' => $amount]
            );

            if ($amount > 0) {
                $presentCount++;
            }
            if (in_array($st, ['absent', 'excused'], true)) {
                $absent[(int) $studentId] = $st;
            }
            $totalAmount += $amount;
            $snapshot[] = ['student_id' => (int) $studentId, 'status' => $st, 'amount' => $amount];
        }

        $session->update(['attendance_submitted_at' => now()]);

        AttendanceLog::create([
            'class_session_id' => $session->id,
            'user_id' => $tid,
            'action' => $wasSubmitted ? 'resubmit' : 'submit',
            'present_count' => $presentCount,
            'total_amount' => $totalAmount,
            'snapshot' => $snapshot,
        ]);

        // Báo Zalo cho phụ huynh khi con VẮNG/NGHỉ — chỉ ở lần điểm danh đầu (tránh spam khi sửa lại).
        if (! $wasSubmitted && $absent) {
            $zalo = app(ZaloBot::class);
            $className = $session->classroom->name ?? '';
            $dateLabel = Carbon::parse($session->date)->format('d/m/Y');
            $students = Student::where('teacher_id', $tid)->whereIn('id', array_keys($absent))->get();
            foreach ($students as $s) {
                $kind = ($absent[$s->id] ?? '') === 'excused' ? 'nghỉ có phép' : 'vắng';
                $zalo->notifyStudent(
                    $s,
                    '🚫 ' . $s->full_name . ' ' . $kind . ' buổi'
                    . ($className !== '' ? ' lớp ' . $className : '') . ' ngày ' . $dateLabel . '.',
                    'attendance'
                );
            }
        }

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);
        return $this->respondOk(
            $request,
            'Đã lưu điểm danh lúc ' . now()->format('H:i d/m/Y') . ($wasSubmitted ? ' (cập nhật lại)' : '') . '.',
            $redirectUrl
        );
    }

    /**
     * Hoàn tác điểm danh: xoá toàn bộ bản ghi điểm danh của buổi + bỏ dấu đã điểm danh.
     * Dùng khi giáo viên lỡ điểm danh nhầm buổi — sau khi hoàn tác mới báo nghỉ / xoá buổi được.
     * Tiền của buổi này bị gỡ khỏi công nợ; các lần đã đóng tiền KHÔNG bị ảnh hưởng.
     */
    public function resetAttendance(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);

        if (! $session->attendance_submitted_at) {
            return $this->respondError($request, 'reset', 'Buổi này chưa điểm danh nên không có gì để hoàn tác.', $redirectUrl);
        }

        // Snapshot trước khi xoá để còn lần theo trong lịch sử
        $rows = StudentSession::where('class_session_id', $session->id)->get();
        $snapshot = $rows->map(fn ($r) => [
            'student_id' => (int) $r->student_id,
            'status' => $r->status,
            'amount' => (int) $r->amount,
        ])->all();
        $totalAmount = (int) $rows->sum('amount');

        DB::transaction(function () use ($session, $tid, $snapshot, $totalAmount) {
            StudentSession::where('class_session_id', $session->id)->delete();
            $session->update(['attendance_submitted_at' => null]);

            AttendanceLog::create([
                'class_session_id' => $session->id,
                'user_id' => $tid,
                'action' => 'reset',
                'present_count' => 0,
                'total_amount' => $totalAmount,
                'snapshot' => $snapshot,
            ]);
        });

        return $this->respondOk(
            $request,
            'Đã hoàn tác điểm danh buổi ' . Carbon::parse($session->date)->format('d/m/Y')
                . ' — đã gỡ ' . \App\Support\Money::vnd($totalAmount) . ' khỏi công nợ. Giờ có thể báo nghỉ hoặc điểm danh lại.',
            $redirectUrl
        );
    }

    /** Báo cả lớp nghỉ một buổi: chuyển type=off (không tính tiền), tuỳ chọn tạo buổi học bù */
    public function markSessionOff(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);

        // Đã điểm danh thì không cho báo nghỉ — phải bỏ điểm danh trước (tránh sai lệch tiền đã chốt)
        if ($session->attendance_submitted_at) {
            return $this->respondError($request, 'off', 'Buổi này đã điểm danh — bấm "Hoàn tác điểm danh" trước rồi mới báo nghỉ được.', $redirectUrl);
        }
        if ($session->type === 'off') {
            return $this->respondError($request, 'off', 'Buổi này đã là buổi nghỉ.', $redirectUrl);
        }

        $data = $request->validate([
            'off_kind' => ['nullable', 'in:normal,holiday'],
            'reason' => ['nullable', 'string', 'max:255'],
            'makeup_date' => ['nullable', 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
        ]);

        // Ngày học bù (nếu có) — chỉ chặn khi trùng khung giờ với buổi đã có
        $makeup = null;
        if (! empty($data['makeup_date'])) {
            $mStart = $data['start_time'] ?: $session->start_time;
            $mEnd = $data['end_time'] ?: $session->end_time;
            $overlap = ClassSession::where('class_id', $session->class_id)
                ->whereDate('date', $data['makeup_date'])
                ->where(fn ($q) => $q->where('start_time', '<', $mEnd)->where('end_time', '>', $mStart))
                ->exists();
            if ($overlap) {
                return $this->respondError($request, 'off', 'Ngày này đã có buổi học khác trùng khung giờ. Chọn giờ khác.', $redirectUrl);
            }
        }

        DB::transaction(function () use ($session, $data, &$makeup) {
            // Phòng xa: dọn mọi bản ghi điểm danh lỡ tạo cho buổi này
            StudentSession::where('class_session_id', $session->id)->delete();

            $session->update([
                'type' => 'off',
                'off_kind' => $data['off_kind'] ?? 'normal',
                'note' => $data['reason'] ?? $session->note,
                'attendance_submitted_at' => null,
            ]);

            if (! empty($data['makeup_date'])) {
                $makeup = ClassSession::create([
                    'class_id' => $session->class_id,
                    'date' => $data['makeup_date'],
                    'start_time' => $data['start_time'] ?: $session->start_time,
                    'end_time' => $data['end_time'] ?: $session->end_time,
                    'type' => 'makeup',
                    'makeup_for_id' => $session->id,
                ]);
            }
        });

        $msg = 'Đã báo cả lớp nghỉ buổi ' . Carbon::parse($session->date)->format('d/m/Y') . ' (không tính tiền).';
        if ($makeup) {
            $msg .= ' Đã tạo buổi học bù ngày ' . Carbon::parse($makeup->date)->format('d/m/Y') . '.';
        }

        return $this->respondOk($request, $msg, $redirectUrl);
    }

    /** Hoàn tác báo nghỉ: chuyển buổi off về regular, xoá buổi bù chưa điểm danh (nếu có) */
    public function unmarkSessionOff(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);

        if ($session->type !== 'off') {
            return $this->respondError($request, 'off', 'Buổi này không phải buổi nghỉ.', $redirectUrl);
        }

        DB::transaction(function () use ($session) {
            // Xoá buổi học bù gắn với buổi nghỉ này nếu buổi bù chưa điểm danh
            ClassSession::where('makeup_for_id', $session->id)
                ->whereNull('attendance_submitted_at')
                ->delete();

            $session->update(['type' => 'regular']);
        });

        return $this->respondOk(
            $request,
            'Đã hoàn tác — buổi ' . Carbon::parse($session->date)->format('d/m/Y') . ' trở lại buổi học bình thường.',
            $redirectUrl
        );
    }

    /** Xóa mềm một buổi học. Chỉ cho xóa khi CHƯA điểm danh (tránh mất tiền đã chốt). */
    public function deleteSession(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
        ]);

        if ($session->attendance_submitted_at) {
            return $this->respondError($request, 'delete', 'Buổi này đã điểm danh — bấm "Hoàn tác điểm danh" trước rồi mới xóa được.', $redirectUrl);
        }

        $date = Carbon::parse($session->date)->format('d/m/Y');
        DB::transaction(function () use ($session) {
            // Dọn mọi bản ghi điểm danh lỡ có (để buổi không còn trong mọi thống kê)
            StudentSession::where('class_session_id', $session->id)->delete();
            $session->delete(); // xóa mềm (deleted_at)
        });

        return $this->respondOk($request, 'Đã xóa buổi ' . $date . '.', $redirectUrl);
    }

    /** Khôi phục buổi học đã xóa mềm. */
    public function restoreSession(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::withTrashed()
            ->whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        if ($session->trashed()) {
            $session->restore();
        }

        return $this->respondOk(
            $request,
            'Đã khôi phục buổi ' . Carbon::parse($session->date)->format('d/m/Y') . '.',
            route('teacher.attendance', [
                'class_id' => $session->class_id,
                'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
                'session_id' => $session->id,
            ])
        );
    }

    /** Thêm buổi học bù cho một buổi đã báo nghỉ (xếp lịch bù sau khi nghỉ) */
    public function addMakeup(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);

        if ($session->type !== 'off') {
            return $this->respondError($request, 'off', 'Chỉ tạo buổi học bù cho buổi đã báo nghỉ.', $redirectUrl);
        }
        if ($session->makeups()->exists()) {
            return $this->respondError($request, 'off', 'Buổi nghỉ này đã có buổi học bù.', $redirectUrl);
        }

        $data = $request->validate([
            'makeup_date' => ['required', 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
        ]);

        $mStart = $data['start_time'] ?: $session->start_time;
        $mEnd = $data['end_time'] ?: $session->end_time;
        $overlap = ClassSession::where('class_id', $session->class_id)
            ->whereDate('date', $data['makeup_date'])
            ->where(fn ($q) => $q->where('start_time', '<', $mEnd)->where('end_time', '>', $mStart))
            ->exists();
        if ($overlap) {
            return $this->respondError($request, 'off', 'Ngày này đã có buổi khác trùng khung giờ. Chọn giờ khác.', $redirectUrl);
        }

        $makeup = ClassSession::create([
            'class_id' => $session->class_id,
            'date' => $data['makeup_date'],
            'start_time' => $mStart,
            'end_time' => $mEnd,
            'type' => 'makeup',
            'makeup_for_id' => $session->id,
        ]);

        return $this->respondOk(
            $request,
            'Đã tạo buổi học bù ngày ' . Carbon::parse($makeup->date)->format('d/m/Y') . ' (tính tiền như buổi học bình thường).',
            $redirectUrl
        );
    }

    /** Đánh dấu buổi nghỉ này KHÔNG cần học bù (coi như bỏ hẳn). Toggle qua tham số state. */
    public function toggleNoMakeup(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))
            ->findOrFail($sessionId);

        $redirectUrl = route('teacher.attendance', [
            'class_id' => $session->class_id,
            'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
            'session_id' => $session->id,
        ]);

        if ($session->type !== 'off') {
            return $this->respondError($request, 'off', 'Chỉ áp dụng cho buổi đã báo nghỉ.', $redirectUrl);
        }
        if ($session->makeups()->exists()) {
            return $this->respondError($request, 'off', 'Buổi này đã có buổi học bù — xoá buổi bù trước.', $redirectUrl);
        }

        $session->update(['no_makeup' => ! $session->no_makeup]);

        $msg = $session->no_makeup
            ? 'Đã đánh dấu buổi ' . Carbon::parse($session->date)->format('d/m/Y') . ' không cần học bù.'
            : 'Đã bỏ đánh dấu — buổi ' . Carbon::parse($session->date)->format('d/m/Y') . ' cần xếp học bù lại.';

        return $this->respondOk($request, $msg, $redirectUrl);
    }

    /* ===================== Học phí & công nợ ===================== */
    public function fees(Request $request)
    {
        return view('teacher.fees', $this->buildFeesData($request));
    }

    /** Fragment: cards + bảng học phí (AJAX refetch). */
    public function feesPartial(Request $request)
    {
        return view('teacher.partials.fees-body', $this->buildFeesData($request));
    }

    private function buildFeesData(Request $request): array
    {
        $tid = $this->tid();

        // Tiền đã đóng trong tháng hiện tại — theo TỪNG học sinh (chỉ HS của giáo viên này).
        // Tổng "đã thu tháng này" = tổng của map này, đảm bảo khớp với cột hiển thị từng HS.
        $paidMonth = Payment::whereHas('student', fn ($q) => $q->where('teacher_id', $tid))
            ->whereYear('paid_at', now()->year)->whereMonth('paid_at', now()->month)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');
        $collectedMonth = (int) $paidMonth->sum();

        $balances = $this->balances($tid);
        $outstanding = (int) $balances->filter(fn ($b) => $b > 0)->sum();
        $debtorCount = $balances->filter(fn ($b) => $b > 0)->count();

        $priceMap = $this->primaryPriceMap($tid);
        // HS miễn học phí = có ghi danh lớp và TẤT CẢ lớp đều đơn giá 0 (MAX = 0).
        $maxPriceMap = \App\Models\ClassStudent::whereHas('student', fn ($q) => $q->where('teacher_id', $tid))
            ->selectRaw('student_id, MAX(price_per_session) mx')->groupBy('student_id')->pluck('mx', 'student_id');
        $lastPay = Payment::where('teacher_id', $tid)
            ->selectRaw('student_id, MAX(paid_at) last_paid')->groupBy('student_id')->pluck('last_paid', 'student_id');

        // Filters: lớp / trạng thái / tìm kiếm
        $classId = (int) $request->get('class_id');
        // Mặc định lọc "Chưa đóng" khi mới vào (tối ưu load); chọn "Tất cả" (status rỗng) thì tôn trọng.
        $status = $request->has('status') ? $request->get('status') : 'unpaid';
        $q = trim((string) $request->get('q'));

        $query = Student::where('teacher_id', $tid);
        if ($classId) {
            $query->whereHas('classStudents', fn ($x) => $x->where('class_id', $classId));
        }
        if ($q !== '') {
            $query->where(fn ($x) => $x->where('full_name', 'like', "%{$q}%")->orWhere('student_code', 'like', "%{$q}%"));
        }

        $rows = $query->orderBy('full_name')->get()->map(function ($s) use ($balances, $priceMap, $maxPriceMap, $paidMonth, $lastPay) {
            $bal = (int) ($balances[$s->id] ?? 0);
            $price = (int) ($priceMap[$s->id] ?? 0);
            // Miễn học phí: có ghi danh, mọi lớp đơn giá 0, VÀ không còn nợ (tránh che nợ cũ khi đổi giá về 0).
            $free = array_key_exists($s->id, $maxPriceMap->all()) && (int) $maxPriceMap[$s->id] === 0 && $bal <= 0;

            return (object) [
                'student' => $s,
                'balance' => $bal,
                'paid' => $bal <= 0,
                'free' => $free,
                'paidMonth' => (int) ($paidMonth[$s->id] ?? 0),
                'sessions' => $price > 0 ? (int) round(max($bal, 0) / $price) : 0,
                'lastPaid' => $lastPay[$s->id] ?? null,
            ];
        });
        // Ẩn HS đã nghỉ học (inactive) mà không còn nợ — khỏi làm rối danh sách; em đã nghỉ còn nợ vẫn giữ để đòi.
        $rows = $rows->reject(fn ($r) => $r->student->status !== 'active' && $r->paid);
        if ($status === 'paid') {
            // "Đã đóng" = đã tất toán HOẶC tháng này có đóng (dù còn nợ). HS miễn học phí không tính.
            $rows = $rows->filter(fn ($r) => ! $r->free && ($r->paid || $r->paidMonth > 0));
        } elseif ($status === 'unpaid') {
            $rows = $rows->where('paid', false);
        }
        $rows = $rows->sortByDesc('balance')->values();

        $classList = Classroom::where('teacher_id', $tid)->orderBy('id')->get();

        return compact(
            'collectedMonth', 'outstanding', 'debtorCount', 'rows', 'classList', 'classId', 'status', 'q'
        );
    }

    /* ===================== Chi tiết nợ theo tháng (AJAX) ===================== */
    public function studentMonthly(int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);

        $totalPaidAll = (int) $student->payments()->sum('amount');
        // Công nợ của riêng HS này (giống cách balances() tính, nhưng không quét cả lớp).
        $balance = (int) $student->studentSessions()->sum('amount') - $totalPaidAll;

        // Học phí phát sinh theo từng tháng — 1 query duy nhất cho mọi tháng.
        $chargedByMonth = StudentSession::where('student_sessions.student_id', $student->id)
            ->join('class_sessions', 'student_sessions.class_session_id', '=', 'class_sessions.id')
            ->whereNull('class_sessions.deleted_at')
            ->selectRaw("DATE_FORMAT(class_sessions.date, '%Y-%m') ym, SUM(student_sessions.amount) amt")
            ->groupBy('ym')->pluck('amt', 'ym');

        // Phân bổ tiền đã đóng theo tháng CŨ TRƯỚC (oldest-first), không khớp cứng theo tháng đóng.
        // Nhờ vậy đóng 1 cục sẽ bù dần cho các tháng nợ cũ, tháng cũ không còn hiển thị âm.
        $windowMonths = [];
        for ($i = 5; $i >= 0; $i--) {
            $windowMonths[] = now()->copy()->subMonths($i);
        }
        $chargedWindow = array_sum(array_map(fn ($wm) => (int) ($chargedByMonth[$wm->format('Y-m')] ?? 0), $windowMonths));
        // Học phí phát sinh TRƯỚC cửa sổ 6 tháng — được tiền đóng bù trước tiên.
        $chargedBefore = (int) $chargedByMonth->sum() - $chargedWindow;
        $remaining = max(0, $totalPaidAll - $chargedBefore);

        $months = [];
        $activeMonths = 0;
        foreach ($windowMonths as $wm) {
            $charged = (int) ($chargedByMonth[$wm->format('Y-m')] ?? 0);
            $covered = (int) min($remaining, $charged);   // phần học phí tháng này đã được bù
            $remaining -= $covered;
            $months[] = ['label' => 'Tháng ' . $wm->format('m/Y'), 'charged' => $charged, 'paid' => $covered, 'owed' => $charged - $covered];
            if ($charged > 0) {
                $activeMonths++;
            }
        }
        $avg = $activeMonths > 0 ? $chargedWindow / $activeMonths : 0;
        $monthsBehind = ($avg > 0 && $balance > 0) ? (int) ceil($balance / $avg) : 0;

        // Thống kê theo lớp (sắp theo thứ tự ghi danh = lớp đầu tiên trước)
        $classRows = $student->classStudents()->with('classroom')->orderBy('id')->get()->map(function ($cs) use ($student) {
            $allTime = (int) StudentSession::where('student_id', $student->id)
                ->whereHas('classSession', fn ($q) => $q->where('class_id', $cs->class_id))
                ->sum('amount');
            // Số buổi + tiền học của THÁNG HIỆN TẠI cho lớp này
            $m = StudentSession::where('student_id', $student->id)
                ->whereHas('classSession', fn ($q) => $q->where('class_id', $cs->class_id)
                    ->whereYear('date', now()->year)->whereMonth('date', now()->month))
                ->selectRaw('COALESCE(SUM(CASE WHEN amount > 0 THEN 1 ELSE 0 END),0) cnt, COALESCE(SUM(amount),0) total')->first();

            return [
                'name' => optional($cs->classroom)->name ?? '—',
                'price' => (int) $cs->price_per_session,
                'charged' => $allTime,                       // tổng đã học (cho tổng ở trên)
                'sessionsMonth' => (int) ($m->cnt ?? 0),     // số buổi tháng này
                'chargedMonth' => (int) ($m->total ?? 0),    // tiền học tháng này
            ];
        })->all();

        return response()->json([
            'name' => $student->full_name,
            'code' => $student->student_code,
            'balance' => $balance,
            'monthsBehind' => $monthsBehind,
            'month' => (int) now()->month,
            'totalCharged' => (int) array_sum(array_column($classRows, 'charged')),
            'totalPaid' => $totalPaidAll,
            'classes' => array_values($classRows),
            'months' => $months,
        ]);
    }

    /* ===================== Sửa thông tin học sinh ===================== */
    public function updateStudent(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'parent_phone' => ['required', 'string', 'max:20'],
            'parent_contact' => ['nullable', 'string', 'max:255'],
            'student_code' => ['required', 'string', 'max:100',
                Rule::unique('students')->where(fn ($q) => $q->where('teacher_id', $tid))->ignore($student->id)],
        ]);

        $student->update($data);

        return $this->respondOk($request, 'Đã cập nhật thông tin học sinh “' . $student->full_name . '”.');
    }

    /** Bật/tắt trạng thái hoạt động của học sinh. Ngừng hoạt động => không điểm danh nữa. */
    public function toggleStudentStatus(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);

        $student->status = $student->status === 'active' ? 'inactive' : 'active';
        $student->save();

        // Ghi nhật ký: ai bật/tắt, lúc nào
        $student->statusLogs()->create([
            'user_id' => $tid,
            'action' => $student->status === 'active' ? 'activate' : 'deactivate',
        ]);

        $msg = $student->status === 'active'
            ? 'Đã kích hoạt lại học sinh “' . $student->full_name . '”.'
            : 'Đã ngừng hoạt động học sinh “' . $student->full_name . '” — sẽ không xuất hiện khi điểm danh.';

        return $this->respondOk($request, $msg);
    }

    /** Bật/tắt hiển thị học phí (card học phí + đóng tiền gần đây) trên trang PWA phụ huynh. */
    public function toggleShowFees(Request $request, int $id)
    {
        $tid = $this->tid();
        $student = Student::where('teacher_id', $tid)->findOrFail($id);
        $student->update(['show_fees' => ! $student->show_fees]);

        $msg = $student->show_fees
            ? 'Đã bật hiển thị học phí trên trang PH của "'.$student->full_name.'".'
            : 'Đã ẩn học phí trên trang PH của "'.$student->full_name.'".';

        return $this->respondOk($request, $msg);
    }

    /* ===================== Ghi nhận đóng tiền ===================== */
    public function storePayment(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'in:cash,transfer'],
            'paid_at' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $student = Student::where('teacher_id', $tid)->findOrFail($data['student_id']);

        Payment::create([
            'student_id' => $student->id,
            'teacher_id' => $tid,
            'amount' => $data['amount'],
            'paid_at' => $data['paid_at'],
            'method' => $data['method'],
            'note' => $data['note'] ?? null,
        ]);

        $balance = (int) ($this->balances($tid)[$student->id] ?? 0);
        $msg = 'Đã ghi nhận ' . \App\Support\Money::vnd($data['amount']) . ' từ ' . $student->full_name
            . ' · công nợ còn lại: ' . ($balance > 0 ? \App\Support\Money::vnd($balance) : 'đã đóng đủ ✓');

        // Báo Zalo cho phụ huynh — chỉ gửi khi CÒN NỢ các tháng ĐÃ CHỐT
        // (tháng đang diễn ra chưa tới kỳ đòi thì buildFeeNoticeMessage trả null → không bắn tin).
        if ($balance > 0 && ($zaloMsg = $this->buildFeeNoticeMessage($student))) {
            app(ZaloBot::class)->notifyStudent($student, $zaloMsg, 'payment');
        }

        return $this->respondOk($request, $msg);
    }

    /* ===================== AJAX: tìm học sinh ===================== */
    public function searchStudents(Request $request)
    {
        $tid = $this->tid();
        $q = trim((string) $request->get('q'));
        $excludeClass = (int) $request->get('exclude_class');

        $query = Student::where('teacher_id', $tid);
        if ($q !== '') {
            $query->where(fn ($x) => $x->where('full_name', 'like', "%{$q}%")->orWhere('student_code', 'like', "%{$q}%"));
        }
        if ($excludeClass) {
            $query->whereDoesntHave('classStudents', fn ($x) => $x->where('class_id', $excludeClass));
        }

        $items = $query->orderBy('full_name')->limit(20)->get()
            ->map(fn ($s) => ['id' => $s->id, 'label' => $s->full_name . ' · ' . $s->student_code]);

        return response()->json($items);
    }

    /* ===================== Thêm lớp ===================== */
    public function storeClass(Request $request)
    {
        if ($block = $this->guardCanCreateClass($request)) return $block;

        $tid = $this->tid();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:group,tutor_1on1'],
            'grade' => ['required', 'integer', 'between:1,12'],
            'subject' => ['required', 'string', 'max:100'],
            'status' => ['required', 'in:active,paused'],
            'start_date' => ['required', 'date'],
            'students' => ['array'],
            'students.*' => ['integer'],
            'price_per_session' => ['nullable', 'integer', 'min:0'],
        ]);
        $slots = $this->normalizeSlots($request);

        $class = Classroom::create([
            'teacher_id' => $tid,
            'name' => $data['name'],
            'type' => $data['type'],
            'grade' => $data['grade'] ?? null,
            'subject' => $data['subject'] ?? null,
            'status' => $data['status'],
            'start_date' => $data['start_date'],
            'default_price' => (int) ($data['price_per_session'] ?? 0),
        ]);
        foreach ($slots as $s) {
            $class->schedules()->create($s);
        }

        // Ghi danh các học sinh đã chọn (nếu có)
        $price = (int) ($data['price_per_session'] ?? 0);
        foreach (($data['students'] ?? []) as $sid) {
            if (Student::where('teacher_id', $tid)->whereKey($sid)->exists()) {
                ClassStudent::firstOrCreate(
                    ['student_id' => $sid, 'class_id' => $class->id],
                    ['price_per_session' => $price, 'joined_at' => now(), 'status' => 'active']
                );
            }
        }

        return $this->respondOk($request, 'Đã tạo lớp “' . $class->name . '”.', route('teacher.classes'));
    }

    /* ===================== Sửa lớp (dùng chung form tạo) ===================== */
    public function updateClass(Request $request, int $id)
    {
        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)
            ->withCount(['sessions as submitted_count' => fn ($q) => $q->whereNotNull('attendance_submitted_at')])
            ->findOrFail($id);
        // Chỉ khoá khi lớp đã có buổi ĐÃ điểm danh (tránh khoá vì session tự sinh chưa dùng)
        $canEditAll = (int) $class->submitted_count === 0;

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'status' => ['required', 'in:active,paused'],
        ];
        if ($canEditAll) {
            $rules['type'] = ['required', 'in:group,tutor_1on1'];
            $rules['grade'] = ['required', 'integer', 'between:1,12'];
            $rules['subject'] = ['required', 'string', 'max:100'];
            $rules['start_date'] = ['required', 'date'];
        }
        $data = $request->validate($rules);
        $slots = $this->normalizeSlots($request);

        $oldStatus = $class->status;
        $oldStartDate = optional($class->start_date)->toDateString();

        $update = ['name' => $data['name'], 'status' => $data['status']];
        if ($canEditAll) {
            $update['type'] = $data['type'];
            $update['grade'] = $data['grade'];
            $update['subject'] = $data['subject'];
            $update['start_date'] = $data['start_date'];
        }
        // Tạm dừng -> lưu ngày kết thúc; kích hoạt lại -> xoá ngày kết thúc
        $update['ended_at'] = $data['status'] === 'paused' ? now()->toDateString() : null;

        $class->update($update);

        // Đổi ngày khai giảng: xoá các buổi cũ (tự sinh) để trang điểm danh sinh lại theo mốc mới.
        // Chỉ chạy khi canEditAll = true, tức lớp chưa có buổi nào đã điểm danh.
        if ($canEditAll && $oldStartDate !== $data['start_date']) {
            $class->sessions()->delete();
        }

        // Dựng lại lịch cố định (nhiều ca / thứ). Áp dụng cho các buổi tạo MỚI; buổi đã tạo giữ nguyên.
        $class->schedules()->delete();
        foreach ($slots as $s) {
            $class->schedules()->create($s);
        }

        // Thông báo theo thay đổi thực tế: ưu tiên báo trạng thái nếu nó đổi
        if ($data['status'] === 'paused' && $oldStatus !== 'paused') {
            $msg = 'Đã tạm dừng lớp “' . $class->name . '” · kết thúc ' . now()->format('d/m/Y') . '.';
        } elseif ($data['status'] === 'active' && $oldStatus === 'paused') {
            $msg = 'Đã kích hoạt lại lớp “' . $class->name . '”.';
        } else {
            $msg = 'Đã cập nhật lớp “' . $class->name . '”.';
        }

        return $this->respondOk($request, $msg, route('teacher.classes'));
    }

    /* ===================== Nhân bản lớp ===================== */
    public function duplicateClass(Request $request, int $id)
    {
        if ($block = $this->guardCanCreateClass($request)) return $block;

        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)
            ->with(['schedules', 'classStudents'])->findOrFail($id);

        $new = DB::transaction(function () use ($class, $tid) {
            $copy = Classroom::create([
                'teacher_id' => $tid,
                'name' => $class->name . ' (sao chép)',
                'type' => $class->type,
                'grade' => $class->grade,
                'subject' => $class->subject,
                'status' => 'active',
                'start_date' => now()->toDateString(),
                'default_price' => $class->default_price,
            ]);

            // Sao chép lịch cố định (giữ giờ riêng từng thứ)
            foreach ($class->schedules as $s) {
                $copy->schedules()->create([
                    'weekday' => $s->weekday,
                    'start_time' => $s->start_time,
                    'end_time' => $s->end_time,
                ]);
            }

            // Sao chép danh sách học sinh kèm đơn giá riêng từng em
            foreach ($class->classStudents as $cs) {
                $copy->classStudents()->create([
                    'student_id' => $cs->student_id,
                    'price_per_session' => $cs->price_per_session,
                    'joined_at' => now()->toDateString(),
                    'status' => 'active',
                ]);
            }

            return $copy;
        });

        return $this->respondOk(
            $request,
            'Đã nhân bản lớp “' . $class->name . '”. Hãy sửa lại tên/giờ rồi lưu.',
            route('teacher.classes', ['edit' => $new->id])
        );
    }

    /* ===================== Thêm học sinh vào lớp ===================== */
    public function addStudentToClass(Request $request, int $id)
    {
        if ($block = $this->guardCanAddStudent($request)) return $block;

        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)->findOrFail($id);
        $data = $request->validate([
            'students' => ['required', 'array', 'min:1'],
            'students.*' => ['integer'],
            'price_per_session' => ['required', 'integer', 'min:0'],
        ]);

        $count = 0;
        foreach ($data['students'] as $sid) {
            if (Student::where('teacher_id', $tid)->whereKey($sid)->exists()) {
                $cs = ClassStudent::firstOrCreate(
                    ['student_id' => $sid, 'class_id' => $class->id],
                    ['price_per_session' => $data['price_per_session'], 'joined_at' => now(), 'status' => 'active']
                );
                if ($cs->wasRecentlyCreated) {
                    $count++;
                }
            }
        }

        return $this->respondOk($request, 'Đã thêm ' . $count . ' học sinh vào lớp.', route('teacher.class', $class->id));
    }

    /* ===================== Sửa đơn giá học sinh trong lớp ===================== */
    public function updateClassStudentPrice(Request $request, int $id, int $studentId)
    {
        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)->findOrFail($id);
        $data = $request->validate([
            'price_per_session' => ['required', 'integer', 'min:0'],
        ]);

        $cs = ClassStudent::where('class_id', $class->id)
            ->where('student_id', $studentId)
            ->whereHas('student', fn ($q) => $q->where('teacher_id', $tid))
            ->firstOrFail();

        $oldPrice = (int) $cs->price_per_session;
        $newPrice = (int) $data['price_per_session'];

        if ($oldPrice !== $newPrice) {
            $cs->update(['price_per_session' => $newPrice]);
            ClassStudentPriceLog::create([
                'class_id' => $class->id,
                'student_id' => $studentId,
                'user_id' => $tid,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
            ]);
        }

        return $this->respondOk($request, 'Đã cập nhật đơn giá.', route('teacher.class', $class->id));
    }

    /* ===================== Lịch sử sửa đơn giá (JSON) ===================== */
    public function classStudentPriceHistory(int $id, int $studentId)
    {
        $tid = $this->tid();
        $class = Classroom::where('teacher_id', $tid)->findOrFail($id);
        $student = Student::where('teacher_id', $tid)->findOrFail($studentId);

        $logs = ClassStudentPriceLog::where('class_id', $class->id)
            ->where('student_id', $student->id)
            ->with('user:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($l) => [
                'old_price' => (int) $l->old_price,
                'new_price' => (int) $l->new_price,
                'user' => optional($l->user)->name,
                'at' => optional($l->created_at)->format('H:i d/m/Y'),
            ]);

        return response()->json([
            'student' => $student->full_name,
            'logs' => $logs,
        ]);
    }

    /* ===================== Thêm học sinh mới ===================== */
    public function storeStudent(Request $request)
    {
        if ($block = $this->guardCanAddStudent($request)) return $block;

        $tid = $this->tid();
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'student_code' => ['required', 'string', 'max:100', Rule::unique('students')->where(fn ($q) => $q->where('teacher_id', $tid))],
            'parent_phone' => ['required', 'string', 'max:20'],
            'parent_contact' => ['nullable', 'string', 'max:255'],
            'class_id' => ['required', 'integer'],
            'price_per_session' => ['required', 'integer', 'min:0'],
        ]);

        $student = Student::create([
            'teacher_id' => $tid,
            'full_name' => $data['full_name'],
            'student_code' => $data['student_code'],
            'parent_phone' => $data['parent_phone'],
            'parent_contact' => $data['parent_contact'] ?? null,
            'status' => 'active',
        ]);

        $class = Classroom::where('teacher_id', $tid)->find($data['class_id']);
        if ($class) {
            ClassStudent::create([
                'student_id' => $student->id, 'class_id' => $class->id,
                'price_per_session' => $data['price_per_session'],
                'joined_at' => now(), 'status' => 'active',
            ]);
        }

        return $this->respondOk($request, 'Đã thêm học sinh ' . $student->full_name . '.', route('teacher.student', $student->id));
    }

    /* ===================== Import học sinh từ file CSV ===================== */
    private const IMPORT_MAX_ROWS = 500;

    /** Trang import (chọn lớp có sẵn / tạo lớp mới + upload CSV). ?partial=classes → chỉ trả ô chọn lớp. */
    public function importStudentsForm(Request $request)
    {
        $classes = Classroom::where('teacher_id', $this->tid())
            ->orderByDesc('id')->get(['id', 'name', 'status', 'default_price']);
        $selectLatest = $request->boolean('select_latest');

        return $request->get('partial') === 'classes'
            ? view('teacher.partials.import-class-select', compact('classes', 'selectLatest'))
            : view('teacher.students-import', compact('classes', 'selectLatest'));
    }

    /** File CSV mẫu (UTF-8 BOM, phân tách ';' — mở thẳng bằng Excel bản Việt). */
    public function importStudentsTemplate()
    {
        $csv = Csv::toString(
            ['Họ tên', 'SĐT phụ huynh', 'Mã HS', 'Giá/buổi'],
            [
                ['Nguyễn Văn An', '0912345678', 'nguyenan-lop9', 120000],
                ['Trần Thị Bình', '0987654321', 'tranbinh-lop9', 150000],
            ]
        );

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="mau-import-hoc-sinh.csv"',
        ]);
    }

    /**
     * Xem trước (AJAX, JSON). Nhận 1 trong 2:
     *  - file CSV  → đọc + kiểm tra (lần đầu chọn file)
     *  - rows_json → kiểm tra lại sau khi GV sửa trên bảng xem trước
     * Không ghi gì vào DB.
     */
    public function importStudentsPreview(Request $request)
    {
        $tid = $this->tid();
        $class = $request->filled('class_id')
            ? Classroom::where('teacher_id', $tid)->find($request->integer('class_id'))
            : null;

        if ($request->hasFile('file')) {
            $request->validate(['file' => ['file', 'mimes:csv,txt', 'max:2048']], [
                'file.mimes' => 'File phải là định dạng .csv.',
                'file.max' => 'File tối đa 2MB.',
            ]);
            $parsed = $this->parseStudentCsv($request->file('file')->getRealPath());
            if (isset($parsed['error'])) {
                return response()->json(['message' => $parsed['error'], 'errors' => ['file' => [$parsed['error']]]], 422);
            }
            $rows = $parsed['rows'];
        } else {
            $rows = $this->decodeImportRows($request->input('rows_json'));
            if ($rows === null) {
                $msg = 'Dữ liệu không hợp lệ (tối đa ' . self::IMPORT_MAX_ROWS . ' dòng).';
                return response()->json(['message' => $msg, 'errors' => ['rows' => [$msg]]], 422);
            }
        }

        return response()->json($this->checkImportRows($rows, $tid, $class) + [
            'default_price' => $class ? (int) $class->default_price : null,
        ]);
    }

    /** Xác nhận import: nhận các dòng đã xem trước/sửa (rows_json), kiểm tra lại lần cuối rồi mới ghi DB. */
    public function importStudentsStore(Request $request)
    {
        $tid = $this->tid();
        $request->validate([
            'class_id' => ['required', 'integer'],
            'rows_json' => ['required', 'string'],
        ], [
            'class_id.required' => 'Vui lòng chọn lớp (hoặc tạo lớp mới) để import học sinh vào.',
            'rows_json.required' => 'Chưa có dữ liệu học sinh để import.',
        ]);

        $class = Classroom::where('teacher_id', $tid)->find($request->integer('class_id'));
        if (! $class) {
            return back()->withErrors(['class_id' => 'Lớp không hợp lệ.'])->withInput();
        }
        $rows = $this->decodeImportRows($request->input('rows_json'));
        if ($rows === null) {
            return back()->withErrors(['rows' => 'Dữ liệu không hợp lệ (tối đa ' . self::IMPORT_MAX_ROWS . ' dòng).']);
        }

        // Server là nguồn sự thật: kiểm tra lại toàn bộ (có thể đã có HS mới / gói đổi từ lúc xem trước).
        $checked = $this->checkImportRows($rows, $tid, $class);
        $valid = array_values(array_filter($checked['rows'], fn ($r) => $r['error'] === null));
        $skipped = array_values(array_map(
            fn ($r) => ['line' => $r['line'], 'name' => $r['name'], 'code' => $r['code'], 'reason' => $r['error']],
            array_filter($checked['rows'], fn ($r) => $r['error'] !== null && ! $r['empty'])
        ));

        DB::transaction(function () use ($valid, $tid, $class) {
            foreach ($valid as $v) {
                $student = Student::create([
                    'teacher_id' => $tid,
                    'full_name' => $v['name'],
                    'student_code' => $v['code'],
                    'parent_phone' => $v['phone'],
                    'status' => 'active',
                ]);
                ClassStudent::create([
                    'student_id' => $student->id, 'class_id' => $class->id,
                    'price_per_session' => $v['price_value'],
                    'joined_at' => now(), 'status' => 'active',
                ]);
            }
        });

        $redirect = redirect()->route('teacher.students.import')
            ->withInput(['class_id' => $class->id])
            ->with('import_result', [
                'class_id' => $class->id,
                'class_name' => $class->name,
                'created' => count($valid),
                'skipped' => $skipped,
                'limit_hit' => $checked['limit_hit'],
            ]);

        return count($valid) > 0
            ? $redirect->with('ok', 'Đã thêm ' . count($valid) . ' học sinh vào lớp “' . $class->name . '”.')
            : $redirect;
    }

    /** rows_json → [['name','phone','code','price'], ...] (chuỗi đã trim) hoặc null nếu sai định dạng / quá nhiều dòng. */
    private function decodeImportRows(mixed $json): ?array
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($data) || ! array_is_list($data) || count($data) > self::IMPORT_MAX_ROWS) {
            return null;
        }
        $rows = [];
        foreach ($data as $r) {
            if (! is_array($r)) {
                return null;
            }
            $rows[] = [
                'name' => trim((string) ($r['name'] ?? '')),
                'phone' => trim((string) ($r['phone'] ?? '')),
                'code' => trim((string) ($r['code'] ?? '')),
                'price' => trim((string) ($r['price'] ?? '')),
            ];
        }

        return $rows;
    }

    /** Số học sinh còn được thêm theo gói (null = không giới hạn; admin bypass giống guardCanAddStudent). */
    private function importRemaining(): ?int
    {
        $owner = $this->owner();
        if (auth()->user()?->isSuperAdmin() || ! $owner) {
            return null;
        }
        $plan = $owner->currentPlan();
        if ($plan->isUnlimited('students')) {
            return null;
        }

        return max(0, (int) ($plan->limits['students'] ?? 0) - (int) $owner->usage()['students']);
    }

    /**
     * Kiểm tra từng dòng (dùng chung cho xem trước + xác nhận). Trả về:
     *  rows[]: line (số thứ tự trên bảng), name, phone (đã chuẩn hoá nếu hợp lệ), code,
     *          price (chuỗi cho ô nhập), price_value (số sẽ lưu), empty (dòng trống), error (null = hợp lệ)
     *  valid, invalid, limit_hit, remaining
     */
    private function checkImportRows(array $rows, int $tid, ?Classroom $class): array
    {
        $remaining = $this->importRemaining();

        // Mã tra cứu phụ huynh được tìm trên TOÀN hệ thống → chặn trùng với mọi GV, không chỉ của mình.
        // Query cả mã gốc lẫn chữ thường → đúng với mọi collation (có/không phân biệt hoa thường).
        $codes = array_map(fn ($r) => trim((string) ($r['code'] ?? '')), $rows);
        $codes = array_values(array_unique(array_filter(array_merge($codes, array_map('mb_strtolower', $codes)), 'strlen')));
        $taken = $codes
            ? Student::whereIn('student_code', $codes)->get(['teacher_id', 'student_code'])
                ->mapWithKeys(fn ($s) => [mb_strtolower($s->student_code) => (int) $s->teacher_id])
            : collect();

        $out = [];
        $seen = [];      // mã đã gặp → số dòng
        $okCount = 0;
        $invalid = 0;
        $limitHit = false;
        foreach (array_values($rows) as $i => $r) {
            $line = $i + 1;
            $name = trim((string) ($r['name'] ?? ''));
            $rawPhone = trim((string) ($r['phone'] ?? ''));
            $code = trim((string) ($r['code'] ?? ''));
            $rawPrice = trim((string) ($r['price'] ?? ''));

            if ($name === '' && $rawPhone === '' && $code === '' && $rawPrice === '') {
                $out[] = ['line' => $line, 'name' => '', 'phone' => '', 'code' => '', 'price' => '',
                          'price_value' => null, 'empty' => true, 'error' => 'Dòng trống'];
                continue;
            }

            $phone = $this->normalizeImportPhone($rawPhone);
            $phoneOk = (bool) preg_match('/^\d{9,11}$/', $phone);
            $price = $this->parseImportPrice($rawPrice);
            $codeKey = mb_strtolower($code);

            $errs = [];
            if ($name === '') $errs[] = 'Thiếu họ tên';
            elseif (mb_strlen($name) > 255) $errs[] = 'Họ tên quá dài';
            if (! $phoneOk) $errs[] = 'SĐT phụ huynh không hợp lệ';
            if ($code === '') {
                $errs[] = 'Thiếu mã HS';
            } elseif (mb_strlen($code) > 100) {
                $errs[] = 'Mã HS quá dài';
            } elseif (isset($seen[$codeKey])) {
                $errs[] = 'Mã HS trùng với dòng ' . $seen[$codeKey];
            } elseif ($taken->has($codeKey)) {
                $errs[] = $taken[$codeKey] === $tid ? 'Mã HS đã có ở học sinh khác của bạn' : 'Mã HS đã được sử dụng — chọn mã khác';
            } else {
                $seen[$codeKey] = $line;
            }
            if ($price === false || $price > 100_000_000) $errs[] = 'Giá/buổi không hợp lệ';
            if (! $errs && $remaining !== null && $okCount >= $remaining) {
                $limitHit = true;
                $errs[] = 'Vượt giới hạn số học sinh của gói';
            }

            $errs ? $invalid++ : $okCount++;
            $out[] = [
                'line' => $line,
                'name' => $name,
                'phone' => $phoneOk ? $phone : $rawPhone,
                'code' => $code,
                'price' => $price === false ? $rawPrice : ($price === null ? '' : (string) $price),
                // Để trống giá → lấy đơn giá mặc định của lớp
                'price_value' => $price === false ? null : ($price ?? ($class ? (int) $class->default_price : null)),
                'empty' => false,
                'error' => $errs ? implode(' · ', $errs) : null,
            ];
        }

        return [
            'rows' => $out,
            'valid' => $okCount,
            'invalid' => $invalid,
            'limit_hit' => $limitHit,
            'remaining' => $remaining,
        ];
    }

    /**
     * Đọc CSV import → ['rows' => [['line','name','phone','code','price'], ...]] hoặc ['error' => '...'].
     *  - Bắt buộc UTF-8 (bỏ BOM nếu có) để không lỗi font tiếng Việt.
     *  - Tự nhận dấu phân tách ; , hoặc Tab (Excel bản Việt xuất bằng ';').
     *  - Dòng đầu là tiêu đề nếu cột SĐT không có chữ số → bỏ qua.
     */
    private function parseStudentCsv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (trim($raw) === '') {
            return ['error' => 'File rỗng.'];
        }
        if (! mb_check_encoding($raw, 'UTF-8')) {
            return ['error' => 'File không phải mã hoá UTF-8 nên tiếng Việt sẽ bị lỗi. Trong Excel hãy chọn "Lưu dạng → CSV UTF-8", hoặc sửa trực tiếp trên file mẫu.'];
        }
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        $firstLine = '';
        foreach (explode("\n", $raw) as $ln) {
            if (trim($ln) !== '') { $firstLine = $ln; break; }
        }
        $counts = [';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ','), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $delim = array_key_first($counts);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);

        $rows = [];
        $line = 0;
        $headerChecked = false;
        while (($cols = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            $line++;
            $cols = array_map(fn ($v) => trim((string) $v), $cols);
            if (implode('', $cols) === '') {
                continue; // dòng trống
            }
            if (! $headerChecked) {
                $headerChecked = true;
                if (! preg_match('/\d/', $cols[1] ?? '')) {
                    continue; // dòng tiêu đề
                }
            }
            $rows[] = [
                'line' => $line,
                'name' => $cols[0] ?? '',
                'phone' => $cols[1] ?? '',
                'code' => $cols[2] ?? '',
                'price' => $cols[3] ?? '',
            ];
            if (count($rows) > self::IMPORT_MAX_ROWS) {
                fclose($fh);

                return ['error' => 'File tối đa ' . self::IMPORT_MAX_ROWS . ' học sinh mỗi lần import.'];
            }
        }
        fclose($fh);

        if (! $rows) {
            return ['error' => 'Không tìm thấy dòng học sinh nào trong file.'];
        }

        return ['rows' => $rows];
    }

    /** "120.000" | "120,000" | "120000" | "120k" | "120.000đ" → 120000; rỗng → null; sai định dạng → false. */
    private function parseImportPrice(string $v): int|false|null
    {
        $v = str_replace([' ', 'đ', 'vnd', 'vnđ'], '', mb_strtolower(trim($v)));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)k$/', $v, $m)) {
            return (int) round((float) str_replace(',', '.', $m[1]) * 1000);
        }
        if (! preg_match('/^\d[\d.,]*$/', $v)) {
            return false;
        }

        return (int) preg_replace('/\D/', '', $v);
    }

    /** Chuẩn hoá SĐT: bỏ ký tự lạ, +84/84 → 0, thêm lại số 0 đầu mà Excel hay làm mất. */
    private function normalizeImportPhone(string $v): string
    {
        $d = preg_replace('/[^\d+]/', '', $v);
        if (str_starts_with($d, '+84')) {
            $d = '0' . substr($d, 3);
        } elseif (str_starts_with($d, '84') && strlen($d) === 11) {
            $d = '0' . substr($d, 2);
        }
        $d = str_replace('+', '', $d);
        if (strlen($d) === 9 && $d[0] !== '0') {
            $d = '0' . $d;
        }

        return $d;
    }

    /* ===================== Tạo buổi học thủ công ===================== */
    public function createSession(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate([
            'class_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'type' => ['nullable', 'in:regular,makeup,boost'],
            'makeup_for_id' => ['nullable', 'integer', 'required_if:type,makeup'],
        ], [
            'makeup_for_id.required_if' => 'Chọn buổi nghỉ cần bù.',
        ]);
        $class = Classroom::where('teacher_id', $tid)->findOrFail($data['class_id']);

        // Nếu là buổi bù → verify buổi nghỉ được chọn thuộc lớp này, đúng type off, chưa có bù
        if (($data['type'] ?? null) === 'makeup') {
            $off = ClassSession::where('id', $data['makeup_for_id'])
                ->where('class_id', $class->id)
                ->where('type', 'off')
                ->where('no_makeup', false)
                ->whereDoesntHave('makeups')
                ->first();
            if (! $off) {
                return $this->respondError($request, 'makeup_for_id', 'Buổi nghỉ không hợp lệ hoặc đã được xếp bù.');
            }
        }

        $default = $class->schedules->first();
        $start = $data['start_time'] ?: (optional($default)->start_time ?: '17:30');
        $end = $data['end_time'] ?: (optional($default)->end_time ?: '19:00');

        // 1 ngày có thể có nhiều ca — chỉ chặn khi giờ mới TRÙNG/CHỒNG LẤN với ca đã có
        $overlap = ClassSession::where('class_id', $class->id)
            ->whereDate('date', $data['date'])
            ->where(function ($q) use ($start, $end) {
                // overlap: new.start < existing.end AND new.end > existing.start
                $q->where('start_time', '<', $end)
                  ->where('end_time', '>', $start);
            })
            ->exists();
        if ($overlap) {
            return $this->respondError($request, 'start_time', 'Đã có buổi khác trùng khung giờ này. Chọn giờ khác.');
        }

        // Tôn trọng type user chọn. Modal đã default 'makeup' cho buổi thủ công.
        $type = $data['type'] ?? 'makeup';

        $session = ClassSession::create([
            'class_id' => $class->id,
            'date' => $data['date'],
            'start_time' => $start,
            'end_time' => $end,
            'type' => $type,
            'makeup_for_id' => $type === 'makeup' ? (int) $data['makeup_for_id'] : null,
        ]);

        return $this->respondOk(
            $request,
            'Đã tạo buổi học ngày ' . Carbon::parse($session->date)->format('d/m/Y') . '.',
            route('teacher.attendance', [
                'class_id' => $class->id,
                'week' => Carbon::parse($session->date)->startOfWeek()->toDateString(),
                'session_id' => $session->id,
            ])
        );
    }

    /* ===================== Giáo án ===================== */
    /** Trang giáo án tuần cho 1 lớp */
    public function lessonsIndex(Request $request)
    {
        return view('teacher.lessons', $this->buildLessonsData($request));
    }

    /** Fragment: grid giáo án tuần (AJAX refetch). */
    public function lessonsPartial(Request $request)
    {
        return view('teacher.partials.lessons-body', $this->buildLessonsData($request));
    }

    private function buildLessonsData(Request $request): array
    {
        $tid = $this->tid();
        $classList = Classroom::where('teacher_id', $tid)->where('status', 'active')
            ->with('schedules')->orderBy('id')->get();

        $classId = (int) ($request->get('class_id') ?: $classList->first()?->id);
        $class = $classList->firstWhere('id', $classId) ?: $classList->first();

        $weekStart = $request->get('week')
            ? Carbon::parse($request->get('week'))->startOfWeek()
            : now()->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();

        $days = collect();
        if ($class) {
            $weekdays = $class->schedules->pluck('weekday')->map(fn ($w) => (int) $w)->unique()->values();
            $sessions = ClassSession::where('class_id', $class->id)
                ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->get()->keyBy(fn ($s) => Carbon::parse($s->date)->toDateString());

            for ($i = 0; $i < 7; $i++) {
                $day = $weekStart->copy()->addDays($i);
                $wd = $day->dayOfWeekIso;
                $hasSchedule = $weekdays->contains($wd);
                $session = $sessions[$day->toDateString()] ?? null;
                if (! $hasSchedule && ! $session) {
                    continue;
                }
                $days->push((object) [
                    'date' => $day,
                    'session_id' => $session?->id,
                    'title' => $session?->title,
                    'content' => $session?->content,
                    'submitted' => (bool) $session?->attendance_submitted_at,
                    'type' => $session?->type ?? 'regular',
                ]);
            }
        }

        return compact('classList', 'class', 'weekStart', 'weekEnd', 'days');
    }

    /** Batch save giáo án cả tuần: pre-create session nếu ngày đó chưa có */
    public function lessonsBatchSave(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate([
            'class_id' => ['required', 'integer'],
            'week' => ['required', 'date'],
            'lessons' => ['array'],
            'lessons.*.date' => ['required', 'date'],
            'lessons.*.title' => ['nullable', 'string', 'max:100'],
            'lessons.*.content' => ['nullable', 'string', 'max:5000'],
        ]);
        $class = Classroom::where('teacher_id', $tid)->findOrFail($data['class_id']);

        // Giáo án theo NGÀY: nếu ngày có nhiều ca (nhiều session cùng date), apply title/content cho tất cả.
        // Nếu chưa có session nào, sinh mới cho mọi ca của lịch cố định trùng thứ đó (fallback ca đầu nếu không có).
        foreach (($data['lessons'] ?? []) as $row) {
            $existing = ClassSession::where('class_id', $class->id)->whereDate('date', $row['date'])->get();
            if ($existing->isEmpty()) {
                $wd = Carbon::parse($row['date'])->dayOfWeekIso;
                $schedules = $class->schedules->where('weekday', $wd)->values();
                if ($schedules->isEmpty()) {
                    $schedules = collect([$class->schedules->first()])->filter();
                }
                foreach ($schedules as $sc) {
                    $existing->push(ClassSession::create([
                        'class_id' => $class->id,
                        'date' => $row['date'],
                        'start_time' => $sc->start_time,
                        'end_time' => $sc->end_time,
                        'type' => 'regular',
                    ]));
                }
            }
            foreach ($existing as $session) {
                $session->update([
                    'title' => $row['title'] ?? null,
                    'content' => $row['content'] ?? null,
                ]);
            }
        }

        return $this->respondOk($request, 'Đã lưu giáo án tuần.', route('teacher.lessons', ['class_id' => $class->id, 'week' => $data['week']]));
    }

    /** Sửa bài học của 1 buổi cụ thể (không đụng điểm danh) */
    public function updateSessionLesson(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))->findOrFail($sessionId);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:100'],
            'content' => ['nullable', 'string', 'max:5000'],
        ]);
        $session->update([
            'title' => $data['title'] ?? null,
            'content' => $data['content'] ?? null,
        ]);
        return $this->respondOk($request, 'Đã lưu bài học.');
    }

    /** Xoá nội dung bài học của 1 buổi (không đụng điểm danh) */
    public function clearSessionLesson(Request $request, int $sessionId)
    {
        $tid = $this->tid();
        $session = ClassSession::whereHas('classroom', fn ($q) => $q->where('teacher_id', $tid))->findOrFail($sessionId);
        $session->update(['title' => null, 'content' => null]);
        return $this->respondOk($request, 'Đã xoá bài học.');
    }

    /* ===================== Cài đặt QR chuyển khoản ===================== */
    public function qrSettings()
    {
        return view('teacher.settings-qr', ['me' => auth()->user()]);
    }

    /** Fragment: form + preview QR (AJAX refetch). */
    public function qrSettingsPartial()
    {
        return view('teacher.partials.settings-qr-body', ['me' => auth()->user()]);
    }

    public function updateQrSettings(Request $request)
    {
        $user = auth()->user();
        $data = $request->validate([
            'qr_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_qr_image' => ['nullable', 'in:1'],
        ]);

        $update = [];

        if (! empty($data['remove_qr_image']) && $user->qr_image_path) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->qr_image_path);
            $update['qr_image_path'] = null;
        }
        if ($request->hasFile('qr_image')) {
            if ($user->qr_image_path) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($user->qr_image_path);
            }
            $update['qr_image_path'] = $request->file('qr_image')->store('qr', 'public');
        }

        if ($update) {
            $user->update($update);
        }

        return $this->respondOk($request, 'Đã lưu cài đặt QR chuyển khoản.', route('teacher.settings.qr'));
    }

    /* ===================== Cài đặt thông báo Zalo ===================== */

    public function zaloSettings()
    {
        return view('teacher.settings-zalo', $this->zaloData());
    }

    /** Fragment: nội dung trang Zalo (AJAX refetch). */
    public function zaloSettingsPartial()
    {
        return view('teacher.partials.settings-zalo-body', $this->zaloData());
    }

    /** Dữ liệu trang Zalo: giáo viên + danh sách HS + URL webhook + thống kê hạn mức. */
    private function zaloData(): array
    {
        $teacher = $this->owner();

        $students = Student::where('teacher_id', $teacher->id)
            ->orderByRaw("status = 'active' DESC")
            ->orderBy('full_name')
            ->get();

        $bots = $teacher->zaloBots()->orderBy('position')->orderBy('id')->get();

        // Số người đã liên kết + số tin đã gửi tháng này, theo từng bot (1 truy vấn mỗi loại).
        $linkedByBot = Student::where('teacher_id', $teacher->id)
            ->whereNotNull('zalo_chat_id')
            ->whereNotNull('zalo_bot_id')
            ->selectRaw('zalo_bot_id, COUNT(*) as c')
            ->groupBy('zalo_bot_id')
            ->pluck('c', 'zalo_bot_id');

        $sentByBot = ZaloLog::where('teacher_id', $teacher->id)
            ->where('direction', 'out')
            ->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('zalo_bot_id, COUNT(*) as c')
            ->groupBy('zalo_bot_id')
            ->pluck('c', 'zalo_bot_id');

        $botRows = $bots->map(function ($bot) use ($linkedByBot, $sentByBot) {
            $linked = (int) ($linkedByBot[$bot->id] ?? 0);
            $sent = (int) ($sentByBot[$bot->id] ?? 0);

            return [
                'bot' => $bot,
                'linked' => $linked,
                'capacity' => (int) $bot->capacity,
                'peoplePercent' => $bot->capacity > 0 ? min(100, (int) round($linked / $bot->capacity * 100)) : 0,
                'sentThisMonth' => $sent,
            ];
        });

        $activeBot = $teacher->activeZaloBot();

        return [
            'me' => $teacher,
            'students' => $students,
            'bots' => $botRows,
            'activeBotId' => $activeBot?->id,
            'webhookBase' => url('/zalo/webhook'),
            'zaloStats' => $this->zaloStats($teacher->id),
            'feeSchedules' => $teacher->zaloFeeSchedules()
                ->orderBy('day_of_month')->orderBy('send_time')->get(),
        ];
    }

    /**
     * Thống kê tổng Zalo của giáo viên: số tin đã gửi trong tháng (cộng mọi bot),
     * phân loại tin, và số người đã tương tác với bot.
     */
    private function zaloStats(int $teacherId): array
    {
        $monthStart = now()->startOfMonth();

        $sentThisMonth = ZaloLog::where('teacher_id', $teacherId)
            ->where('direction', 'out')
            ->where('created_at', '>=', $monthStart)
            ->count();

        $byKind = ZaloLog::where('teacher_id', $teacherId)
            ->where('direction', 'out')
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('kind, COUNT(*) as c')
            ->groupBy('kind')
            ->pluck('c', 'kind')
            ->toArray();

        $interactedPeople = (int) ZaloLog::where('teacher_id', $teacherId)
            ->where('direction', 'in')
            ->whereNotNull('chat_id')
            ->distinct()
            ->count('chat_id');

        return [
            'sentThisMonth' => $sentThisMonth,
            'byKind' => $byKind,
            'interactedPeople' => $interactedPeople,
            'monthLabel' => now()->format('m/Y'),
        ];
    }

    /**
     * Thêm 1 bot mới: nhập token (bắt buộc) + Deeplink + giới hạn người.
     * Validate token qua getMe, tạo webhook id/secret riêng, rồi đăng ký webhook.
     */
    public function zaloAddBot(Request $request)
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'zalo_bot_token' => ['required', 'string', 'min:10', 'max:255'],
            'zalo_bot_link' => ['nullable', 'url', 'max:500'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $teacher = $this->owner();
        $api = app(ZaloBot::class);

        $token = trim($data['zalo_bot_token']);
        $me = $api->getMe($token);
        if (($me['ok'] ?? false) !== true) {
            return $this->respondError(
                $request,
                'zalo_bot_token',
                'Token không hợp lệ hoặc không kết nối được Zalo. Kiểm tra lại token từ Zalo Bot Creator.',
                route('teacher.settings.zalo')
            );
        }

        $webhookId = Str::random(32);
        $bot = $teacher->zaloBots()->create([
            'name' => trim($data['name'] ?? '') ?: ($me['result']['account_name'] ?? null),
            'bot_token' => $token,
            'bot_link' => $data['zalo_bot_link'] ?? null,
            'webhook_id' => $webhookId,
            'webhook_secret' => Str::random(48),
            'capacity' => (int) ($data['capacity'] ?? 50),
            'enabled' => true,
            'position' => (int) ($teacher->zaloBots()->max('position') ?? 0) + 1,
        ]);

        $msg = 'Đã thêm bot' . ($bot->name ? ' "' . $bot->name . '"' : '') . '.';
        $hook = $api->setWebhook(
            $token,
            route('zalo.webhook', ['wid' => $webhookId]),
            $bot->webhook_secret
        );
        if (($hook['ok'] ?? false) !== true) {
            $msg .= ' (Webhook chưa đăng ký được — cần domain HTTPS công khai; vào lại bấm "Đăng ký webhook".)';
        }

        return $this->respondOk($request, $msg, route('teacher.settings.zalo'));
    }

    /** Cập nhật 1 bot: tên quản lý + token (tuỳ chọn) + Deeplink + giới hạn; đăng ký lại webhook. */
    public function zaloUpdateBot(Request $request, int $bot)
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'zalo_bot_token' => ['nullable', 'string', 'min:10', 'max:255'],
            'zalo_bot_link' => ['nullable', 'url', 'max:500'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'enabled' => ['nullable', 'boolean'],
        ]);
        $teacher = $this->owner();
        $botModel = $teacher->zaloBots()->findOrFail($bot);
        $api = app(ZaloBot::class);

        $update = [
            'name' => trim($data['name'] ?? '') ?: $botModel->name,
            'bot_link' => $data['zalo_bot_link'] ?? null,
            'capacity' => (int) ($data['capacity'] ?? $botModel->capacity),
            'enabled' => $request->boolean('enabled'),
        ];

        // Chỉ đổi token khi người dùng nhập token mới (để trống = giữ nguyên).
        $newToken = isset($data['zalo_bot_token']) ? trim($data['zalo_bot_token']) : '';
        if ($newToken !== '') {
            $me = $api->getMe($newToken);
            if (($me['ok'] ?? false) !== true) {
                return $this->respondError(
                    $request,
                    'zalo_bot_token',
                    'Token không hợp lệ hoặc không kết nối được Zalo. Kiểm tra lại token từ Zalo Bot Creator.',
                    route('teacher.settings.zalo')
                );
            }
            $update['bot_token'] = $newToken;
            if (trim($data['name'] ?? '') === '' && ! $botModel->name) {
                $update['name'] = $me['result']['account_name'] ?? $botModel->name;
            }
        }

        $effectiveToken = $newToken !== '' ? $newToken : $botModel->bot_token;
        $botModel->update($update);

        // Đăng ký lại webhook theo domain hiện tại (phòng đổi domain/tunnel hoặc đổi token).
        $msg = 'Đã cập nhật bot.';
        if ($effectiveToken) {
            $hook = $api->setWebhook(
                $effectiveToken,
                route('zalo.webhook', ['wid' => $botModel->webhook_id]),
                $botModel->webhook_secret
            );
            if (($hook['ok'] ?? false) !== true) {
                $msg .= ' (Webhook chưa đăng ký được — cần domain HTTPS công khai.)';
            }
        }

        return $this->respondOk($request, $msg, route('teacher.settings.zalo'));
    }

    /** Bật / tắt 1 bot. Bot tắt: không nhận phụ huynh mới, không gửi thông báo. */
    public function zaloToggleBot(Request $request, int $bot)
    {
        $teacher = $this->owner();
        $botModel = $teacher->zaloBots()->findOrFail($bot);
        $botModel->update(['enabled' => ! $botModel->enabled]);

        return $this->respondOk(
            $request,
            $botModel->enabled ? 'Đã bật bot.' : 'Đã tắt bot.',
            route('teacher.settings.zalo')
        );
    }

    /** Lưu cờ bật/tắt từng loại thông báo tự động. */
    public function zaloSaveTypes(Request $request)
    {
        $request->validate([
            'zalo_notify_payment' => ['nullable', 'boolean'],
            'zalo_notify_attendance' => ['nullable', 'boolean'],
            'zalo_notify_comment' => ['nullable', 'boolean'],
        ]);
        $this->owner()->update([
            'zalo_notify_payment' => $request->boolean('zalo_notify_payment'),
            'zalo_notify_attendance' => $request->boolean('zalo_notify_attendance'),
            'zalo_notify_comment' => $request->boolean('zalo_notify_comment'),
        ]);

        return $this->respondOk($request, 'Đã lưu loại thông báo tự động.', route('teacher.settings.zalo'));
    }

    /* ============ Lịch TỰ ĐỘNG nhắc học phí ============ */

    /** Thêm 1 mốc nhắc học phí (ngày trong tháng + giờ). */
    public function zaloAddFeeSchedule(Request $request)
    {
        $data = $request->validate([
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'send_time' => ['required', 'date_format:H:i'],
        ]);
        $teacher = $this->owner();

        // Tránh trùng mốc (cùng ngày + giờ).
        $exists = $teacher->zaloFeeSchedules()
            ->where('day_of_month', $data['day_of_month'])
            ->where('send_time', $data['send_time'])
            ->exists();
        if ($exists) {
            return $this->respondError($request, 'day_of_month', 'Mốc này đã có rồi.', route('teacher.settings.zalo'));
        }

        $teacher->zaloFeeSchedules()->create([
            'day_of_month' => (int) $data['day_of_month'],
            'send_time' => $data['send_time'],
            'enabled' => true,
        ]);

        return $this->respondOk($request, 'Đã thêm mốc nhắc học phí.', route('teacher.settings.zalo'));
    }

    /** Sửa ngày/giờ của 1 mốc. */
    public function zaloUpdateFeeSchedule(Request $request, int $schedule)
    {
        $data = $request->validate([
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'send_time' => ['required', 'date_format:H:i'],
        ]);
        $sch = $this->owner()->zaloFeeSchedules()->findOrFail($schedule);
        $sch->update([
            'day_of_month' => (int) $data['day_of_month'],
            'send_time' => $data['send_time'],
            'enabled' => $request->boolean('enabled'),
        ]);

        return $this->respondOk($request, 'Đã cập nhật mốc nhắc học phí.', route('teacher.settings.zalo'));
    }

    /** Bật / tắt 1 mốc. */
    public function zaloToggleFeeSchedule(Request $request, int $schedule)
    {
        $sch = $this->owner()->zaloFeeSchedules()->findOrFail($schedule);
        $sch->update(['enabled' => ! $sch->enabled]);

        return $this->respondOk(
            $request,
            $sch->enabled ? 'Đã bật mốc nhắc học phí.' : 'Đã tắt mốc nhắc học phí.',
            route('teacher.settings.zalo')
        );
    }

    /** Xoá 1 mốc. */
    public function zaloRemoveFeeSchedule(Request $request, int $schedule)
    {
        $this->owner()->zaloFeeSchedules()->findOrFail($schedule)->delete();

        return $this->respondOk($request, 'Đã xoá mốc nhắc học phí.', route('teacher.settings.zalo'));
    }

    /** Gửi tin Zalo thủ công cho phụ huynh (chọn nhiều / gửi tất cả). Chạy đồng bộ để báo kết quả. */
    public function zaloSendBulk(Request $request)
    {
        $tid = $this->tid();
        $data = $request->validate([
            'type' => ['required', 'in:fee,comment,custom'],
            'body' => ['nullable', 'string', 'max:2000'],
            'scope' => ['required', 'in:selected,all'],
            'ids' => ['nullable', 'string'],
        ]);

        if ($data['type'] === 'custom' && trim((string) ($data['body'] ?? '')) === '') {
            return $this->respondError($request, 'body', 'Vui lòng nhập nội dung tin tự do.', route('teacher.students'));
        }

        if ($data['scope'] === 'selected') {
            $ids = collect(explode(',', (string) ($data['ids'] ?? '')))
                ->map(fn ($x) => (int) trim($x))->filter()->unique()->values();
            $students = Student::where('teacher_id', $tid)->whereIn('id', $ids)->get();
        } else {
            // Gửi tất cả: HS đã liên kết, theo bộ lọc lớp / trạng thái / tìm kiếm hiện tại.
            $query = Student::where('teacher_id', $tid)->whereNotNull('zalo_chat_id');
            if ($cid = (int) $request->get('class_id')) {
                $query->whereHas('classStudents', fn ($x) => $x->where('class_id', $cid));
            }
            $st = $request->has('status') ? $request->get('status') : 'active';
            if ($st === 'active' || $st === 'inactive') {
                $query->where('status', $st);
            }
            if (($qq = trim((string) $request->get('q'))) !== '') {
                $query->where(fn ($x) => $x->where('full_name', 'like', "%{$qq}%")->orWhere('student_code', 'like', "%{$qq}%"));
            }
            $students = $query->get();
        }

        $bot = app(ZaloBot::class);
        $sent = $skipUnlinked = $skipNoContent = 0;

        foreach ($students as $s) {
            if (! $s->zaloLinked()) {
                $skipUnlinked++;
                continue;
            }
            $msg = $this->buildManualZaloMessage($s, $data['type'], (string) ($data['body'] ?? ''));
            if ($msg === null) {
                $skipNoContent++;
                continue;
            }
            $bot->sendToStudent($s, $msg) ? $sent++ : $skipUnlinked++;
        }

        $parts = ["Đã gửi {$sent}"];
        if ($skipUnlinked) {
            $parts[] = "bỏ qua {$skipUnlinked} chưa liên kết";
        }
        if ($skipNoContent) {
            $parts[] = "{$skipNoContent} không có nợ/nhận xét";
        }

        return $this->respondOk($request, implode(' · ', $parts) . '.', route('teacher.students'));
    }

    /**
     * Soạn tin nhắc học phí theo quy tắc chốt tháng (dùng chung màn phụ huynh):
     *  - Chỉ liệt kê các tháng ĐÃ CHỐT còn nợ; loại tháng hiện tại khi còn đang diễn ra.
     *  - 2 ngày cuối tháng: đưa tháng hiện tại vào, gắn "(tạm tính)" khi còn buổi chưa học.
     *  - Kèm link màn hình chi tiết của phụ huynh.
     * Trả null khi không có tháng đã chốt còn nợ (chưa tới kỳ đòi) → không gửi.
     */
    private function buildFeeNoticeMessage(Student $student): ?string
    {
        return \App\Support\Fees::noticeMessage($student);
    }

    /** Nội dung tin gửi thủ công theo loại; null nếu không có gì để gửi. */
    private function buildManualZaloMessage(Student $s, string $type, string $body): ?string
    {
        if ($type === 'custom') {
            $body = trim($body);

            return $body !== '' ? $body : null;
        }

        if ($type === 'fee') {
            return $this->buildFeeNoticeMessage($s);
        }

        if ($type === 'comment') {
            $c = $s->comments()->with('type')->orderByDesc('comment_date')->orderByDesc('id')->first();
            if (! $c) {
                return null;
            }
            $label = $c->type?->name ? '[' . $c->type->name . '] ' : '';

            return '📝 Nhận xét về ' . $s->full_name
                . ' (ngày ' . Carbon::parse($c->comment_date)->format('d/m/Y') . "):\n" . $label . $c->body;
        }

        return null;
    }

    /** Ngắt kết nối bot: gỡ webhook + xoá token, tắt thông báo. */
    /** Xoá 1 bot: gỡ webhook, huỷ liên kết các phụ huynh đang gắn bot đó, rồi xoá bot. */
    public function zaloRemoveBot(Request $request, int $bot)
    {
        $teacher = $this->owner();
        $botModel = $teacher->zaloBots()->findOrFail($bot);

        if ($botModel->bot_token) {
            app(ZaloBot::class)->deleteWebhook($botModel->bot_token);
        }

        // Các phụ huynh đang gắn bot này sẽ mất kết nối → cần đăng ký lại qua bot khác.
        Student::where('teacher_id', $teacher->id)
            ->where('zalo_bot_id', $botModel->id)
            ->update(['zalo_chat_id' => null, 'zalo_linked_at' => null, 'zalo_bot_id' => null]);

        $botModel->delete();

        return $this->respondOk($request, 'Đã xoá bot. Phụ huynh đang dùng bot này cần đăng ký lại.', route('teacher.settings.zalo'));
    }

    /** Huỷ liên kết Zalo của 1 học sinh (xoá chat_id). */
    public function zaloResetStudentLink(Request $request, int $id)
    {
        $teacher = $this->owner();
        $student = Student::where('teacher_id', $teacher->id)->findOrFail($id);
        $student->update(['zalo_chat_id' => null, 'zalo_linked_at' => null]);

        return $this->respondOk($request, 'Đã huỷ liên kết Zalo của ' . $student->full_name . '.', route('teacher.settings.zalo'));
    }

    /* ===================== Sao lưu dữ liệu ===================== */

    /** Trang "Sao lưu": giới thiệu + nút tải (giới hạn 1 lần/ngày). */
    public function backupSettings()
    {
        return view('teacher.settings-backup', $this->backupData());
    }

    /** Fragment: nội dung trang Sao lưu (AJAX refetch). */
    public function backupSettingsPartial()
    {
        return view('teacher.partials.settings-backup-body', $this->backupData());
    }

    private function backupData(): array
    {
        $me = auth()->user();

        return [
            'me' => $me,
            'backedUpToday' => $me->backedUpToday(),
            'lastBackupAt' => $me->last_backup_at,
        ];
    }

    /** Tải toàn bộ dữ liệu của giáo viên: 1 file .zip gồm nhiều CSV. Giới hạn 1 lần/ngày. */
    public function exportBackup()
    {
        $me = auth()->user();

        // Giới hạn: mỗi tài khoản chỉ tải 1 lần/ngày (reset 00:00 giờ VN).
        if ($me->backedUpToday()) {
            return redirect()->route('teacher.settings.backup')
                ->with('error', 'Hôm nay bạn đã sao lưu lúc ' . $me->last_backup_at->format('H:i')
                    . '. Có thể tải lại từ 00:00 ngày mai.');
        }

        $tid = $this->tid();

        $students = Student::where('teacher_id', $tid)->orderBy('full_name')->get();
        $studentIds = $students->pluck('id');

        $classes = Classroom::where('teacher_id', $tid)->with('schedules')->orderBy('id')->get();
        $classIds = $classes->pluck('id');
        $classNameById = $classes->mapWithKeys(fn ($c) => [$c->id => $c->name]);

        // hoc-sinh.csv
        $csvStudents = Csv::toString(
            ['Mã tra cứu', 'Họ tên', 'SĐT phụ huynh', 'Kênh liên lạc', 'Trường', 'Trạng thái', 'Hiện học phí PH', 'Ngày tạo'],
            $students->map(fn ($s) => [
                $s->student_code, $s->full_name, $s->parent_phone, $s->parent_contact, $s->school,
                $s->status === 'active' ? 'Hoạt động' : 'Ngừng',
                $s->show_fees ? 'Có' : 'Không',
                optional($s->created_at)->format('d/m/Y'),
            ])
        );

        // lop-hoc.csv
        $csvClasses = Csv::toString(
            ['Tên lớp', 'Khối', 'Loại', 'Trạng thái', 'Đơn giá mặc định', 'Lịch cố định', 'Khai giảng', 'Kết thúc'],
            $classes->map(fn ($c) => [
                $c->name, $c->grade, $c->typeLabel(), $c->statusLabel(), (int) $c->default_price,
                $c->scheduleLabel(),
                optional($c->start_date)->format('d/m/Y'),
                optional($c->ended_at)->format('d/m/Y'),
            ])
        );

        // ghi-danh.csv
        $enrollments = ClassStudent::whereIn('class_id', $classIds)->with('student')->orderBy('class_id')->get();
        $csvEnroll = Csv::toString(
            ['Mã HS', 'Tên HS', 'Lớp', 'Đơn giá/buổi', 'Trạng thái', 'Ngày vào', 'Ngày rời'],
            $enrollments->map(fn ($e) => [
                optional($e->student)->student_code, optional($e->student)->full_name,
                $classNameById[$e->class_id] ?? '',
                (int) $e->price_per_session,
                $e->status ?: '',
                optional($e->joined_at)->format('d/m/Y'),
                optional($e->left_at)->format('d/m/Y'),
            ])
        );

        // buoi-hoc.csv
        $sessions = ClassSession::whereIn('class_id', $classIds)->with('makeupFor')
            ->orderBy('class_id')->orderBy('date')->get();
        $csvSessions = Csv::toString(
            ['Lớp', 'Ngày', 'Giờ', 'Loại', 'Bù cho ngày', 'Đã chốt điểm danh', 'Ghi chú'],
            $sessions->map(fn ($ss) => [
                $classNameById[$ss->class_id] ?? '',
                optional($ss->date)->format('d/m/Y'),
                ($ss->start_time && $ss->end_time) ? ($ss->start_time . '–' . $ss->end_time) : '',
                $this->sessionTypeLabel($ss->type),
                optional(optional($ss->makeupFor)->date)->format('d/m/Y'),
                $ss->attendance_submitted_at ? 'Có' : '—',
                $ss->note,
            ])
        );

        // diem-danh.csv
        $studSessions = StudentSession::whereIn('student_id', $studentIds)
            ->with(['classSession.classroom', 'student'])->get()
            ->sortBy(fn ($x) => optional(optional($x->classSession)->date)->toDateString())->values();
        $csvAtt = Csv::toString(
            ['Mã HS', 'Tên HS', 'Lớp', 'Ngày', 'Trạng thái', 'Tiền buổi'],
            $studSessions->map(fn ($x) => [
                optional($x->student)->student_code, optional($x->student)->full_name,
                optional(optional($x->classSession)->classroom)->name,
                optional(optional($x->classSession)->date)->format('d/m/Y'),
                $this->attStatusLabel($x->status),
                (int) $x->amount,
            ])
        );

        // thanh-toan.csv
        $payments = Payment::where('teacher_id', $tid)->with('student')->orderByDesc('paid_at')->get();
        $csvPay = Csv::toString(
            ['Mã HS', 'Tên HS', 'Số tiền', 'Hình thức', 'Ngày đóng', 'Ghi chú'],
            $payments->map(fn ($p) => [
                optional($p->student)->student_code, optional($p->student)->full_name,
                (int) $p->amount,
                $p->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản',
                optional($p->paid_at)->format('d/m/Y'),
                $p->note,
            ])
        );

        // nhan-xet.csv
        $comments = StudentComment::where('teacher_id', $tid)->with('student')->orderByDesc('comment_date')->get();
        $csvComments = Csv::toString(
            ['Mã HS', 'Tên HS', 'Ngày', 'Nội dung'],
            $comments->map(fn ($c) => [
                optional($c->student)->student_code, optional($c->student)->full_name,
                optional($c->comment_date)->format('d/m/Y'),
                $c->body,
            ])
        );

        // cong-no.csv
        $balances = $this->balances($tid);
        $chargedMap = StudentSession::whereIn('student_id', $studentIds)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');
        $paidMap = Payment::where('teacher_id', $tid)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');
        $csvDebt = Csv::toString(
            ['Mã HS', 'Tên HS', 'Tổng đã học', 'Đã đóng', 'Còn nợ'],
            $students->map(fn ($s) => [
                $s->student_code, $s->full_name,
                (int) ($chargedMap[$s->id] ?? 0),
                (int) ($paidMap[$s->id] ?? 0),
                (int) ($balances[$s->id] ?? 0),
            ])
        );

        $today = now()->format('d/m/Y H:i');
        $readme = "SAO LƯU DỮ LIỆU — Học Chưa?\n"
            . 'Giáo viên: ' . auth()->user()->name . "\n"
            . "Ngày xuất: {$today}\n\n"
            . "Các file:\n"
            . "- hoc-sinh.csv    : danh sách học sinh\n"
            . "- lop-hoc.csv     : lớp học + lịch cố định\n"
            . "- ghi-danh.csv    : học sinh thuộc lớp nào + đơn giá\n"
            . "- buoi-hoc.csv    : các buổi học\n"
            . "- diem-danh.csv   : lịch sử điểm danh\n"
            . "- thanh-toan.csv  : lịch sử đóng tiền\n"
            . "- nhan-xet.csv    : nhận xét học sinh\n"
            . "- cong-no.csv     : tổng hợp công nợ\n\n"
            . "File CSV mã hoá UTF-8, phân tách bằng dấu ';' — mở trực tiếp bằng Excel.\n";

        // Đóng gói .zip (ext-zip)
        $zip = new \ZipArchive();
        $tmp = tempnam(sys_get_temp_dir(), 'backup_');
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('hoc-sinh.csv', $csvStudents);
        $zip->addFromString('lop-hoc.csv', $csvClasses);
        $zip->addFromString('ghi-danh.csv', $csvEnroll);
        $zip->addFromString('buoi-hoc.csv', $csvSessions);
        $zip->addFromString('diem-danh.csv', $csvAtt);
        $zip->addFromString('thanh-toan.csv', $csvPay);
        $zip->addFromString('nhan-xet.csv', $csvComments);
        $zip->addFromString('cong-no.csv', $csvDebt);
        $zip->addFromString('README.txt', $readme);
        $zip->close();

        // Ghi mốc sao lưu gần nhất (để giới hạn 1 lần/ngày) — chỉ sau khi tạo zip thành công.
        $me->update(['last_backup_at' => now()]);

        $prefix = $me->account_prefix ?: 'hocchua';
        $fname = 'sao-luu_' . $prefix . '_' . now()->format('Y-m-d') . '.zip';

        return response()->download($tmp, $fname, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /** Nhãn tiếng Việt cho loại buổi học. */
    private function sessionTypeLabel(?string $t): string
    {
        return match ($t) {
            'regular' => 'Thường',
            'makeup' => 'Học bù',
            'boost' => 'Tăng cường',
            'off' => 'Nghỉ',
            default => (string) $t,
        };
    }

    /** Nhãn tiếng Việt cho trạng thái điểm danh. */
    private function attStatusLabel(?string $s): string
    {
        return match ($s) {
            'present' => 'Có mặt',
            'makeup' => 'Học bù',
            'excused' => 'Có phép',
            'absent' => 'Vắng',
            default => (string) $s,
        };
    }

    /* ===================== Báo cáo ===================== */
    public function reports(Request $request)
    {
        return view('teacher.reports', $this->buildReportsData($request));
    }

    /** Fragment: cards + bảng báo cáo (AJAX refetch). */
    public function reportsPartial(Request $request)
    {
        return view('teacher.partials.reports-body', $this->buildReportsData($request));
    }

    private function buildReportsData(Request $request): array
    {
        $tid = $this->tid();
        $classList = Classroom::where('teacher_id', $tid)->orderBy('id')->get();

        // ---- Tháng: chọn NHIỀU tháng rời (CSV "YYYY-MM,YYYY-MM"), gộp số liệu ----
        $months = collect(explode(',', (string) $request->get('months')))
            ->map(fn ($s) => trim($s))->filter()->unique()
            ->map(function ($s) {
                try { return Carbon::createFromFormat('Y-m', $s)->startOfMonth(); }
                catch (\Throwable $e) { return null; }
            })->filter()->values();
        if ($months->isEmpty()) {
            $months = collect([now()->startOfMonth()]);         // mặc định tháng hiện tại
        }
        $months = $months->sortBy(fn ($m) => $m->format('Y-m'))->values();
        $monthStrs = $months->map(fn ($m) => $m->format('Y-m'))->values();
        $monthLabel = $months->count() === 1
            ? 'Tháng ' . $months->first()->format('m/Y')
            : $months->count() . ' tháng: ' . $months->map(fn ($m) => $m->format('m/Y'))->implode(', ');

        // Dải tháng ban đầu: 12 tháng gần nhất, mở rộng xuống nếu đang chọn tháng cũ hơn (reload vẫn thấy tick).
        // Nút "Xem thêm" tải thêm tháng cũ VÔ HẠN ở client (mỗi lần bấm +12 tháng).
        $oldest = $months->concat([now()->startOfMonth()->subMonths(11)])
            ->sortBy(fn ($m) => $m->format('Y-m'))->first();
        $monthChips = collect();
        for ($cur = now()->startOfMonth(); $cur->gte($oldest); $cur->subMonth()) {
            $monthChips->push($cur->copy());
        }

        // ---- Lớp: multi-select (CSV ids); mặc định lớp đầu tiên khi mới vào ----
        $validIds = $classList->pluck('id');
        $classIds = collect(explode(',', (string) $request->get('class_ids')))
            ->map(fn ($s) => (int) trim($s))->filter()->unique()
            ->filter(fn ($id) => $validIds->contains($id))->values();
        if ($classIds->isEmpty() && $classList->isNotEmpty()) {
            $classIds = collect([(int) $classList->first()->id]);
        }

        $balances = $this->balances($tid);
        $studentIdsAll = Student::where('teacher_id', $tid)->pluck('id');
        $paidAll = Payment::whereIn('student_id', $studentIdsAll)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');

        // Các lớp đưa vào báo cáo
        $classes = Classroom::where('teacher_id', $tid)->with('students')
            ->whereIn('id', $classIds->all())->orderBy('id')->get();

        // Điều kiện lọc theo NHIỀU tháng (OR từng cặp năm/tháng)
        $monthFilter = function ($q, string $col) use ($months) {
            $q->where(function ($w) use ($months, $col) {
                foreach ($months as $m) {
                    $w->orWhere(fn ($x) => $x->whereYear($col, $m->year)->whereMonth($col, $m->month));
                }
            });
        };

        // Doanh thu (tiền thực thu) trong các tháng đã chọn, theo từng học sinh.
        // Thanh toán gắn theo học sinh (không theo lớp) — giống cột "Đã thu (tổng)".
        $paidMonth = Payment::whereIn('student_id', $studentIdsAll)
            ->where(fn ($q) => $monthFilter($q, 'paid_at'))
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');

        // Mỗi lớp -> danh sách học sinh kèm tiền (gộp mọi tháng đã chọn)
        $report = $classes->map(function ($class) use ($monthFilter, $balances, $paidAll, $paidMonth) {
            $aggMap = StudentSession::whereHas('classSession', function ($q) use ($class, $monthFilter) {
                    $q->where('class_id', $class->id);
                    $monthFilter($q, 'date');
                })
                ->selectRaw('student_id, COALESCE(SUM(amount),0) amt, COALESCE(SUM(CASE WHEN amount>0 THEN 1 ELSE 0 END),0) cnt')
                ->groupBy('student_id')->get()->keyBy('student_id');

            $rows = $class->students->map(fn ($s) => (object) [
                'student' => $s,
                'price' => (int) $s->pivot->price_per_session,
                'sessionsMonth' => (int) (optional($aggMap->get($s->id))->cnt ?? 0),
                'chargedMonth' => (int) (optional($aggMap->get($s->id))->amt ?? 0),
                'paidMonth' => (int) ($paidMonth[$s->id] ?? 0),
                'paid' => (int) ($paidAll[$s->id] ?? 0),
                'balance' => (int) ($balances[$s->id] ?? 0),
            ])->values();

            return (object) [
                'class' => $class,
                'rows' => $rows,
                'sessionsMonth' => (int) $rows->sum('sessionsMonth'),
                'chargedMonth' => (int) $rows->sum('chargedMonth'),
                'paidMonth' => (int) $rows->sum('paidMonth'),
                'owed' => (int) $rows->sum(fn ($r) => max(0, $r->balance)),
            ];
        });

        // Thẻ tổng (theo phạm vi lọc, học sinh distinct)
        $scopeIds = $classes->flatMap(fn ($c) => $c->students->pluck('id'))->unique();
        $cardCharged = (int) $report->sum('chargedMonth');
        $cardCollected = (int) Payment::whereIn('student_id', $scopeIds)
            ->where(fn ($q) => $monthFilter($q, 'paid_at'))->sum('amount');
        $cardOwed = (int) $scopeIds->sum(fn ($id) => max(0, (int) ($balances[$id] ?? 0)));

        // Nhãn tóm tắt hiển thị trên nút select box
        $classSummary = ($classList->count() && $classIds->count() === $classList->count())
            ? 'Tất cả lớp'
            : ($classIds->count() === 1
                ? (optional($classList->firstWhere('id', $classIds->first()))->name ?: '1 lớp')
                : $classIds->count() . ' lớp');
        $monthSummary = $months->count() === 1
            ? 'Tháng ' . $months->first()->format('m/Y')
            : $months->count() . ' tháng';
        // Nhãn ngắn cho tiêu đề cột: "T11/2026" hoặc "3 tháng"
        $periodShort = $months->count() === 1 ? 'T' . $months->first()->format('m/Y') : $months->count() . ' tháng';

        return compact(
            'report', 'classList', 'classIds', 'monthStrs', 'monthChips', 'monthLabel',
            'classSummary', 'monthSummary', 'cardCharged', 'cardCollected', 'cardOwed', 'periodShort'
        );
    }

    /* ===================== Helpers ===================== */

    /** Query base: student_sessions join class_sessions + classes, lọc theo teacher. */
    private function charged(int $tid)
    {
        return StudentSession::query()
            ->join('class_sessions', 'student_sessions.class_session_id', '=', 'class_sessions.id')
            ->join('classes', 'class_sessions.class_id', '=', 'classes.id')
            ->whereNull('class_sessions.deleted_at') // bỏ qua buổi đã xóa mềm
            ->where('classes.teacher_id', $tid);
    }

    /** [student_id => công nợ] cho mọi học sinh của giáo viên. */
    private function balances(int $tid): Collection
    {
        $ids = Student::where('teacher_id', $tid)->pluck('id');
        $charged = StudentSession::whereIn('student_id', $ids)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');
        $paid = Payment::whereIn('student_id', $ids)
            ->selectRaw('student_id, SUM(amount) amt')->groupBy('student_id')->pluck('amt', 'student_id');

        return $ids->mapWithKeys(fn ($id) => [$id => (int) (($charged[$id] ?? 0) - ($paid[$id] ?? 0))]);
    }

    /**
     * Phân bổ tiền đã đóng của 1 học sinh theo lớp — ưu tiên trừ vào lớp ghi danh trước.
     * Trả [class_id => ['charged' => , 'collected' => , 'owed' => ]].
     */
    private function allocateByClass(Student $student): array
    {
        $rows = $student->classStudents()->orderBy('id')->get();
        $charged = [];
        foreach ($rows as $cs) {
            $charged[$cs->class_id] = (int) StudentSession::where('student_id', $student->id)
                ->whereHas('classSession', fn ($q) => $q->where('class_id', $cs->class_id))
                ->sum('amount');
        }
        $remaining = (int) $student->payments()->sum('amount');
        $result = [];
        foreach ($rows as $cs) {
            $ch = $charged[$cs->class_id] ?? 0;
            $collected = min($remaining, $ch);
            $result[$cs->class_id] = ['charged' => $ch, 'collected' => (int) $collected, 'owed' => (int) ($ch - $collected)];
            $remaining -= $collected;
        }

        return $result;
    }

    /** [student_id => đơn giá thấp nhất] để suy số buổi chưa đóng. */
    private function primaryPriceMap(int $tid): Collection
    {
        return \App\Models\ClassStudent::whereHas('student', fn ($q) => $q->where('teacher_id', $tid))
            ->selectRaw('student_id, MIN(price_per_session) p')->groupBy('student_id')->pluck('p', 'student_id');
    }
}
