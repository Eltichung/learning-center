<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nhật ký Zalo: mỗi dòng là 1 tin bot GỬI ('out') hoặc 1 tin phụ huynh NHẮN tới ('in').
 * Dùng để thống kê: số tin đã gửi trong tháng (hạn mức 3000/tháng của bot) và
 * số người đã tương tác với bot (đếm chat_id khác nhau ở chiều 'in').
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zalo_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->index();
            $table->string('chat_id')->nullable();
            $table->string('direction', 8);        // 'in' | 'out'
            $table->string('kind')->nullable();    // out: payment/attendance/comment/welcome/confirm/hint/manual · in: event_name
            $table->timestamps();
            $table->index(['teacher_id', 'direction', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_logs');
    }
};
