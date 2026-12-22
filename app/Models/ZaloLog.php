<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Nhật ký tương tác Zalo (xem migration create_zalo_logs_table).
 *
 * direction: 'out' = bot gửi đi (tính vào hạn mức 3000/tháng) · 'in' = phụ huynh nhắn tới.
 */
class ZaloLog extends Model
{
    protected $fillable = ['teacher_id', 'zalo_bot_id', 'chat_id', 'direction', 'kind'];

    /** Ghi 1 dòng log, không bao giờ làm gãy luồng gọi (nuốt mọi lỗi). */
    public static function record(int $teacherId, string $direction, ?string $chatId = null, ?string $kind = null, ?int $botId = null): void
    {
        try {
            static::create([
                'teacher_id' => $teacherId,
                'zalo_bot_id' => $botId,
                'chat_id' => $chatId,
                'direction' => $direction,
                'kind' => $kind,
            ]);
        } catch (\Throwable $e) {
            // Thống kê không được phép làm hỏng việc gửi/nhận tin.
        }
    }
}
