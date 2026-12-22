<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use App\Models\ZaloBotAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZaloWebhookTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;
    private ZaloBotAccount $bot;
    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'bot-api.zaloplatforms.com/*' => Http::response(['ok' => true, 'result' => ['message_id' => 'm1']], 200),
        ]);

        $this->teacher = User::create([
            'name' => 'GV Test',
            'email' => 'gv@test.local',
            'password' => 'secret',
            'role' => 'owner',
        ]);

        $this->bot = ZaloBotAccount::create([
            'teacher_id' => $this->teacher->id,
            'name' => 'TestBot',
            'bot_token' => 'TOKEN123',
            'bot_link' => 'https://bot.zaloplatforms.com/bots/1',
            'webhook_id' => 'wid-abc',
            'webhook_secret' => 'super-secret-token',
            'capacity' => 50,
            'enabled' => true,
            'position' => 1,
        ]);

        $this->student = Student::create([
            'teacher_id' => $this->teacher->id,
            'full_name' => 'Nguyễn Bảo An',
            'student_code' => 'AN01',
            'parent_phone' => '0912 345 678',
        ]);
    }

    private function payload(string $text, string $chatId = 'chat-1'): array
    {
        return [
            'event_name' => 'message.text.received',
            'message' => [
                'message_id' => 'x1',
                'text' => $text,
                'from' => ['id' => $chatId],
                'chat' => ['id' => $chatId, 'chat_type' => 'PRIVATE'],
            ],
        ];
    }

    private function hit(array $payload, string $secret = 'super-secret-token')
    {
        return $this->withHeader('X-Bot-Api-Secret-Token', $secret)
            ->postJson('/zalo/webhook/wid-abc', $payload);
    }

    public function test_links_by_student_code(): void
    {
        $this->hit($this->payload('AN01'))->assertOk();

        $this->student->refresh();
        $this->assertSame('chat-1', $this->student->zalo_chat_id);
        $this->assertSame($this->bot->id, $this->student->zalo_bot_id);
        $this->assertNotNull($this->student->zalo_linked_at);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && str_contains((string) ($r['text'] ?? ''), 'Liên kết thành công'));
    }

    public function test_student_code_is_case_insensitive(): void
    {
        $this->hit($this->payload('an01'))->assertOk();
        $this->assertSame('chat-1', $this->student->refresh()->zalo_chat_id);
    }

    public function test_links_by_parent_phone_ignoring_formatting(): void
    {
        $this->hit($this->payload('0912345678'))->assertOk();
        $this->assertSame('chat-1', $this->student->refresh()->zalo_chat_id);
    }

    public function test_phone_links_all_siblings(): void
    {
        $sibling = Student::create([
            'teacher_id' => $this->teacher->id,
            'full_name' => 'Nguyễn Bảo Bình',
            'student_code' => 'BINH01',
            'parent_phone' => '0912345678',
        ]);

        $this->hit($this->payload('0912345678', 'chat-9'))->assertOk();

        $this->assertSame('chat-9', $this->student->refresh()->zalo_chat_id);
        $this->assertSame('chat-9', $sibling->refresh()->zalo_chat_id);
    }

    public function test_rejects_wrong_secret(): void
    {
        $this->hit($this->payload('AN01'), 'wrong')->assertStatus(403);
        $this->assertNull($this->student->refresh()->zalo_chat_id);
        Http::assertNothingSent();
    }

    public function test_unknown_webhook_id_returns_404(): void
    {
        $this->withHeader('X-Bot-Api-Secret-Token', 'super-secret-token')
            ->postJson('/zalo/webhook/does-not-exist', $this->payload('AN01'))
            ->assertStatus(404);
    }

    public function test_unknown_text_sends_welcome(): void
    {
        $this->hit($this->payload('xin chào bot'))->assertOk();

        $this->assertNull($this->student->refresh()->zalo_chat_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && str_contains((string) ($r['text'] ?? ''), 'Mã tra cứu'));
    }

    public function test_non_text_event_sends_hint(): void
    {
        // Danh thiếp / ảnh: Zalo gửi event message.*.received không kèm text → nhắc phụ huynh gõ đúng dạng.
        $this->hit([
            'event_name' => 'message.unsupported.received',
            'message' => ['chat' => ['id' => 'chat-1']],
        ])->assertOk();

        $this->assertNull($this->student->refresh()->zalo_chat_id);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage')
            && str_contains((string) ($r['text'] ?? ''), 'danh thiếp'));
    }

    public function test_non_text_event_is_silent_when_already_linked(): void
    {
        // Đã liên kết rồi: danh thiếp gửi kèm sau khi thành công KHÔNG bị nhắc "lỗi" (tránh khó hiểu).
        $this->student->update(['zalo_chat_id' => 'chat-1']);

        $this->hit([
            'event_name' => 'message.unsupported.received',
            'message' => ['chat' => ['id' => 'chat-1']],
        ])->assertOk();

        Http::assertNothingSent();
    }

    public function test_links_when_code_has_dk_prefix(): void
    {
        // Nút "dán mã" chép "DK <mã>" để Zalo không biến thành danh thiếp — webhook phải tách tiền tố.
        $this->hit($this->payload('DK AN01'))->assertOk();

        $this->assertSame('chat-1', $this->student->refresh()->zalo_chat_id);
    }

    public function test_links_when_phone_has_dk_prefix(): void
    {
        $this->hit($this->payload('DK 0912345678'))->assertOk();

        $this->assertSame('chat-1', $this->student->refresh()->zalo_chat_id);
    }

    public function test_active_bot_rotates_to_next_when_first_is_full(): void
    {
        // Lấp đầy bot 1 (giới hạn 1 người).
        $this->bot->update(['capacity' => 1]);
        Student::create([
            'teacher_id' => $this->teacher->id, 'full_name' => 'Đầy', 'student_code' => 'FULL1',
            'zalo_chat_id' => 'chat-full', 'zalo_bot_id' => $this->bot->id,
        ]);

        $bot2 = ZaloBotAccount::create([
            'teacher_id' => $this->teacher->id, 'name' => 'Bot 2', 'bot_token' => 'TOKEN2',
            'bot_link' => 'https://bot.zaloplatforms.com/bots/2', 'webhook_id' => 'wid-2',
            'webhook_secret' => 'secret-2', 'capacity' => 50, 'enabled' => true, 'position' => 2,
        ]);

        // Bot 1 đầy → phụ huynh mới được xoay sang bot 2.
        $this->assertSame($bot2->id, $this->teacher->refresh()->activeZaloBot()->id);
    }
}
