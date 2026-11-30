<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Khởi tạo lược đồ cơ sở dữ liệu cho thương mại sách in vật lý, nhà cung cấp,
 * thu mua, lô tồn kho FIFO theo địa điểm, điều chuyển qua Kho trung tâm,
 * hóa đơn thương mại nội bộ, vận đơn và hoàn trả hàng.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('suppliers')) {
            Schema::create('suppliers', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('name', 180);
                $table->string('status', 20)->default('active');
                $table->string('contact_name', 120)->nullable();
                $table->string('contact_email', 255)->nullable();
                $table->string('contact_phone', 30)->nullable();
                $table->string('tax_code', 40)->nullable();
                $table->string('address', 500)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['status', 'name'], 'suppliers_status_name_idx');
            });
        }

        if (! Schema::hasTable('supplier_users')) {
            Schema::create('supplier_users', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role_label', 60)->default('representative');
                $table->boolean('is_active')->default(true);
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamps();

                $table->unique(['supplier_id', 'user_id'], 'supplier_users_supplier_user_uniq');
                $table->index(['user_id', 'is_active'], 'supplier_users_user_active_idx');
            });
        }

        if (! Schema::hasTable('supplier_offers')) {
            Schema::create('supplier_offers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->cascadeOnDelete();
                $table->string('supplier_sku', 100)->nullable();
                $table->unsignedBigInteger('quoted_unit_cost_vnd');
                $table->unsignedInteger('declared_available_qty')->default(0);
                $table->unsignedSmallInteger('lead_time_days')->nullable();
                $table->boolean('is_active')->default(true);
                $table->string('notes', 500)->nullable();
                $table->timestamp('last_quoted_at')->nullable();
                $table->timestamps();

                $table->unique(['supplier_id', 'book_edition_id'], 'supplier_offers_supplier_edition_uniq');
                $table->index(['book_edition_id', 'is_active'], 'supplier_offers_edition_active_idx');
            });
        }

        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table): void {
                $table->id();
                $table->string('po_code', 32)->unique();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->foreignId('warehouse_branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('status', 30)->default('draft');
                $table->string('currency', 10)->default('VND');
                $table->unsignedBigInteger('subtotal_vnd')->default(0);
                $table->unsignedBigInteger('total_amount_vnd')->default(0);
                $table->date('expected_delivery_date')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('supplier_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('supplier_confirmed_at')->nullable();
                $table->string('supplier_note', 500)->nullable();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->string('notes', 1000)->nullable();
                $table->timestamps();

                $table->index(['supplier_id', 'status'], 'purchase_orders_supplier_status_idx');
                $table->index(['warehouse_branch_id', 'status'], 'purchase_orders_warehouse_status_idx');
                $table->index(['status', 'created_at'], 'purchase_orders_status_created_idx');
            });
        }

        if (! Schema::hasTable('purchase_order_items')) {
            Schema::create('purchase_order_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->string('book_title_snapshot', 255);
                $table->string('edition_label_snapshot', 150);
                $table->string('sku_snapshot', 100)->nullable();
                $table->unsignedInteger('ordered_quantity');
                $table->unsignedInteger('received_quantity')->default(0);
                $table->unsignedBigInteger('unit_cost_vnd');
                $table->unsignedBigInteger('line_total_vnd');
                $table->timestamps();

                $table->index(['purchase_order_id', 'book_edition_id'], 'po_items_po_edition_idx');
            });
        }

        if (! Schema::hasTable('goods_receipts')) {
            Schema::create('goods_receipts', function (Blueprint $table): void {
                $table->id();
                $table->string('receipt_code', 32)->unique();
                $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                $table->foreignId('warehouse_branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('received_at');
                $table->unsignedInteger('total_quantity_received')->default(0);
                $table->unsignedBigInteger('total_cost_vnd')->default(0);
                $table->string('idempotency_key', 64)->nullable()->unique();
                $table->string('notes', 1000)->nullable();
                $table->timestamps();

                $table->index(['purchase_order_id', 'received_at'], 'goods_receipts_po_received_idx');
            });
        }

        if (! Schema::hasTable('inventory_lots')) {
            Schema::create('inventory_lots', function (Blueprint $table): void {
                $table->id();
                $table->string('lot_code', 40)->unique();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('origin_type', 40)->default('procurement');
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
                $table->foreignId('goods_receipt_id')->nullable()->constrained('goods_receipts')->nullOnDelete();
                $table->foreignId('source_lot_id')->nullable()->constrained('inventory_lots')->nullOnDelete();
                $table->unsignedBigInteger('unit_cost_vnd')->nullable();
                $table->unsignedInteger('original_quantity');
                $table->unsignedInteger('remaining_quantity');
                $table->unsignedInteger('reserved_quantity')->default(0);
                $table->timestamp('acquired_at');
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->index(['book_edition_id', 'branch_id', 'acquired_at', 'id'], 'inventory_lots_fifo_idx');
                $table->index(['branch_id', 'remaining_quantity'], 'inventory_lots_branch_remaining_idx');
                $table->index(['origin_type', 'branch_id'], 'inventory_lots_origin_branch_idx');
            });
        }

        if (! Schema::hasTable('stock_transfers')) {
            Schema::create('stock_transfers', function (Blueprint $table): void {
                $table->id();
                $table->string('transfer_code', 32)->unique();
                $table->foreignId('source_branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('destination_branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('parent_transfer_id')->nullable()->constrained('stock_transfers')->nullOnDelete();
                $table->foreignId('linked_order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->string('status', 30)->default('draft');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('dispatched_at')->nullable();
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->string('dispatch_idempotency_key', 64)->nullable()->unique();
                $table->string('receive_idempotency_key', 64)->nullable()->unique();
                $table->string('notes', 1000)->nullable();
                $table->timestamps();

                $table->index(['source_branch_id', 'status'], 'stock_transfers_source_status_idx');
                $table->index(['destination_branch_id', 'status'], 'stock_transfers_dest_status_idx');
                $table->index(['parent_transfer_id'], 'stock_transfers_parent_idx');
                $table->index(['linked_order_id'], 'stock_transfers_linked_order_idx');
            });
        }

        if (! Schema::hasTable('stock_transfer_items')) {
            Schema::create('stock_transfer_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->unsignedInteger('requested_quantity');
                $table->unsignedInteger('dispatched_quantity')->default(0);
                $table->unsignedInteger('received_quantity')->default(0);
                $table->timestamps();

                $table->index(['stock_transfer_id', 'book_edition_id'], 'stock_transfer_items_transfer_edition_idx');
            });
        }

        if (! Schema::hasTable('stock_transfer_lot_allocations')) {
            Schema::create('stock_transfer_lot_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
                $table->foreignId('stock_transfer_item_id')->constrained('stock_transfer_items')->cascadeOnDelete();
                $table->foreignId('source_lot_id')->constrained('inventory_lots')->restrictOnDelete();
                $table->foreignId('destination_lot_id')->nullable()->constrained('inventory_lots')->nullOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                $table->unsignedInteger('quantity');
                $table->unsignedInteger('received_quantity')->default(0);
                $table->unsignedBigInteger('unit_cost_vnd')->nullable();
                $table->timestamp('acquired_at');
                $table->timestamps();

                $table->index(['stock_transfer_id', 'source_lot_id'], 'stla_transfer_source_lot_idx');
            });
        }

        if (! Schema::hasTable('order_item_lot_allocations')) {
            Schema::create('order_item_lot_allocations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
                $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
                $table->foreignId('book_edition_id')->constrained('book_editions')->restrictOnDelete();
                $table->foreignId('inventory_lot_id')->constrained('inventory_lots')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->unsignedInteger('quantity');
                $table->unsignedInteger('restored_quantity')->default(0);
                $table->unsignedBigInteger('unit_cost_vnd')->nullable();
                $table->unsignedBigInteger('total_cost_vnd')->nullable();
                $table->timestamp('allocated_at');
                $table->timestamps();

                $table->index(['order_id', 'order_item_id'], 'oila_order_item_idx');
                $table->index(['inventory_lot_id'], 'oila_lot_idx');
            });
        }

        if (! Schema::hasTable('invoices')) {
            Schema::create('invoices', function (Blueprint $table): void {
                $table->id();
                $table->string('invoice_number', 32)->unique();
                $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
                $table->string('status', 20)->default('issued');
                $table->boolean('is_internal_commercial_receipt')->default(true);
                $table->string('currency', 10)->default('VND');
                $table->unsignedBigInteger('subtotal_vnd')->default(0);
                $table->unsignedBigInteger('discount_vnd')->default(0);
                $table->unsignedBigInteger('shipping_fee_vnd')->default(0);
                $table->unsignedBigInteger('grand_total_vnd')->default(0);
                $table->string('customer_name_snapshot', 120);
                $table->string('customer_phone_snapshot', 30);
                $table->string('customer_email_snapshot', 255)->nullable();
                $table->string('billing_address_snapshot', 500)->nullable();
                $table->json('items_snapshot');
                $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at');
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 500)->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->index(['order_id', 'status'], 'invoices_order_status_idx');
            });
        }

        if (! Schema::hasTable('shipments')) {
            Schema::create('shipments', function (Blueprint $table): void {
                $table->id();
                $table->string('shipment_code', 32)->unique();
                $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('status', 30)->default('preparing');
                $table->string('carrier_name', 120)->nullable();
                $table->string('tracking_number', 120)->nullable();
                $table->string('recipient_name_snapshot', 120);
                $table->string('recipient_phone_snapshot', 30);
                $table->string('shipping_address_snapshot', 500)->nullable();
                $table->unsignedBigInteger('cod_amount_vnd')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->string('failure_reason', 500)->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->index(['order_id', 'status'], 'shipments_order_status_idx');
                $table->index(['status', 'created_at'], 'shipments_status_created_idx');
            });
        }

        if (! Schema::hasTable('order_returns')) {
            Schema::create('order_returns', function (Blueprint $table): void {
                $table->id();
                $table->string('return_code', 32)->unique();
                $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
                $table->foreignId('shipment_id')->nullable()->constrained('shipments')->nullOnDelete();
                $table->foreignId('receiving_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->string('status', 20)->default('received');
                $table->unsignedInteger('sellable_quantity')->default(0);
                $table->unsignedInteger('damaged_quantity')->default(0);
                $table->string('reason', 500);
                $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('received_at');
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->index(['order_id', 'status'], 'order_returns_order_status_idx');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table): void {
                if (! Schema::hasColumn('orders', 'fulfillment_branch_id')) {
                    $table->foreignId('fulfillment_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                }
                if (! Schema::hasColumn('orders', 'consolidation_status')) {
                    $table->string('consolidation_status', 30)->nullable();
                }
                if (! Schema::hasColumn('orders', 'cogs_vnd')) {
                    $table->unsignedBigInteger('cogs_vnd')->nullable();
                }
                if (! Schema::hasColumn('orders', 'has_unknown_cost')) {
                    $table->boolean('has_unknown_cost')->default(false);
                }
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                if (! Schema::hasColumn('payments', 'reconciliation_status')) {
                    $table->string('reconciliation_status', 20)->default('pending');
                }
                if (! Schema::hasColumn('payments', 'reconciled_by')) {
                    $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('payments', 'reconciled_at')) {
                    $table->timestamp('reconciled_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('inventory_movements')) {
            Schema::table('inventory_movements', function (Blueprint $table): void {
                if (! Schema::hasColumn('inventory_movements', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                }
                if (! Schema::hasColumn('inventory_movements', 'inventory_lot_id')) {
                    $table->foreignId('inventory_lot_id')->nullable()->constrained('inventory_lots')->nullOnDelete();
                }
                if (! Schema::hasColumn('inventory_movements', 'reference_type')) {
                    $table->string('reference_type', 60)->nullable();
                }
                if (! Schema::hasColumn('inventory_movements', 'reference_id')) {
                    $table->unsignedBigInteger('reference_id')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_movements')) {
            Schema::table('inventory_movements', function (Blueprint $table): void {
                if (Schema::hasColumn('inventory_movements', 'inventory_lot_id')) {
                    $table->dropConstrainedForeignId('inventory_lot_id');
                }
                if (Schema::hasColumn('inventory_movements', 'branch_id')) {
                    $table->dropConstrainedForeignId('branch_id');
                }
                if (Schema::hasColumn('inventory_movements', 'reference_type')) {
                    $table->dropColumn('reference_type');
                }
                if (Schema::hasColumn('inventory_movements', 'reference_id')) {
                    $table->dropColumn('reference_id');
                }
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table): void {
                if (Schema::hasColumn('payments', 'reconciled_by')) {
                    $table->dropConstrainedForeignId('reconciled_by');
                }
                if (Schema::hasColumn('payments', 'reconciled_at')) {
                    $table->dropColumn('reconciled_at');
                }
                if (Schema::hasColumn('payments', 'reconciliation_status')) {
                    $table->dropColumn('reconciliation_status');
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table): void {
                if (Schema::hasColumn('orders', 'fulfillment_branch_id')) {
                    $table->dropConstrainedForeignId('fulfillment_branch_id');
                }
                if (Schema::hasColumn('orders', 'consolidation_status')) {
                    $table->dropColumn('consolidation_status');
                }
                if (Schema::hasColumn('orders', 'cogs_vnd')) {
                    $table->dropColumn('cogs_vnd');
                }
                if (Schema::hasColumn('orders', 'has_unknown_cost')) {
                    $table->dropColumn('has_unknown_cost');
                }
            });
        }

        Schema::dropIfExists('order_returns');
        Schema::dropIfExists('shipments');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('order_item_lot_allocations');
        Schema::dropIfExists('stock_transfer_lot_allocations');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('inventory_lots');
        Schema::dropIfExists('goods_receipts');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('supplier_offers');
        Schema::dropIfExists('supplier_users');
        Schema::dropIfExists('suppliers');
    }
};
