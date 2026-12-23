<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Client gọi Zalo Bot Platform API (bot-api.zaloplatforms.com).
 *
 * Mỗi giáo viên có 1 bot token riêng, nên mọi method đều nhận token tường minh.
 * Không method nào ném exception ra ngoài: lỗi được log và trả về mảng
 * ['ok' => false, ...] để luồng nghiệp vụ của giáo viên không bao giờ bị gãy.
 */
class ZaloBot
{
    /** Gọi 1 method của Bot API. Luôn trả về mảng, không ném exception. */
    protected function call(string $token, string $method, array $payload = []): array
    {
        $base = rtrim((string) config('services.zalo.base'), '/');
        $timeout = (int) config('services.zalo.timeout', 8);
        $url = "{$base}/bot{$token}/{$method}";

        try {
            $res = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);

            $json = $res->json();
            if (! is_array($json)) {
                Log::warning('Zalo bot: phản hồi không phải JSON', ['method' => $method, 'status' => $res->status()]);

                return ['ok' => false, 'error' => 'invalid_response', 'status' => $res->status()];
            }

            return $json;
        } catch (Throwable $e) {
            Log::warning('Zalo bot: gọi API thất bại', ['method' => $method, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'request_failed', 'message' => $e->getMessage()];
        }
    }

    /** Xác thực token + lấy thông tin bot. */
    public function getMe(string $token): array
    {
        return $this->call($token, 'getMe');
    }

    /**
     * Gửi tin nhắn văn bản (1–2000 ký tự).
     *
     * Truyền $teacherId (+$kind) để ghi vào nhật ký zalo_logs phục vụ thống kê hạn mức
     * 3000 tin/tháng. Chỉ ghi khi Zalo nhận (ok=true).
     */
    public function sendMessage(string $token, string $chatId, string $text, ?int $teacherId = null, ?string $kind = null, ?int $botId = null): array
    {
        // Zalo giới hạn 2000 ký tự — cắt an toàn theo ký tự đa byte.
        $text = mb_substr($text, 0, 2000);

        $res = $this->call($token, 'sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
        ]);

        if ($teacherId !== null && ($res['ok'] ?? false) === true) {
            \App\Models\ZaloLog::record($teacherId, 'out', $chatId, $kind, $botId);
        }

        return $res;
    }

    /** Đăng ký webhook nhận tin đến. */
    public function setWebhook(string $token, string $url, string $secret): array
    {
        return $this->call($token, 'setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
        ]);
    }

    /** Gỡ webhook. */
    public function deleteWebhook(string $token): array
    {
        return $this->call($token, 'deleteWebhook');
    }

    /**
     * Gửi thông báo cho phụ huynh của 1 học sinh — không chặn request.
     *
     * Chỉ gửi khi: giáo viên đang bật Zalo (zaloActive) VÀ học sinh đã liên kết
     * (có chat_id). Việc gửi chạy sau khi response trả về (afterResponse) nên
     * không làm chậm thao tác của giáo viên và không cần queue worker.
     */
    public function notifyStudent(Student $student, string $text, ?string $type = null): void
    {
        if (! $student->zaloLinked()) {
            return;
        }

        // Gửi qua ĐÚNG bot mà phụ huynh đã liên kết (mỗi HS gắn 1 bot).
        $bot = $student->zaloBot; // App\Models\ZaloBotAccount
        if (! $bot || ! $bot->enabled || empty($bot->bot_token)) {
            return;
        }

        $teacher = $student->teacher; // App\Models\User
        // Tôn trọng cờ bật/tắt loại tin tự động; gửi thủ công thì truyền $type = null để bỏ qua.
        if ($type !== null && $teacher && ! $teacher->zaloNotifies($type)) {
            return;
        }

        $token = $bot->bot_token;
        $chatId = (string) $student->zalo_chat_id;
        $teacherId = (int) $student->teacher_id;
        $botId = (int) $bot->id;
        $kind = $type; // payment | attendance | comment

        dispatch(function () use ($token, $chatId, $text, $teacherId, $kind, $botId) {
            $this->sendMessage($token, $chatId, $text, $teacherId, $kind, $botId);
        })->afterResponse();
    }

    /**
     * Gửi NGAY (đồng bộ) cho phụ huynh 1 học sinh — dùng cho gửi thủ công để báo kết quả.
     * Bỏ qua cờ bật/tắt loại tin (GV chủ động gửi). Trả về true nếu gửi thành công.
     */
    public function sendToStudent(Student $student, string $text, string $kind = 'manual'): bool
    {
        if (! $student->zaloLinked()) {
            return false;
        }
        $bot = $student->zaloBot;
        if (! $bot || ! $bot->enabled || empty($bot->bot_token)) {
            return false;
        }

        $res = $this->sendMessage($bot->bot_token, (string) $student->zalo_chat_id, $text, (int) $student->teacher_id, $kind, (int) $bot->id);

        return ($res['ok'] ?? false) === true;
    }
}
