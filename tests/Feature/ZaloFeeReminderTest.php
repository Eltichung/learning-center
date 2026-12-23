<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\ClassStudent;
use App\Models\Classroom;
use App\Models\Student;
use App\Models\StudentSession;
use App\Models\User;
use App\Models\ZaloBotAccount;
use App\Models\ZaloFeeSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZaloFeeReminderTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'm1']], 200)]);

        $this->teacher = User::create([
            'name' => 'GV', 'email' => 'gv@sch.local', 'password' => 'x', 'role' => 'owner',
        ]);
        $bot = ZaloBotAccount::create([
            'teacher_id' => $this->teacher->id, 'name' => 'Bot', 'bot_token' => 'TOK',
            'webhook_id' => 'wid-sch', 'webhook_secret' => 's', 'capacity' => 50, 'enabled' => true, 'position' => 1,
        ]);
        $this->student = Student::create([
            'teacher_id' => $this->teacher->id, 'full_name' => 'Bé A', 'student_code' => 'SCH01',
            'status' => 'active', 'zalo_chat_id' => 'chat-1', 'zalo_bot_id' => $bot->id,
        ]);

        // Nợ tháng 11 (đã chốt): 1 lớp + 1 buổi đã điểm danh 200k, chưa đóng.
        $class = Classroom::create([
            'teacher_id' => $this->teacher->id, 'name' => 'Lớp A', 'type' => 'group', 'grade' => 9,
            'subject' => 'Toán', 'status' => 'active', 'start_date' => '2026-01-01', 'default_price' => 200000,
        ]);
        ClassStudent::create([
            'student_id' => $this->student->id, 'class_id' => $class->id,
            'price_per_session' => 200000, 'status' => 'active', 'joined_at' => '2026-01-01',
        ]);
        $cs = ClassSession::create([
            'class_id' => $class->id, 'date' => '2026-11-10', 'start_time' => '17:30:00', 'end_time' => '19:00:00',
            'type' => 'regular', 'attendance_submitted_at' => Carbon::parse('2026-11-10 19:00:00'),
        ]);
        StudentSession::create([
            'class_session_id' => $cs->id, 'student_id' => $this->student->id,
            'status' => 'present', 'session_units' => 1, 'amount' => 200000,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sends_when_schedule_due_and_marks_sent(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        $sch = ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 23, 'send_time' => '08:00', 'enabled' => true,
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();

        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && $r['chat_id'] === 'chat-1'
            && str_contains((string) ($r['text'] ?? ''), 'Học phí'));
        $this->assertSame('2026-12-23', $sch->refresh()->last_sent_date->toDateString());
    }

    public function test_does_not_send_when_day_not_matching(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 10, 'send_time' => '08:00', 'enabled' => true,
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_does_not_send_before_time(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 7, 0)); // trước 08:00
        ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 23, 'send_time' => '08:00', 'enabled' => true,
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_does_not_resend_same_day(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 23, 'send_time' => '08:00',
            'enabled' => true, 'last_sent_date' => '2026-12-23',
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_disabled_schedule_is_skipped(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 23, 10));
        ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 23, 'send_time' => '08:00', 'enabled' => false,
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_clamps_day_to_end_of_short_month(): void
    {
        // Tháng 2/2026 có 28 ngày; mốc ngày 31 → gửi vào 28.
        Carbon::setTestNow(Carbon::create(2026, 2, 28, 10));
        $sch = ZaloFeeSchedule::create([
            'teacher_id' => $this->teacher->id, 'day_of_month' => 31, 'send_time' => '08:00', 'enabled' => true,
        ]);

        $this->artisan('zalo:fee-reminders')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage'));
        $this->assertSame('2026-02-28', $sch->refresh()->last_sent_date->toDateString());
    }
}
