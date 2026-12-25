<?php

namespace App\Services;

use App\Models\Feedback;
use App\Models\PlanOrder;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Bắn thông báo vận hành cho admin qua 1 bot Telegram.
 *
 * Dùng 1 bot + 1 chat_id cấu hình trong .env:
 *   TELEGRAM_ADMIN_BOT_TOKEN, TELEGRAM_ADMIN_CHAT_ID
 *
 * - Chưa cấu hình → bỏ qua (không lỗi).
 * - Gửi lỗi → chỉ ghi log, không làm hỏng luồng người dùng.
 * - Các hàm sự kiện gửi *sau khi response đã trả về* (afterResponse) nên không chặn request.
 */
class TelegramNotifier
{
    /* ---------------- Sự kiện ---------------- */

    /** GV đăng ký tài khoản mới. */
    public function newUser(User $u): void
    {
        $this->sendAfterResponse(
            "🆕 <b>Giáo viên đăng ký mới</b>\n"
            ."👤 ".self::esc($u->name)."\n"
            ."📧 ".self::esc($u->email)."\n"
            ."📱 ".self::esc($u->phone)."\n"
            ."🕒 ".now()->format('H:i d/m/Y')
        );
    }

    /** Người dùng báo đã chuyển khoản (nạp tiền mua gói) — chờ admin duyệt. */
    public function paymentNotified(PlanOrder $order): void
    {
        $u = $order->user;
        $planName = $order->plan?->name ?? ('#'.$order->plan_id);

        $this->sendAfterResponse(
            "💰 <b>Báo đã chuyển khoản</b>\n"
            ."👤 ".self::esc($u?->name)." (".self::esc($u?->email).")\n"
            ."📦 Gói: ".self::esc($planName)." × ".$order->months." tháng\n"
            ."💵 ".Money::vnd((int) $order->amount)."\n"
            ."🧾 Mã: <code>".self::esc($order->code)."</code>\n"
            ."🕒 ".now()->format('H:i d/m/Y')."\n"
            ."→ Vào trang Admin để duyệt."
        );
    }

    /** Người dùng gửi góp ý / báo lỗi / đề xuất. */
    public function feedback(Feedback $fb): void
    {
        $this->sendAfterResponse(
            "💬 <b>Góp ý mới</b> · ".self::esc($fb->categoryLabel())."\n"
            ."👤 ".self::esc($fb->name)." (".self::esc($fb->email).")"
                .($fb->phone ? " · ".self::esc($fb->phone) : "")."\n"
            ."📝 ".self::esc($fb->content)."\n"
            ."🕒 ".now()->format('H:i d/m/Y')
        );
    }

    /* ---------------- Gửi ---------------- */

    /** Gửi 1 tin nhắn (HTML) tới chat admin ngay. Trả về true nếu thành công. */
    public function send(string $text): bool
    {
        $token  = (string) config('services.telegram.admin_bot_token');
        $chatId = (string) config('services.telegram.admin_chat_id');
        if ($token === '' || $chatId === '') {
            return false; // chưa cấu hình → bỏ qua
        }

        try {
            $res = Http::timeout((int) config('services.telegram.timeout', 8))
                ->asJson()
                ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $text,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);

            if ($res->json('ok') !== true) {
                Log::warning('Telegram admin notify failed', ['resp' => $res->body()]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Telegram admin notify error: '.$e->getMessage());

            return false;
        }
    }

    /** Gửi sau khi response đã trả về — không chặn request của người dùng. */
    public function sendAfterResponse(string $text): void
    {
        dispatch(function () use ($text) {
            app(self::class)->send($text);
        })->afterResponse();
    }

    /** Escape cho Telegram parse_mode=HTML (chỉ cần & < >). */
    private static function esc(?string $s): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $s);
    }
}
