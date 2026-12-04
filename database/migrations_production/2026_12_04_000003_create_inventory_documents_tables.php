<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tạo bảng `inventory_documents` và `inventory_document_lines` cho quy trình chứng từ kho đặc biệt
     * có kiểm soát phê duyệt hai cấp (Maker-Checker) và ghi sổ kho đúng một lần (Exactly-Once Posting).
     */
    public function up(): void
    {
        if (! Schema::hasTable('inventory_documents')) {
            Schema::create('inventory_documents', function (Blueprint $table): void {
                $table->id();
                $table->string('document_code', 40)->unique();
                $table->string('document_type', 40); // exceptional_receipt | exceptional_issue | inventory_count
                $table->string('operation_subtype', 50); // opening_balance | gift | damaged | internal_use | count_adjustment
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('status', 30)->default('draft'); // draft | pending_approval | approved | posted | rejected | cancelled
                $table->string('origin_or_recipient', 180)->nullable();
                $table->string('reference_code', 100);
                $table->date('reference_date')->nullable();
                $table->string('reason', 255);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
                $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->string('posting_idempotency_key', 64)->nullable()->unique();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();

                $table->index(['branch_id', 'status'], 'inv_docs_branch_status_idx');
                $table->index(['document_type', 'status'], 'inv_docs_type_status_idx');
            });
        }

        if (! Schema::hasTable('inventory_document_lines')) {
            Schema::create('inventory_document_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('inventory_document_id')->constrained('inventory_documents')->cascadeOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->unsignedInteger('quantity')->default(0); // Số lượng nhập/xuất hoặc số lượng kiểm kê thực tế
                $table->unsignedInteger('recorded_physical_quantity')->nullable(); // Ảnh chụp tồn thực tế lúc lập phiếu kiểm kê
                $table->unsignedInteger('recorded_reserved_quantity')->nullable(); // Ảnh chụp giữ chỗ lúc lập phiếu kiểm kê
                $table->string('cost_mode', 20)->default('unknown'); // known | unknown
                $table->unsignedBigInteger('unit_cost_vnd')->nullable();
                $table->string('cost_note', 255)->nullable();
                $table->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
                $table->foreignId('inventory_lot_id')->nullable()->constrained('inventory_lots')->nullOnDelete();
                $table->timestamps();

                $table->unique(['inventory_document_id', 'book_edition_id'], 'inv_doc_lines_doc_edition_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_document_lines');
        Schema::dropIfExists('inventory_documents');
    }
};
