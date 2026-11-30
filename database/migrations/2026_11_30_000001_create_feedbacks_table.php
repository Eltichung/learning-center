<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Góp ý của người dùng (giáo viên) gửi cho đội ngũ quản trị.
     * Lưu snapshot tên/email/SĐT lúc gửi để support liên hệ được kể cả khi tài khoản đổi thông tin.
     */
    public function up(): void
    {
        Schema::create('feedbacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('category', 20)->default('suggestion'); // suggestion | bug | feature
            $table->text('content');
            $table->string('status', 20)->default('new');          // new | resolved
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedbacks');
    }
};
