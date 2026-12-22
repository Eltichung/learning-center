<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use App\Models\ZaloBotAccount;
use App\Services\ZaloBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZaloBotServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_send_message_posts_to_correct_url_and_body(): void
    {
        Http::fake(['bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'm1']], 200)]);

        $res = app(ZaloBot::class)->sendMessage('TOK', 'chat-9', 'Xin chào');

        $this->assertTrue($res['ok']);
        Http::assertSent(fn ($r) => $r->url() === 'https://bot-api.zaloplatforms.com/botTOK/sendMessage'
            && $r['chat_id'] === 'chat-9'
            && $r['text'] === 'Xin chào');
    }

    public function test_send_message_truncates_to_2000_chars(): void
    {
        Http::fake(['bot-api.zaloplatforms.com/*' => Http::response(['ok' => true], 200)]);

        app(ZaloBot::class)->sendMessage('TOK', 'c', str_repeat('a', 2500));

        Http::assertSent(fn ($r) => mb_strlen((string) $r['text']) === 2000);
    }

    public function test_get_me_hits_get_me_endpoint(): void
    {
        Http::fake(['bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['account_name' => 'Bot']], 200)]);

        $res = app(ZaloBot::class)->getMe('TOK');

        $this->assertSame('Bot', $res['result']['account_name']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/botTOK/getMe'));
    }

    public function test_request_failure_returns_ok_false_without_throwing(): void
    {
        Http::fake(fn () => throw new \RuntimeException('network down'));

        $res = app(ZaloBot::class)->sendMessage('TOK', 'c', 'hi');

        $this->assertFalse($res['ok']);
    }

    public function test_notify_student_does_nothing_when_not_linked(): void
    {
        Http::fake();
        $teacher = User::create([
            'name' => 'GV', 'email' => 'a@b.local', 'password' => 'x', 'role' => 'owner',
            'zalo_bot_token' => 'TOK', 'zalo_enabled' => true,
        ]);
        $student = Student::create([
            'teacher_id' => $teacher->id, 'full_name' => 'A', 'student_code' => 'A1',
            // không có zalo_chat_id → chưa liên kết
        ]);

        app(ZaloBot::class)->notifyStudent($student, 'test');

        Http::assertNothingSent();
    }

    public function test_notify_student_does_nothing_when_bot_disabled(): void
    {
        Http::fake();
        $teacher = User::create([
            'name' => 'GV', 'email' => 'c@d.local', 'password' => 'x', 'role' => 'owner',
        ]);
        $bot = ZaloBotAccount::create([
            'teacher_id' => $teacher->id, 'name' => 'Bot', 'bot_token' => 'TOK',
            'webhook_id' => 'w1', 'webhook_secret' => 's', 'capacity' => 50, 'enabled' => false, 'position' => 1,
        ]);
        $student = Student::create([
            'teacher_id' => $teacher->id, 'full_name' => 'B', 'student_code' => 'B1',
            'zalo_chat_id' => 'chat-5', 'zalo_bot_id' => $bot->id,
        ]);

        app(ZaloBot::class)->notifyStudent($student, 'test');

        Http::assertNothingSent();
    }

    public function test_send_to_student_uses_its_bot_token(): void
    {
        Http::fake(['bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'm1']], 200)]);
        $teacher = User::create([
            'name' => 'GV', 'email' => 'e@f.local', 'password' => 'x', 'role' => 'owner',
        ]);
        $bot = ZaloBotAccount::create([
            'teacher_id' => $teacher->id, 'name' => 'Bot', 'bot_token' => 'TOKX',
            'webhook_id' => 'w2', 'webhook_secret' => 's', 'capacity' => 50, 'enabled' => true, 'position' => 1,
        ]);
        $student = Student::create([
            'teacher_id' => $teacher->id, 'full_name' => 'C', 'student_code' => 'C1',
            'zalo_chat_id' => 'chat-7', 'zalo_bot_id' => $bot->id,
        ]);

        $ok = app(ZaloBot::class)->sendToStudent($student, 'Xin chào PH');

        $this->assertTrue($ok);
        // Gửi qua ĐÚNG token của bot HS đang gắn.
        Http::assertSent(fn ($r) => $r->url() === 'https://bot-api.zaloplatforms.com/botTOKX/sendMessage'
            && $r['chat_id'] === 'chat-7');
    }
}
