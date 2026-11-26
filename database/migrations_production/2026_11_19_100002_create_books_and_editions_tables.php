<?php

declare(strict_types=1);

use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Khởi tạo bảng tác phẩm sách, quan hệ nhiều-nhiều (thể loại, tác giả) và phiên bản bán hàng (sách in / eBook).
     *
     * Quy tắc bất biến:
     * - Giá bán lưu dạng số nguyên dương VNĐ (`price_vnd`, `compare_at_price_vnd`), tuyệt đối không dùng số thực.
     * - Một tác phẩm (`books`) có thể có nhiều phiên bản (`book_editions`) ở định dạng `printed` và `ebook`.
     * - Tệp đọc thử (`preview_file_path`) tách biệt hoàn toàn với tệp nội dung đầy đủ (`full_content_path`, chỉ lưu đĩa riêng tư).
     */
    public function up(): void
    {
        Schema::create('books', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 220)->unique();
            $table->string('subtitle', 255)->nullable();
            $table->foreignId('publisher_id')
                ->nullable()
                ->constrained('publishers')
                ->nullOnDelete();
            $table->unsignedSmallInteger('publication_year')->nullable();
            $table->string('language_code', 10)->default('vi');
            $table->text('summary')->nullable();
            $table->text('description')->nullable();
            $table->string('cover_path', 255)->nullable();
            $table->string('status', 20)->default(BookStatus::Draft->value);
            $table->boolean('is_featured')->default(false);
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'is_featured'], 'books_status_featured_idx');
            $table->index('title', 'books_title_idx');
            $table->index('publisher_id', 'books_publisher_idx');
        });

        Schema::create('book_category', function (Blueprint $table): void {
            $table->foreignId('book_id')
                ->constrained('books')
                ->cascadeOnDelete();
            $table->foreignId('book_category_id')
                ->constrained('book_categories')
                ->cascadeOnDelete();

            $table->primary(['book_id', 'book_category_id']);
            $table->index('book_category_id', 'book_category_category_idx');
        });

        Schema::create('author_book', function (Blueprint $table): void {
            $table->foreignId('book_id')
                ->constrained('books')
                ->cascadeOnDelete();
            $table->foreignId('author_id')
                ->constrained('authors')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['book_id', 'author_id']);
            $table->index('author_id', 'author_book_author_idx');
        });

        Schema::create('book_editions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id')
                ->constrained('books')
                ->cascadeOnDelete();
            $table->string('format', 20);
            $table->string('edition_label', 120);
            $table->string('sku', 64)->unique();
            $table->string('isbn', 32)->nullable()->unique();
            $table->unsignedBigInteger('price_vnd');
            $table->unsignedBigInteger('compare_at_price_vnd')->nullable();
            $table->unsignedInteger('page_count')->nullable();
            $table->unsignedInteger('weight_grams')->nullable();
            $table->string('dimensions', 80)->nullable();
            $table->string('cover_type', 60)->nullable();
            $table->string('ebook_file_format', 30)->nullable();
            $table->string('preview_file_path', 255)->nullable();
            $table->string('full_content_path', 255)->nullable();
            $table->string('status', 20)->default(EditionStatus::Active->value);
            $table->timestamps();

            $table->index(['book_id', 'format', 'status'], 'book_editions_book_format_status_idx');
            $table->index('format', 'book_editions_format_idx');
        });
    }

    /**
     * Thu hồi các bảng tác phẩm, bảng trung gian và phiên bản theo thứ tự an toàn khóa ngoại.
     */
    public function down(): void
    {
        Schema::dropIfExists('book_editions');
        Schema::dropIfExists('author_book');
        Schema::dropIfExists('book_category');
        Schema::dropIfExists('books');
    }
};
