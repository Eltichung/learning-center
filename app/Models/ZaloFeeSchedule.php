<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lịch TỰ ĐỘNG nhắc học phí qua Zalo: mỗi dòng = 1 mốc (ngày trong tháng + giờ) của 1 giáo viên.
 * Cho phép nhiều mốc; command `zalo:fee-reminders` chạy theo scheduler sẽ gửi khi tới mốc.
 */
class ZaloFeeSchedule extends Model
{
    protected $fillable = [
        'teacher_id', 'day_of_month', 'send_time', 'enabled', 'last_sent_date',
    ];

    protected $casts = [
        'day_of_month' => 'integer',
        'enabled' => 'boolean',
        'last_sent_date' => 'date',
    ];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    /** Giờ hiển thị HH:MM (cắt bỏ giây nếu DB trả 'HH:MM:SS'). */
    public function timeLabel(): string
    {
        return substr((string) $this->send_time, 0, 5);
    }
}
