<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Link mở bot (giáo viên lấy từ Zalo Bot Creator) để phụ huynh bấm mở + sinh QR.
            $table->string('zalo_bot_link')->nullable()->after('zalo_bot_name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('zalo_bot_link');
        });
    }
};
