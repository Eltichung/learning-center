<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zalo_fee_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->index();
            $table->unsignedTinyInteger('day_of_month'); // 1..31 (ngày 29–31 ở tháng ngắn tự lùi về cuối tháng)
            $table->string('send_time', 5)->default('08:00'); // 'HH:MM'
            $table->boolean('enabled')->default(true);
            $table->date('last_sent_date')->nullable(); // chống gửi trùng trong ngày
            $table->timestamps();

            $table->index(['teacher_id', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zalo_fee_schedules');
    }
};
