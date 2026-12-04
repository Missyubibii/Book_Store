<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tạo bảng `supplier_offer_histories` lưu lịch sử báo giá theo thời gian của từng nhà cung cấp và phiên bản sách.
     * Phân biệt rõ báo giá do nhà cung cấp xác nhận (`supplier_confirmed`) với báo giá nhân sự thu mua ghi nhận (`staff_recorded`).
     */
    public function up(): void
    {
        if (Schema::hasTable('supplier_offer_histories')) {
            return;
        }

        Schema::create('supplier_offer_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_offer_id')->nullable()->constrained('supplier_offers')->nullOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('book_edition_id')->constrained('book_editions')->cascadeOnDelete();
            $table->unsignedBigInteger('unit_cost_vnd');
            $table->unsignedInteger('declared_stock_quantity')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->string('source_type', 40)->default('staff_recorded');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_at')->useCurrent();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['book_edition_id', 'effective_at'], 'soh_edition_effective_idx');
            $table->index(['supplier_id', 'book_edition_id', 'effective_at'], 'soh_supplier_edition_effective_idx');
        });
    }

    /**
     * Xóa bảng `supplier_offer_histories` khi rollback migration.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_offer_histories');
    }
};
