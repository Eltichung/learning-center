<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Một bot Zalo của giáo viên (bảng zalo_bots). Mỗi giáo viên có thể nhập nhiều bot
 * vì mỗi bot chỉ nhận ~50 người tương tác; phụ huynh mới được "xoay" sang bot còn chỗ.
 */
class ZaloBotAccount extends Model
{
    protected $table = 'zalo_bots';

    protected $fillable = [
        'teacher_id', 'name', 'bot_token', 'bot_link',
        'webhook_id', 'webhook_secret', 'capacity', 'enabled', 'position',
    ];

    protected $hidden = ['bot_token', 'webhook_secret'];

    protected $casts = [
        'bot_token' => 'encrypted',
        'enabled' => 'boolean',
        'capacity' => 'integer',
        'position' => 'integer',
    ];

    public function teacher(): BelongsTo { return $this->belongsTo(User::class, 'teacher_id'); }

    public function students(): HasMany { return $this->hasMany(Student::class, 'zalo_bot_id'); }

    /** Số người (phụ huynh) đã liên kết qua bot này. */
    public function linkedCount(): int
    {
        return (int) Student::where('zalo_bot_id', $this->id)
            ->whereNotNull('zalo_chat_id')
            ->count();
    }

    /** Bot còn nhận thêm người không: đang bật, có token, chưa đầy. */
    public function hasRoom(): bool
    {
        return $this->enabled
            && ! empty($this->bot_token)
            && $this->linkedCount() < $this->capacity;
    }
}
