<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Nhiều bot Zalo cho mỗi giáo viên + cơ chế xoay bot.
 *
 * Mỗi bot Zalo chỉ nhận ~50 người tương tác, nên giáo viên cần nhập nhiều bot.
 * Bảng zalo_bots lưu từng bot (token, link, webhook, giới hạn). Học sinh (phụ huynh)
 * được gán vào 1 bot qua students.zalo_bot_id.
 *
 * Migration GIỮ NGUYÊN webhook_id của bot cũ (đang gắn trên users) để không phải
 * đăng ký lại webhook với Zalo, và backfill zalo_bot_id cho học sinh/log đã có.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zalo_bots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->index();
            $table->string('name')->nullable();
            $table->text('bot_token');                 // mã hoá ở tầng model
            $table->string('bot_link')->nullable();    // Deeplink mở bot (cho phụ huynh)
            $table->string('webhook_id')->unique();
            $table->string('webhook_secret')->nullable();
            $table->unsignedInteger('capacity')->default(50);
            $table->boolean('enabled')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('students', function (Blueprint $table) {
            $table->unsignedBigInteger('zalo_bot_id')->nullable()->after('zalo_chat_id')->index();
        });

        if (Schema::hasTable('zalo_logs')) {
            Schema::table('zalo_logs', function (Blueprint $table) {
                $table->unsignedBigInteger('zalo_bot_id')->nullable()->after('teacher_id')->index();
            });
        }

        // Chuyển bot đơn hiện có (trên users) sang zalo_bots + backfill.
        $users = DB::table('users')
            ->whereNotNull('zalo_bot_token')
            ->where('zalo_bot_token', '!=', '')
            ->get();

        foreach ($users as $u) {
            $botId = DB::table('zalo_bots')->insertGetId([
                'teacher_id' => $u->id,
                'name' => $u->zalo_bot_name,
                'bot_token' => $u->zalo_bot_token,      // chép nguyên ciphertext (cùng APP_KEY)
                'bot_link' => $u->zalo_bot_link,
                'webhook_id' => $u->zalo_webhook_id ?: Str::random(32),
                'webhook_secret' => $u->zalo_webhook_secret,
                'capacity' => 50,
                'enabled' => (bool) ($u->zalo_enabled ?? true),
                'position' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('students')
                ->where('teacher_id', $u->id)
                ->whereNotNull('zalo_chat_id')
                ->update(['zalo_bot_id' => $botId]);

            if (Schema::hasTable('zalo_logs')) {
                DB::table('zalo_logs')->where('teacher_id', $u->id)->update(['zalo_bot_id' => $botId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('zalo_bot_id');
        });
        if (Schema::hasTable('zalo_logs')) {
            Schema::table('zalo_logs', function (Blueprint $table) {
                $table->dropColumn('zalo_bot_id');
            });
        }
        Schema::dropIfExists('zalo_bots');
    }
};
