<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng lưu trữ danh sách Tác phẩm Yêu thích (Wishlist) của độc giả (`book_favorites`).
 *
 * Quy tắc:
 * - Mỗi tài khoản (`user_id`) chỉ lưu tối đa 1 dòng cho mỗi tác phẩm (`book_id`).
 * - Tự động xóa cascade khi tài khoản hoặc tác phẩm bị xóa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('book_favorites')) {
            return;
        }

        Schema::create('book_favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('book_id')->constrained('books')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'book_id'], 'book_favorites_user_book_unique');
            $table->index(['user_id', 'created_at'], 'book_favorites_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_favorites');
    }
};
