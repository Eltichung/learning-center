<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttendanceLog extends Model
{
    protected $fillable = [
        'class_session_id', 'user_id', 'action',
        'present_count', 'total_amount', 'snapshot',
    ];

    protected $casts = ['snapshot' => 'array'];

    /** Số HS có mặt (đến học: có mặt / học bù) — suy từ snapshot từng em. */
    public function attendedCount(): int
    {
        return collect($this->snapshot ?? [])
            ->whereIn('status', ['present', 'makeup'])->count();
    }

    /** Số HS vắng (vắng có phép + vắng không phép) — suy từ snapshot từng em. */
    public function absentCount(): int
    {
        return collect($this->snapshot ?? [])
            ->whereIn('status', ['absent', 'excused'])->count();
    }

    public function classSession()
    {
        return $this->belongsTo(ClassSession::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
