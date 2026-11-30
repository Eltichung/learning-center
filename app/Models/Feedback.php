<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Feedback extends Model
{
    // "feedback" là danh từ không đếm được → Laravel không tự thêm "s", khai báo rõ tên bảng.
    protected $table = 'feedbacks';

    public const CATEGORIES = [
        'suggestion' => 'Góp ý',
        'bug'        => 'Báo lỗi',
        'feature'    => 'Đề xuất tính năng',
    ];

    public const STATUSES = [
        'new'      => 'Mới',
        'resolved' => 'Đã xử lý',
    ];

    protected $fillable = [
        'user_id', 'name', 'email', 'phone', 'category', 'content', 'status', 'resolved_at',
    ];

    protected $casts = ['resolved_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? $this->category;
    }

    /** Lớp màu chip theo loại (dùng class .chip có sẵn: r=đỏ, a=vàng, g=xanh, n=xám). */
    public function categoryChip(): string
    {
        return match ($this->category) {
            'bug'     => 'r',
            'feature' => 'a',
            default   => 'n',
        };
    }
}
