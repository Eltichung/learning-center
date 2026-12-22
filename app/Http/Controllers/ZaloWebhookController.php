<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\ZaloBotAccount;
use App\Models\ZaloLog;
use App\Services\ZaloBot;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Nhận webhook từ Zalo Bot Platform.
 *
 * Phụ huynh nhắn cho bot **Mã tra cứu** (student_code) HOẶC **SĐT phụ huynh** →
 * ghép chat_id của phụ huynh vào (các) hồ sơ học sinh khớp, để gửi thông báo sau này.
 * Một SĐT có thể khớp nhiều con → liên kết tất cả.
 *
 * Route công khai (miễn CSRF). Xác thực nguồn bằng header
 * X-Bot-Api-Secret-Token mà Zalo echo lại đúng secret đã đăng ký.
 */
class ZaloWebhookController extends Controller
{
    /** Tin chào/hướng dẫn gửi khi chưa nhận ra nội dung phụ huynh nhắn. */
    private const WELCOME =
        "👋 Chào phụ huynh! Đây là bot thông báo tự động của lớp học.\n\n"
        . "Để nhận thông báo học phí, điểm danh và nhận xét của con, phụ huynh vui lòng nhắn cho bot theo dạng:\n\n"
        . "DK <mã tra cứu của con>\n\n"
        . "Ví dụ: DK 0966076686\n\n"
        . "(Mã tra cứu do giáo viên cung cấp. Gõ chữ DK phía trước để Zalo không tự chuyển thành danh thiếp.)\n\n"
        . "Nếu chưa có mã tra cứu, vui lòng liên hệ giáo viên để được cung cấp.";

    /** Gửi khi phụ huynh gửi danh thiếp/ảnh/sticker (Zalo không kèm nội dung đọc được). */
    private const UNSUPPORTED =
        "⚠️ Bot chưa đọc được nội dung bạn vừa gửi (có thể bạn đã gửi DANH THIẾP hoặc số điện thoại).\n\n"
        . "Vui lòng GÕ tin nhắn theo dạng:\n\n"
        . "DK <mã tra cứu của con>\n\n"
        . "Ví dụ: DK 0966076686\n\n"
        . "(Gõ chữ DK phía trước để Zalo không tự chuyển thành danh thiếp.)";

    public function __construct(private ZaloBot $bot)
    {
    }

    public function handle(Request $request, string $wid)
    {
        // Nhận diện BOT theo webhook_id (mỗi giáo viên có thể có nhiều bot).
        $bot = ZaloBotAccount::where('webhook_id', $wid)->first();
        if (! $bot) {
            return response()->json(['ok' => false], 404);
        }
        $teacherId = (int) $bot->teacher_id;

        // Đối chiếu secret: so khớp an toàn (hash_equals) chống dò.
        $secret = (string) $request->header('X-Bot-Api-Secret-Token', '');
        if (! $bot->webhook_secret || ! hash_equals((string) $bot->webhook_secret, $secret)) {
            return response()->json(['ok' => false], 403);
        }

        $event = (string) $request->input('event_name', '');
        $chatId = $request->input('message.chat.id');
        $text = trim((string) $request->input('message.text', ''));
        $token = $bot->bot_token;

        // Nhật ký tin ĐẾN: đếm số người đã tương tác với bot (chat_id khác nhau).
        if ($chatId && str_starts_with($event, 'message.')) {
            ZaloLog::record($teacherId, 'in', (string) $chatId, $event, $bot->id);
        }

        // Tin KHÔNG phải văn bản: phụ huynh gửi danh thiếp/SĐT bị Zalo chuyển thành danh thiếp
        // (event message.unsupported.received — KHÔNG kèm nội dung), hoặc ảnh/sticker.
        // → nhắc phụ huynh gõ đúng dạng, NHƯNG chỉ khi chat này CHƯA liên kết (tránh báo "lỗi"
        //   ngay sau khi vừa liên kết thành công — Zalo thường gửi kèm 1 danh thiếp). Vẫn trả 200.
        if ($event !== 'message.text.received' || $text === '') {
            $alreadyLinked = $chatId && Student::where('teacher_id', $teacherId)
                ->where('zalo_chat_id', (string) $chatId)
                ->exists();

            if ($chatId && $token && ! $alreadyLinked && str_starts_with($event, 'message.')) {
                $this->bot->sendMessage($token, (string) $chatId, self::UNSUPPORTED, $teacherId, 'hint', $bot->id);
            }

            return response()->json(['ok' => true]);
        }

        $students = $this->matchStudents($teacherId, $text);

        if ($students->isEmpty()) {
            if ($token) {
                $this->bot->sendMessage($token, (string) $chatId, self::WELCOME, $teacherId, 'welcome', $bot->id);
            }

            return response()->json(['ok' => true]);
        }

        // Gán phụ huynh vào ĐÚNG bot họ vừa nhắn (để sau này gửi thông báo qua bot đó).
        foreach ($students as $s) {
            $s->update(['zalo_chat_id' => (string) $chatId, 'zalo_linked_at' => now(), 'zalo_bot_id' => $bot->id]);
        }

        if ($token) {
            $names = $students->pluck('full_name')->implode(', ');
            $msg = $students->count() === 1
                ? "✅ Liên kết thành công! Phụ huynh của {$names} sẽ nhận thông báo học phí, điểm danh và nhận xét tại đây."
                : "✅ Liên kết thành công {$students->count()} học sinh: {$names}.\nPhụ huynh sẽ nhận thông báo học phí, điểm danh và nhận xét tại đây.";
            $this->bot->sendMessage($token, (string) $chatId, $msg, $teacherId, 'confirm', $bot->id);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Tìm học sinh khớp nội dung phụ huynh nhắn, trong phạm vi giáo viên:
     *  1) Mã tra cứu (student_code) — khớp chính xác, bỏ hoa/thường → 1 học sinh.
     *     Có bỏ tiền tố từ khoá (DK/ĐK/MÃ…) để phụ huynh dán "DK <mã>" vẫn khớp.
     *  2) SĐT phụ huynh — so theo chữ số → có thể nhiều con cùng SĐT.
     */
    private function matchStudents(int $tid, string $text): Collection
    {
        $t = trim($text);

        // Bỏ tiền tố từ khoá nếu có: DK, ĐK, DANG KY, ĐĂNG KÝ, MA, MÃ (kèm : - . nếu có).
        $stripped = trim((string) preg_replace(
            '/^\s*(dk|đk|dang\s*ky|đăng\s*ký|ma|mã)\s*[:\-\.]?\s*/iu',
            '',
            $t
        ));

        foreach (array_values(array_unique(array_filter([$t, $stripped]))) as $cand) {
            $byCode = Student::where('teacher_id', $tid)
                ->whereRaw('LOWER(student_code) = ?', [mb_strtolower($cand)])
                ->get();
            if ($byCode->isNotEmpty()) {
                return $byCode;
            }
        }

        $digits = preg_replace('/\D/', '', $t);
        if (strlen((string) $digits) >= 8) {
            return Student::where('teacher_id', $tid)
                ->whereNotNull('parent_phone')
                ->get()
                ->filter(fn ($s) => preg_replace('/\D/', '', (string) $s->parent_phone) === $digits)
                ->values();
        }

        return collect();
    }
}
