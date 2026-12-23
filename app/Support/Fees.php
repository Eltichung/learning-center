<?php

namespace App\Support;

use App\Models\ClassSession;
use App\Models\Student;
use Carbon\Carbon;

/**
 * Tính học phí chưa đóng theo tháng (phân bổ FIFO: tiền đã đóng trừ tháng cũ trước).
 *
 * Nguồn CHUNG cho cả trang phụ huynh (LookupController) và thông báo Zalo, để quy tắc
 * "tháng đang diễn ra chưa đòi / 2 ngày cuối tháng chốt sớm + tạm tính" không bị lệch nhau.
 */
class Fees
{
    /** Số ngày cuối tháng coi như đã chốt sớm (để kịp nhắc trước khi hết tháng). */
    public const FEE_CLOSE_DAYS = 2;

    /** [Y-m => tiền phát sinh] từ buổi điểm danh (bỏ buổi xoá mềm). */
    public static function chargedByMonth(Student $student)
    {
        return $student->studentSessions()
            ->join('class_sessions', 'student_sessions.class_session_id', '=', 'class_sessions.id')
            ->whereNull('class_sessions.deleted_at')
            ->selectRaw("DATE_FORMAT(class_sessions.date, '%Y-%m') ym, COALESCE(SUM(student_sessions.amount),0) amt")
            ->groupBy('ym')->pluck('amt', 'ym');
    }

    /** [Y-m => tiền đã đóng] theo paid_at. */
    public static function paidByMonth(Student $student)
    {
        return $student->payments()
            ->selectRaw("DATE_FORMAT(paid_at, '%Y-%m') ym, COALESCE(SUM(amount),0) amt")
            ->groupBy('ym')->pluck('amt', 'ym');
    }

    /**
     * Phân bổ tiền đã đóng theo FIFO (trừ tháng cũ trước) lên các tháng CÓ phát sinh.
     * Trả [Y-m => (charged, paid = phần được trừ, owed)].
     */
    public static function allocateByMonth($charged, $paid): array
    {
        $months = $charged->keys()->sort()->values(); // cũ → mới
        $pool = (int) $paid->sum();
        $alloc = [];
        foreach ($months as $ym) {
            $ch = (int) $charged[$ym];
            $covered = (int) min($pool, $ch);
            $alloc[$ym] = (object) ['charged' => $ch, 'paid' => $covered, 'owed' => $ch - $covered];
            $pool -= $covered;
        }

        return $alloc;
    }

    /**
     * Các tháng còn nợ (owed > 0), cũ → mới — KHÔNG lọc tháng đang diễn ra.
     * Dùng khi cần toàn bộ lịch sử nợ.
     */
    public static function unpaidMonths(Student $student): array
    {
        $alloc = self::allocateByMonth(self::chargedByMonth($student), self::paidByMonth($student));

        $out = [];
        foreach (collect($alloc)->keys()->sort()->values() as $ym) {
            if ($alloc[$ym]->owed <= 0) {
                continue;
            }
            [$y, $m] = explode('-', $ym);
            $out[] = ['ym' => $ym, 'label' => 'Tháng ' . (int) $m . '/' . $y, 'owed' => (int) $alloc[$ym]->owed];
        }

        return $out;
    }

    /** Hôm nay đã nằm trong cửa sổ chốt sớm cuối tháng chưa? */
    public static function inFeeCloseWindow(): bool
    {
        $today = now();

        return $today->day > $today->daysInMonth - self::FEE_CLOSE_DAYS;
    }

    /** Số buổi trong tháng CHƯA điểm danh (từ hôm nay đến hết tháng). */
    public static function pendingSessionsThisMonth(Student $student): int
    {
        return count(self::pendingSessionDetails($student));
    }

