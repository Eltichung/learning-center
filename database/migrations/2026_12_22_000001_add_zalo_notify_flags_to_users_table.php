<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Bật/tắt từng loại thông báo Zalo tự động (mặc định bật).
            $table->boolean('zalo_notify_payment')->default(true)->after('zalo_enabled');
            $table->boolean('zalo_notify_attendance')->default(true)->after('zalo_notify_payment');
            $table->boolean('zalo_notify_comment')->default(true)->after('zalo_notify_attendance');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['zalo_notify_payment', 'zalo_notify_attendance', 'zalo_notify_comment']);
        });
    }
};
