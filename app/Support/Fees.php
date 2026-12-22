<?php

namespace App\Support;

use App\Models\Student;

/**
 * Tính học phí chưa đóng theo tháng (phân bổ FIFO: tiền đã đóng trừ tháng cũ trước).
 *
 * Tách riêng để tái dùng cho thông báo Zalo mà không phải nhân bản logic trong
 * LookupController (trang phụ huynh).
 */
class Fees
{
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
     * Các tháng còn nợ (owed > 0), cũ → mới.
     * Trả [['ym'=>'2026-06', 'label'=>'Tháng 6/2026', 'owed'=>150000], ...].
     */
    public static function unpaidMonths(Student $student): array
    {
        $charged = self::chargedByMonth($student);
        $paid = (int) self::paidByMonth($student)->sum();

        $out = [];
        foreach ($charged->keys()->sort()->values() as $ym) {
            $ch = (int) $charged[$ym];
            $covered = (int) min($paid, $ch);
            $paid -= $covered;
            $owed = $ch - $covered;
            if ($owed > 0) {
                [$y, $m] = explode('-', $ym);
                $out[] = ['ym' => $ym, 'label' => 'Tháng ' . (int) $m . '/' . $y, 'owed' => $owed];
            }
        }

        return $out;
    }
}
