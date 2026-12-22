<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use App\Models\ZaloBotAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZaloParentLinkTest extends TestCase
{
    use RefreshDatabase;

    private ?ZaloBotAccount $lastBot = null;

    private function teacher(array $overrides = []): User
    {
        $u = User::create([
            'name' => 'GV', 'email' => 'gv'.uniqid().'@t.local', 'password' => 'x', 'role' => 'owner',
        ]);

        $this->lastBot = ZaloBotAccount::create([
            'teacher_id' => $u->id, 'name' => 'Bot', 'bot_token' => 'TOK',
            'bot_link' => array_key_exists('zalo_bot_link', $overrides) ? $overrides['zalo_bot_link'] : 'https://zalo.me/mybot',
            'webhook_id' => 'wid'.uniqid(), 'webhook_secret' => 's', 'capacity' => 50,
            'enabled' => array_key_exists('zalo_enabled', $overrides) ? (bool) $overrides['zalo_enabled'] : true,
            'position' => 1,
        ]);

        return $u;
    }

    private function student(User $teacher, array $overrides = []): Student
    {
        $o = array_merge([
            'teacher_id' => $teacher->id, 'full_name' => 'Bé A', 'student_code' => 'BEA'.random_int(100, 999),
        ], $overrides);

        // Học sinh đã liên kết (test truyền zalo_chat_id) → gắn vào bot vừa tạo.
        if (! empty($o['zalo_chat_id']) && empty($o['zalo_bot_id']) && $this->lastBot) {
            $o['zalo_bot_id'] = $this->lastBot->id;
        }

        return Student::create($o);
    }

    public function test_qr_endpoint_returns_png_when_configured(): void
    {
        $t = $this->teacher();
        $s = $this->student($t);

        $res = $this->get("/search/{$s->student_code}/zalo-qr");

        $res->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG", $res->getContent());
    }

    public function test_qr_download_sets_attachment_header(): void
    {
        $t = $this->teacher();
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr?dl=1")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="zalo-bot-qr.png"');
    }

    public function test_qr_404_when_bot_link_missing(): void
    {
        $t = $this->teacher(['zalo_bot_link' => null]);
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr")->assertNotFound();
    }

    public function test_qr_404_when_zalo_disabled(): void
    {
        $t = $this->teacher(['zalo_enabled' => false]);
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr")->assertNotFound();
    }

    public function test_parent_page_shows_bell_and_code_when_ready(): void
    {
        $t = $this->teacher();
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}")
            ->assertOk()
            ->assertSee('Nhận thông báo')
            ->assertSee($s->student_code);
    }

    public function test_parent_page_hides_bell_when_already_linked(): void
    {
        $t = $this->teacher();
        $s = $this->student($t, ['zalo_chat_id' => 'chat-1']);

        $this->get("/search/{$s->student_code}")
            ->assertOk()
            ->assertDontSee('🔔 Nhận thông báo');
    }
}
