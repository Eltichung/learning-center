<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tự động nhắc học phí qua Zalo theo lịch của từng giáo viên.
// Chạy mỗi phút để bám sát giờ đã cài; command tự kiểm tra mốc + chống gửi trùng trong ngày.
Schedule::command('zalo:fee-reminders')->everyMinute()->withoutOverlapping();
