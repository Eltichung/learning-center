<?php

namespace App\Console\Commands;

use App\Models\Student;
use App\Models\ZaloFeeSchedule;
use App\Services\ZaloBot;
use App\Support\Fees;
use Illuminate\Console\Command;

/**
 * Tự động nhắc học phí qua Zalo theo các mốc giáo viên đã cài (ngày trong tháng + giờ).
 * Chạy định kỳ qua scheduler. Mỗi mốc gửi tối đa 1 lần/ngày (cột last_sent_date).
 *
 * Gửi cho HS đã liên kết Zalo và còn nợ các THÁNG ĐÃ CHỐT (dùng Fees::noticeMessage,
 * nên không đòi tháng đang diễn ra). HS không còn nợ → bỏ qua.
 */
class SendZaloFeeReminders extends Command
{
    protected $signature = 'zalo:fee-reminders {--force : Gửi ngay mọi mốc đang bật, bỏ qua kiểm tra ngày/giờ}';

    protected $description = 'Gửi tin tự động nhắc học phí theo lịch của từng giáo viên';

    public function handle(ZaloBot $bot): int
    {
        $now = now();
        $today = $now->toDateString();
        $daysInMonth = $now->daysInMonth;
        $force = (bool) $this->option('force');

        $schedules = ZaloFeeSchedule::where('enabled', true)->get();
        $totalSent = 0;

        foreach ($schedules as $sch) {
            if (! $force) {
                // Ngày 29–31 ở tháng ngắn → lùi về ngày cuối tháng.
                $effectiveDay = min((int) $sch->day_of_month, $daysInMonth);
                if ((int) $now->day !== $effectiveDay) {
                    continue;
                }
                // Đã tới giờ chưa?
                [$h, $m] = array_pad(explode(':', (string) $sch->send_time), 2, '0');
                $scheduledAt = $now->copy()->setTime((int) $h, (int) $m, 0);
                if ($now->lt($scheduledAt)) {
                    continue;
                }
                // Hôm nay đã gửi mốc này rồi?
                if ($sch->last_sent_date && $sch->last_sent_date->toDateString() === $today) {
                    continue;
                }
            }

            $sent = $this->sendForTeacher((int) $sch->teacher_id, $bot);
            $sch->update(['last_sent_date' => $today]);
            $totalSent += $sent;
            $this->info("Mốc #{$sch->id} (GV {$sch->teacher_id}, {$sch->day_of_month} {$sch->timeLabel()}): đã gửi {$sent} tin.");
        }

        $this->info("Xong. Tổng đã gửi: {$totalSent} tin.");

        return self::SUCCESS;
    }

    /** Gửi nhắc học phí cho các HS đã liên kết + còn nợ của 1 giáo viên. Trả số tin đã gửi. */
    private function sendForTeacher(int $teacherId, ZaloBot $bot): int
    {
        $students = Student::where('teacher_id', $teacherId)
            ->where('status', 'active')          // bỏ qua HS đã nghỉ
            ->whereNotNull('zalo_chat_id')       // chỉ HS đã liên kết Zalo
            ->get();

        $count = 0;
        foreach ($students as $student) {
            $msg = Fees::noticeMessage($student);
            if ($msg === null) {                 // không nợ tháng đã chốt → bỏ qua
                continue;
            }
            if ($bot->sendToStudent($student, $msg, 'payment')) {
                $count++;
            }
        }

        return $count;
    }
}
