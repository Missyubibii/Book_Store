<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Khởi tạo lược đồ cơ sở dữ liệu cho phân hệ Bộ sưu tập sách thông minh (Book Collections).
 *
 * Bao gồm 3 bảng chuẩn hóa:
 * - `book_collections`: hồ sơ bộ sưu tập (thủ công, theo quy tắc, đề xuất AI), vị trí hiển thị và trạng thái phát hành.
 * - `book_collection_items`: sách thành viên trong bộ sưu tập kèm thứ tự, trạng thái ghim (`is_pinned`) và loại trừ (`is_excluded`).
 * - `book_collection_proposals`: đề xuất cập nhật / tuyển chọn chờ quản trị viên rà soát và phê duyệt trước khi áp dụng.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_collections', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 200);
            $table->string('slug', 220)->unique();
            $table->text('description')->nullable();
            $table->string('type', 30)->default('manual');
            $table->string('status', 30)->default('draft');
            $table->string('placement', 30)->default('homepage');
            $table->unsignedInteger('display_priority')->default(100);
            $table->unsignedSmallInteger('max_items')->default(8);
            $table->json('rule_config')->nullable();
            $table->string('refresh_policy', 30)->default('manual_review');
            $table->string('generation_status', 30)->nullable();
            $table->string('generation_source', 30)->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'placement', 'display_priority'], 'book_collections_public_lookup_idx');
            $table->index(['type', 'status'], 'book_collections_type_status_idx');
        });

        Schema::create('book_collection_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_collection_id')->constrained('book_collections')->cascadeOnDelete();
            $table->foreignId('book_id')->constrained('books')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_pinned')->default(false);
            $table->boolean('is_excluded')->default(false);
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 30)->default('manual');
            $table->string('rationale', 500)->nullable();
            $table->timestamps();

            $table->unique(['book_collection_id', 'book_id'], 'book_collection_items_unique_pair');
            $table->index(
                ['book_collection_id', 'is_excluded', 'is_pinned', 'sort_order'],
                'book_collection_items_ordering_idx'
            );
        });

        Schema::create('book_collection_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_collection_id')->constrained('book_collections')->cascadeOnDelete();
            $table->string('status', 30)->default('pending');
            $table->string('source', 30)->default('rule_engine');
            $table->string('proposed_title', 200)->nullable();
            $table->string('proposed_description', 2000)->nullable();
            $table->string('proposed_theme', 200)->nullable();
            $table->json('proposed_book_ids');
            $table->json('proposed_items_meta')->nullable();
            $table->string('ai_model', 100)->nullable();
            $table->text('rationale')->nullable();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->index(['book_collection_id', 'status'], 'book_collection_proposals_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_collection_proposals');
        Schema::dropIfExists('book_collection_items');
        Schema::dropIfExists('book_collections');
    }
};
