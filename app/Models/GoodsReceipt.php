<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Phiếu nhập kho từ Đơn đặt mua hàng (`goods_receipts`).
 *
 * Mỗi phiếu nhập kho hợp lệ phát sinh các Lô tồn kho FIFO (`inventory_lots`)
 * tại Kho trung tâm và hỗ trợ khóa chống trùng lặp `idempotency_key`.
 */
class GoodsReceipt extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'total_quantity_received' => 0,
        'total_cost_vnd' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'receipt_code',
        'purchase_order_id',
        'supplier_id',
        'warehouse_branch_id',
        'received_by',
        'received_at',
        'total_quantity_received',
        'total_cost_vnd',
        'idempotency_key',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'total_quantity_received' => 'integer',
            'total_cost_vnd' => 'integer',
        ];
    }

    /**
     * Đơn đặt mua tương ứng.
     *
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Nhà cung cấp giao hàng.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Kho trung tâm tiếp nhận hàng.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function warehouseBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'warehouse_branch_id');
    }

    /**
     * Nhân sự xác nhận nhập kho.
     *
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * Các lô tồn kho FIFO được sinh ra từ phiếu nhập kho này.
     *
     * @return HasMany<InventoryLot, $this>
     */
    public function inventoryLots(): HasMany
    {
        return $this->hasMany(InventoryLot::class);
    }

    /**
     * Định dạng tổng giá vốn nhập kho theo chuẩn VNĐ.
     */
    public function formattedTotalCost(): string
    {
        return Formatters::formatVnd((int) $this->total_cost_vnd);
    }
}
