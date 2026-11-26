<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Khởi tạo bảng thẻ mô tả / thể loại phụ dùng chung (`book_tags`) và các bảng liên kết nhiều-nhiều
     * với danh mục con (`book_category_tag`) và tác phẩm sách (`book_tag`).
     *
     * Quy tắc mô hình hóa:
     * - Tách biệt rõ ràng Danh mục phân cấp (`book_categories`: cha -> con) với Thẻ mô tả (`book_tags`: nhiều-nhiều, tái sử dụng).
     * - Không tạo trùng thẻ theo từng danh mục; một thẻ có thể dùng chung cho nhiều danh mục và nhiều tác phẩm.
     */
    public function up(): void
    {
        Schema::create('book_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 120)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('name', 'book_tags_name_idx');
            $table->index('is_active', 'book_tags_active_idx');
        });

        Schema::create('book_category_tag', function (Blueprint $table): void {
            $table->foreignId('book_category_id')
                ->constrained('book_categories')
                ->cascadeOnDelete();
            $table->foreignId('book_tag_id')
                ->constrained('book_tags')
                ->cascadeOnDelete();

            $table->primary(['book_category_id', 'book_tag_id']);
            $table->index('book_tag_id', 'book_category_tag_tag_idx');
        });

        Schema::create('book_tag', function (Blueprint $table): void {
            $table->foreignId('book_id')
                ->constrained('books')
                ->cascadeOnDelete();
            $table->foreignId('book_tag_id')
                ->constrained('book_tags')
                ->cascadeOnDelete();

            $table->primary(['book_id', 'book_tag_id']);
            $table->index('book_tag_id', 'book_tag_tag_idx');
        });
    }

    /**
     * Thu hồi các bảng thẻ mô tả theo đúng thứ tự khóa ngoại an toàn.
     */
    public function down(): void
    {
        Schema::dropIfExists('book_tag');
        Schema::dropIfExists('book_category_tag');
        Schema::dropIfExists('book_tags');
    }
};
