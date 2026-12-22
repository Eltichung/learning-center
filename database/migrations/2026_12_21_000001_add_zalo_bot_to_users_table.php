<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Token bot Zalo của giáo viên (được mã hoá qua cast 'encrypted' ở model).
            $table->text('zalo_bot_token')->nullable()->after('qr_image_path');
            // Tên tài khoản bot (account_name trả về từ getMe) — hiển thị trạng thái.
            $table->string('zalo_bot_name')->nullable()->after('zalo_bot_token');
            // Định danh công khai nằm trên URL webhook: /zalo/webhook/{zalo_webhook_id}.
            $table->string('zalo_webhook_id')->nullable()->unique()->after('zalo_bot_name');
            // Secret để đối chiếu header X-Bot-Api-Secret-Token của Zalo.
            $table->string('zalo_webhook_secret')->nullable()->after('zalo_webhook_id');
            // Bật/tắt gửi thông báo Zalo cho giáo viên này.
            $table->boolean('zalo_enabled')->default(false)->after('zalo_webhook_secret');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'zalo_bot_token',
                'zalo_bot_name',
                'zalo_webhook_id',
                'zalo_webhook_secret',
                'zalo_enabled',
            ]);
        });
    }
};
