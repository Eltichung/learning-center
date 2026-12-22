<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            // chat_id của phụ huynh với bot của giáo viên (lấy được sau khi phụ huynh nhắn bot).
            $table->string('zalo_chat_id')->nullable()->after('parent_contact');
            // Thời điểm liên kết thành công.
            $table->timestamp('zalo_linked_at')->nullable()->after('zalo_chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['zalo_chat_id', 'zalo_linked_at']);
        });
    }
};
