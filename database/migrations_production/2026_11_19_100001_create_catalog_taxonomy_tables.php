<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Khởi tạo các bảng danh mục phân loại sách: thể loại, tác giả và nhà xuất bản.
     *
     * Quy tắc bất biến:
     * - Nhà xuất bản (`publishers`) tách biệt hoàn toàn với nhà cung cấp và chi nhánh Book_Store.
     * - Thể loại (`book_categories`) hỗ trợ phân cấp cha-con tự tham chiếu an toàn (nullOnDelete).
     */
    public function up(): void
    {
        Schema::create('book_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('book_categories')
                ->nullOnDelete();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order'], 'book_categories_active_sort_idx');
            $table->index('parent_id', 'book_categories_parent_idx');
        });

        Schema::create('authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->string('nationality', 100)->nullable();
            $table->text('bio')->nullable();
            $table->timestamps();

            $table->index('name', 'authors_name_idx');
        });

        Schema::create('publishers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('slug', 160)->unique();
            $table->string('website', 255)->nullable();
            $table->string('address', 255)->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index('name', 'publishers_name_idx');
        });
    }

    /**
     * Thu hồi các bảng danh mục phân loại sách theo thứ tự an toàn khóa ngoại.
     */
    public function down(): void
    {
        Schema::dropIfExists('publishers');
        Schema::dropIfExists('authors');
        Schema::dropIfExists('book_categories');
    }
};
