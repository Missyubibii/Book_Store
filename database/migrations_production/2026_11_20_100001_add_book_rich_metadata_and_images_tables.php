<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bổ sung siêu dữ liệu thư mục chi tiết cho `books`, thông tin định giá/nguồn giá/tồn kho ban đầu cho `book_editions`,
     * và tạo bảng thư viện ảnh đa hình (`book_images`) với chống trùng ảnh bằng mã băm SHA-256.
     *
     * Quy tắc bảo toàn:
     * - Toàn bộ cột mới trên `books` và `book_editions` đều nullable hoặc có giá trị mặc định an toàn (0 mất dữ liệu cũ).
     * - `stock_quantity` mặc định bằng `0` (chưa xác nhận tồn kho cho tới khi có phiếu nhập kho thực tế).
     */
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table): void {
            $table->string('original_title', 200)->nullable()->after('subtitle');
            $table->string('translators', 255)->nullable()->after('original_title');
            $table->string('publication_date', 32)->nullable()->after('publication_year');
            $table->string('country_code', 10)->nullable()->after('language_code');
            $table->string('age_group', 60)->nullable()->after('country_code');
            $table->string('target_audience', 120)->nullable()->after('age_group');
            $table->string('source_provider', 40)->nullable()->after('is_featured');
            $table->string('source_identifier', 120)->nullable()->after('source_provider');
            $table->json('import_metadata')->nullable()->after('source_identifier');

            $table->index(['source_provider', 'source_identifier'], 'books_source_provenance_idx');
        });

        Schema::table('book_editions', function (Blueprint $table): void {
            $table->string('isbn_10', 16)->nullable()->after('isbn');
            $table->unsignedBigInteger('reference_price_vnd')->nullable()->after('compare_at_price_vnd');
            $table->string('price_source', 60)->nullable()->after('reference_price_vnd');
            $table->string('price_verification_status', 30)->default('unverified')->after('price_source');
            $table->timestamp('price_observed_at')->nullable()->after('price_verification_status');
            $table->unsignedInteger('stock_quantity')->default(0)->after('status');

            $table->index('isbn_10', 'book_editions_isbn10_idx');
        });

        Schema::create('book_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id')
                ->constrained('books')
                ->cascadeOnDelete();
            $table->foreignId('book_edition_id')
                ->nullable()
                ->constrained('book_editions')
                ->nullOnDelete();
            $table->string('image_path', 255);
            $table->string('role', 30)->default('gallery');
            $table->string('alt_text', 200)->nullable();
            $table->string('mime_type', 40);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->string('content_hash', 64);
            $table->string('source_provider', 40)->nullable();
            $table->string('source_url', 500)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['book_id', 'content_hash'], 'book_images_book_hash_unique');
            $table->index(['book_id', 'sort_order'], 'book_images_book_sort_idx');
        });
    }

    /**
     * Thu hồi bảng `book_images` và các cột mở rộng theo thứ tự an toàn.
     */
    public function down(): void
    {
        Schema::dropIfExists('book_images');

        Schema::table('book_editions', function (Blueprint $table): void {
            $table->dropIndex('book_editions_isbn10_idx');
            $table->dropColumn([
                'isbn_10',
                'reference_price_vnd',
                'price_source',
                'price_verification_status',
                'price_observed_at',
                'stock_quantity',
            ]);
        });

        Schema::table('books', function (Blueprint $table): void {
            $table->dropIndex('books_source_provenance_idx');
            $table->dropColumn([
                'original_title',
                'translators',
                'publication_date',
                'country_code',
                'age_group',
                'target_audience',
                'source_provider',
                'source_identifier',
                'import_metadata',
            ]);
        });
    }
};