    /**
     * Chi tiết các buổi trong tháng CHƯA điểm danh, từ hôm nay đến hết tháng.
     * Buổi đã điểm danh / đã báo nghỉ / đã xoá thì bỏ — tiền không đổi nữa.
     * Trả [ (object){ date: Carbon, time: 'HH:mm', class: string, price: int }, ... ] theo ngày tăng dần.
     * Dùng cho phần "tạm tính": liệt kê buổi chưa học + giá dự kiến.
     */
    public static function pendingSessionDetails(Student $student): array
    {
        $today = now()->startOfDay();
        $eom = now()->endOfMonth()->startOfDay();
        $fmt = fn ($t) => $t ? Carbon::parse($t)->format('H:i:s') : '';
        $hm = fn ($t) => $t ? Carbon::parse($t)->format('H:i') : '';

        $existing = ClassSession::withTrashed()
            ->whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->whereBetween('date', [$today->toDateString(), $eom->toDateString()])
            ->get();

        $byKey = [];
        foreach ($existing as $s) {
            $byKey[$s->class_id.'|'.Carbon::parse($s->date)->toDateString().'|'.$fmt($s->start_time)] = $s;
        }

        $settled = fn ($s) => $s->trashed() || $s->attendance_submitted_at || $s->type === 'off';

        // Giá + tên lớp theo từng lớp của học sinh.
        $classInfo = [];
        foreach ($student->classStudents as $cs) {
            $classInfo[$cs->class_id] = [
                'price' => (int) ($cs->price_per_session ?? optional($cs->classroom)->default_price ?? 0),
                'name' => optional($cs->classroom)->name ?? ('Lớp #'.$cs->class_id),
            ];
        }

        $out = [];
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
                    $out[] = (object) [
                        'date' => $d->copy(),
                        'time' => $hm($sch->start_time),
                        'class' => $classInfo[$cs->class_id]['name'] ?? '',
                        'price' => $classInfo[$cs->class_id]['price'] ?? 0,
                    ];
                }
            }
        }

        // 2) Buổi bù / tạo thủ công không nằm trong lịch cố định
        foreach ($existing as $s) {
            $key = $s->class_id.'|'.Carbon::parse($s->date)->toDateString().'|'.$fmt($s->start_time);
            if (isset($seen[$key]) || $settled($s)) {
                continue;
            }
            $out[] = (object) [
                'date' => Carbon::parse($s->date),
                'time' => $hm($s->start_time),
                'class' => $classInfo[$s->class_id]['name'] ?? '',
                'price' => $classInfo[$s->class_id]['price'] ?? 0,
            ];
        }

        usort($out, fn ($a, $b) => [$a->date->timestamp, $a->time] <=> [$b->date->timestamp, $b->time]);

        return $out;
    }

    /**
     * Tháng hiện tại CÒN ĐANG DIỄN RA? = vẫn còn buổi học (lịch cố định hoặc buổi bù)
     * từ hôm nay đến hết tháng. Hết buổi rồi thì coi như đã chốt dù chưa sang tháng mới.
     * Trong FEE_CLOSE_DAYS ngày cuối tháng luôn coi là đã chốt (để kịp nhắc).
     */
    public static function currentMonthOngoing(Student $student): bool
    {
        $today = now()->startOfDay();
        $eom = now()->endOfMonth()->startOfDay();

        if (self::inFeeCloseWindow()) {
            return false;
        }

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

        return ClassSession::whereIn('class_id', $student->classStudents->pluck('class_id'))
            ->where('type', 'makeup')
            ->whereBetween('date', [$today->toDateString(), $eom->toDateString()])
            ->exists();
    }

    /**
     * Soạn nội dung tin NHẮC HỌC PHÍ hoàn chỉnh (dùng chung cho gửi thủ công + tự động):
     *  - Chỉ liệt kê tháng ĐÃ CHỐT còn nợ; tháng hiện tại chỉ vào khi chốt sớm cuối tháng (tạm tính).
     *  - Liệt kê các buổi học CHƯA diễn ra (không tính vào tổng), kèm link màn phụ huynh.
     * Trả null khi không có gì để đòi (chưa tới kỳ) → không gửi.
     */
    public static function noticeMessage(Student $student): ?string
    {
        $notice = self::unpaidMonthsForNotice($student);
        if (empty($notice['months'])) {
            return null;
        }

        $lines = collect($notice['months'])
            ->map(function ($m) {
                if ($m['provisional']) {
                    $mm = (int) explode('-', $m['ym'])[1];

                    return '• ' . $m['label'] . ' (Tạm tính): ' . Money::vnd($m['owed'])
                        . ' (sẽ được cập nhật sau các buổi học còn lại trong tháng ' . $mm . ')';
                }

                return '• ' . $m['label'] . ': ' . Money::vnd($m['owed']);
            })
            ->implode("\n");

        $msg = '💰 Học phí của ' . $student->full_name
            . "\n\nHọc phí các tháng chưa đóng:\n" . $lines
            . "\nTổng cần đóng: " . Money::vnd($notice['total']);

        if (collect($notice['months'])->contains('provisional', true) && ! empty($notice['pendingDetails'])) {
            $msg .= "\n\n(*) Các buổi học CHƯA diễn ra trong tháng — CHƯA tính vào tổng cần đóng ở trên:";
            foreach ($notice['pendingDetails'] as $p) {
                $line = '• ' . $p->date->format('d/m') . ($p->time ? ' ' . $p->time : '');
                if ($p->class !== '') {
                    $line .= ' · ' . $p->class;
                }
                if ($p->price > 0) {
                    $line .= ' (dự kiến ' . Money::vnd($p->price) . ')';
                }
                $msg .= "\n" . $line;
            }
            $msg .= "\nHọc phí chỉ tăng SAU KHI các buổi này được điểm danh.";
        }

        $msg .= "\n\n👉 Xem chi tiết học phí, điểm danh, nhận xét tại:\n"
            . route('parent.info', $student->student_code);

        return $msg;
    }

    /**
     * Danh sách tháng còn nợ để GỬI TIN NHẮC / hiển thị "cần đóng":
     *  - LOẠI tháng hiện tại khi còn đang diễn ra (chưa đến kỳ chốt).
     *  - Trong 2 ngày cuối tháng: đưa tháng hiện tại vào, gắn cờ `provisional`
     *    (tạm tính) khi còn buổi chưa điểm danh.
     *
     * Trả: ['months' => [['ym','label','owed','provisional'], ...], 'total' => int, 'pendingSessions' => int]
     */
    public static function unpaidMonthsForNotice(Student $student): array
    {
        $alloc = self::allocateByMonth(self::chargedByMonth($student), self::paidByMonth($student));

        $curYm = now()->format('Y-m');
        $ongoingYm = self::currentMonthOngoing($student) ? $curYm : null;
        $pendingDetails = self::inFeeCloseWindow() ? self::pendingSessionDetails($student) : [];
        $pending = count($pendingDetails);

        $months = [];
        foreach (collect($alloc)->keys()->sort()->values() as $ym) { // cũ → mới
            if ($alloc[$ym]->owed <= 0 || $ym === $ongoingYm) {
                continue;
            }
            [$y, $m] = explode('-', $ym);
            $months[] = [
                'ym' => $ym,
                'label' => 'Tháng ' . (int) $m . '/' . $y,
                'owed' => (int) $alloc[$ym]->owed,
                'provisional' => $ym === $curYm && $pending > 0,
            ];
        }

        return [
            'months' => $months,
            'total' => array_sum(array_column($months, 'owed')),
            'pendingSessions' => $pending,
            'pendingDetails' => $pendingDetails,
        ];
    }
}
