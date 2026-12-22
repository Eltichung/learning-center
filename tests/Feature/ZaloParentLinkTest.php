<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZaloParentLinkTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => 'GV', 'email' => 'gv'.uniqid().'@t.local', 'password' => 'x', 'role' => 'owner',
            'zalo_bot_token' => 'TOK', 'zalo_bot_name' => 'Bot', 'zalo_bot_link' => 'https://zalo.me/mybot',
            'zalo_enabled' => true,
        ], $overrides));
    }

    private function student(User $teacher, array $overrides = []): Student
    {
        return Student::create(array_merge([
            'teacher_id' => $teacher->id, 'full_name' => 'Bé A', 'student_code' => 'BEA'.random_int(100, 999),
        ], $overrides));
    }

    public function test_qr_endpoint_returns_png_when_configured(): void
    {
        $t = $this->teacher();
        $s = $this->student($t);

        $res = $this->get("/search/{$s->student_code}/zalo-qr.png");

        $res->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith("\x89PNG", $res->getContent());
    }

    public function test_qr_download_sets_attachment_header(): void
    {
        $t = $this->teacher();
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr.png?dl=1")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="zalo-bot-qr.png"');
    }

    public function test_qr_404_when_bot_link_missing(): void
    {
        $t = $this->teacher(['zalo_bot_link' => null]);
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr.png")->assertNotFound();
    }

    public function test_qr_404_when_zalo_disabled(): void
    {
        $t = $this->teacher(['zalo_enabled' => false]);
        $s = $this->student($t);

        $this->get("/search/{$s->student_code}/zalo-qr.png")->assertNotFound();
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
