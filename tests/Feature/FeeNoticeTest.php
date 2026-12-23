<?php

namespace Tests\Feature;

use App\Http\Controllers\TeacherController;
use App\Models\ClassSchedule;
use App\Models\ClassSession;
use App\Models\ClassStudent;
use App\Models\Classroom;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentSession;
use App\Models\User;
use App\Support\Fees;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Quy tắc hiển thị học phí trong TIN NHẮN (và màn phụ huynh):
 *  - Loại tháng hiện tại khi còn đang diễn ra (chưa tới kỳ chốt).
 *  - 2 ngày cuối tháng: đưa tháng hiện tại vào, gắn "tạm tính" khi còn buổi chưa học.
 */
class FeeNoticeTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private Student $student;
    private Classroom $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::create([
            'name' => 'GV', 'email' => 'gv@fee.local', 'password' => 'x', 'role' => 'owner',
        ]);
        $this->student = Student::create([
            'teacher_id' => $this->teacher->id, 'full_name' => 'Bé A', 'student_code' => 'FEE01',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Lớp + lịch cố định vào 1 thứ (để điều khiển "còn buổi sắp tới"). */
    private function makeClass(int $weekday, int $price = 100000): void
    {
        $this->class = Classroom::create([
            'teacher_id' => $this->teacher->id, 'name' => 'Lớp A', 'type' => 'group',
            'grade' => 9, 'subject' => 'Toán', 'status' => 'active',
            'start_date' => '2026-01-01', 'default_price' => $price,
        ]);
        ClassSchedule::create([
            'class_id' => $this->class->id, 'weekday' => $weekday,
            'start_time' => '17:30:00', 'end_time' => '19:00:00',
        ]);
        ClassStudent::create([
            'student_id' => $this->student->id, 'class_id' => $this->class->id,
            'price_per_session' => $price, 'status' => 'active', 'joined_at' => '2026-01-01',
        ]);
    }

    /** Một buổi ĐÃ điểm danh (đã chốt tiền) trong tháng. */
    private function charge(string $date, int $amount): void
    {
        $cs = ClassSession::create([
            'class_id' => $this->class->id, 'date' => $date,
            'start_time' => '17:30:00', 'end_time' => '19:00:00',
            'type' => 'regular', 'attendance_submitted_at' => Carbon::parse($date.' 19:00:00'),
        ]);
        StudentSession::create([
            'class_session_id' => $cs->id, 'student_id' => $this->student->id,
            'status' => 'present', 'session_units' => 1, 'amount' => $amount,
        ]);
    }

    private function pay(int $amount, string $paidAt): void
    {
        Payment::create([
            'student_id' => $this->student->id, 'teacher_id' => $this->teacher->id,
            'amount' => $amount, 'paid_at' => $paidAt, 'method' => 'cash',
        ]);
    }

    public function test_mid_month_excludes_current_month(): void
    {
        // Hôm nay 23/12/2026, lớp còn buổi vào 28/12 → tháng 12 đang diễn ra.
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        $this->makeClass(Carbon::create(2026, 12, 28)->dayOfWeekIso);
        $this->charge('2026-11-10', 200000); // nợ T11
        $this->charge('2026-12-10', 100000); // T12 (đang diễn ra)

        $notice = Fees::unpaidMonthsForNotice($this->student);

        $labels = array_column($notice['months'], 'label');
        $this->assertSame(['Tháng 11/2026'], $labels, 'Chỉ đòi T11, KHÔNG đòi T12 đang diễn ra');
        $this->assertSame(200000, $notice['total']);
        $this->assertSame(0, $notice['pendingSessions']);
    }

    public function test_month_end_includes_current_month_as_provisional(): void
    {
        // Hôm nay 30/12/2026 (cửa sổ chốt sớm), còn buổi 31/12 chưa điểm danh → tạm tính.
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10));
        $this->makeClass(Carbon::create(2026, 12, 31)->dayOfWeekIso);
        $this->charge('2026-11-10', 200000);
        $this->charge('2026-12-10', 100000);

        $notice = Fees::unpaidMonthsForNotice($this->student);

        $this->assertSame(['Tháng 11/2026', 'Tháng 12/2026'], array_column($notice['months'], 'label'));
        $this->assertSame(300000, $notice['total']);
        $this->assertGreaterThanOrEqual(1, $notice['pendingSessions']);

        $dec = collect($notice['months'])->firstWhere('ym', '2026-12');
        $this->assertTrue($dec['provisional'], 'T12 phải gắn cờ tạm tính vì còn buổi 31/12');
        $nov = collect($notice['months'])->firstWhere('ym', '2026-11');
        $this->assertFalse($nov['provisional']);

        // Có liệt kê chi tiết buổi chưa học (31/12).
        $this->assertNotEmpty($notice['pendingDetails']);
        $this->assertSame('31/12', $notice['pendingDetails'][0]->date->format('d/m'));
    }

    public function test_only_current_ongoing_month_owed_returns_empty(): void
    {
        // 23/12, T11 đã đóng đủ, chỉ còn nợ T12 đang diễn ra → không có gì để đòi.
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        $this->makeClass(Carbon::create(2026, 12, 28)->dayOfWeekIso);
        $this->charge('2026-11-10', 200000);
        $this->charge('2026-12-10', 100000);
        $this->pay(200000, '2026-12-20'); // FIFO: bù hết T11

        $notice = Fees::unpaidMonthsForNotice($this->student);

        $this->assertSame([], $notice['months']);
        $this->assertSame(0, $notice['total']);
    }

    public function test_message_text_has_link_and_provisional(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 30, 10));
        $this->makeClass(Carbon::create(2026, 12, 31)->dayOfWeekIso);
        $this->charge('2026-11-10', 200000);
        $this->charge('2026-12-10', 100000);

        $m = new \ReflectionMethod(TeacherController::class, 'buildFeeNoticeMessage');
        $m->setAccessible(true);
        $msg = $m->invoke(new TeacherController, $this->student);

        $this->assertStringContainsString('Tháng 11/2026', $msg);
        // Dòng tháng hiện tại theo format mới: "(Tạm tính)" + ghi chú sẽ cập nhật sau N buổi.
        $this->assertStringContainsString('Tháng 12/2026 (Tạm tính):', $msg);
        $this->assertStringContainsString('sẽ được cập nhật sau các buổi học còn lại trong tháng 12', $msg);
        $this->assertStringContainsString('Tổng cần đóng', $msg);
        // Có liệt kê buổi học chưa diễn ra, nêu rõ chưa tính vào tổng + chỉ tăng sau điểm danh.
        $this->assertStringContainsString('CHƯA diễn ra', $msg);
        $this->assertStringContainsString('CHƯA tính vào tổng', $msg);
        $this->assertStringContainsString('sau khi', mb_strtolower($msg));
        $this->assertStringContainsString('điểm danh', $msg);
        $this->assertStringContainsString('31/12', $msg);
        $this->assertStringContainsString('Lớp A', $msg);
        // Link về màn phụ huynh của đúng học sinh.
        $this->assertStringContainsString('/search/FEE01', $msg);
    }

    public function test_message_null_when_nothing_due(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        $this->makeClass(Carbon::create(2026, 12, 28)->dayOfWeekIso);
        $this->charge('2026-12-10', 100000); // chỉ T12 đang diễn ra

        $m = new \ReflectionMethod(TeacherController::class, 'buildFeeNoticeMessage');
        $m->setAccessible(true);
        $this->assertNull($m->invoke(new TeacherController, $this->student));
    }
}
