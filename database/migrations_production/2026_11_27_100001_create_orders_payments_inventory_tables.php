<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Khởi tạo lược đồ cơ sở dữ liệu cho phân hệ Đơn hàng, Thanh toán COD và Biến động Tồn kho.
 *
 * Bao gồm 5 bảng chuẩn hóa:
 * - `orders`: hồ sơ đơn hàng, ảnh chụp người nhận/giao hàng, khóa chống trùng lặp (`idempotency_key`) và dấu mốc tồn kho.
 * - `order_items`: ảnh chụp bất biến sản phẩm, định dạng, đơn giá và thành tiền VNĐ nguyên tại thời điểm đặt hàng.
 * - `order_status_histories`: lịch sử chuyển đổi trạng thái đơn hàng có thể truy vết đầy đủ.
 * - `payments`: bản ghi giao dịch thanh toán (ưu tiên COD, mở rộng phương thức qua `PaymentMethod`).
 * - `inventory_movements`: sổ cái biến động tồn kho sách in theo từng đơn hàng hoặc điều chỉnh quản trị.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('order_code', 32)->unique();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 30)->default('pending_confirmation');
            $table->string('fulfillment_method', 30)->default('standard_delivery');
            $table->string('payment_method', 30)->default('cod');
            $table->string('payment_status', 30)->default('unpaid');
            $table->string('currency', 10)->default('VND');
            $table->unsignedBigInteger('subtotal_vnd')->default(0);
            $table->unsignedBigInteger('discount_vnd')->default(0);
            $table->unsignedBigInteger('shipping_fee_vnd')->default(0);
            $table->unsignedBigInteger('grand_total_vnd')->default(0);
            $table->string('recipient_name', 120);
            $table->string('recipient_phone', 30);
            $table->string('recipient_email', 255)->nullable();
            $table->string('shipping_address', 500)->nullable();
            $table->foreignId('pickup_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('pickup_branch_name_snapshot', 150)->nullable();
            $table->string('delivery_note', 500)->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('stock_deducted_at')->nullable();
            $table->timestamp('stock_restored_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at'], 'orders_user_created_idx');
            $table->index(['status', 'created_at'], 'orders_status_created_idx');
            $table->index(['payment_status', 'created_at'], 'orders_payment_status_created_idx');
            $table->index(['placed_at'], 'orders_placed_at_idx');
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('book_id')->nullable()->constrained('books')->nullOnDelete();
            $table->foreignId('book_edition_id')->nullable()->constrained('book_editions')->nullOnDelete();
            $table->string('book_title_snapshot', 255);
            $table->string('edition_label_snapshot', 150);
            $table->string('format_snapshot', 30);
            $table->string('sku_snapshot', 100)->nullable();
            $table->string('isbn_snapshot', 40)->nullable();
            $table->string('cover_path_snapshot', 255)->nullable();
            $table->unsignedBigInteger('unit_price_vnd');
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('discount_vnd')->default(0);
            $table->unsignedBigInteger('line_total_vnd');
            $table->timestamps();

            $table->index(['order_id'], 'order_items_order_idx');
            $table->index(['book_edition_id'], 'order_items_edition_idx');
        });

        Schema::create('order_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_type', 30)->default('system');
            $table->string('note', 500)->nullable();
            $table->timestamp('occurred_at');

            $table->index(['order_id', 'occurred_at'], 'order_status_histories_order_time_idx');
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->string('payment_code', 32)->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('method', 30)->default('cod');
            $table->string('status', 30)->default('unpaid');
            $table->string('currency', 10)->default('VND');
            $table->unsignedBigInteger('expected_amount_vnd');
            $table->unsignedBigInteger('paid_amount_vnd')->default(0);
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->string('provider_name', 60)->nullable();
            $table->string('provider_transaction_ref', 120)->nullable();
            $table->string('collection_reference', 120)->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['order_id', 'created_at'], 'payments_order_created_idx');
            $table->index(['status', 'method'], 'payments_status_method_idx');
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('movement_type', 40);
            $table->integer('quantity_delta');
            $table->unsignedInteger('stock_before');
            $table->unsignedInteger('stock_after');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamp('occurred_at');

            $table->index(['book_edition_id', 'occurred_at'], 'inventory_movements_edition_time_idx');
            $table->index(['order_id', 'movement_type'], 'inventory_movements_order_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('order_status_histories');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
