<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryLotOrigin;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Lô tồn kho FIFO theo địa điểm (`inventory_lots`).
 *
 * Quy tắc bất biến:
 * - Thứ tự xuất kho FIFO tất định theo `(acquired_at ASC, id ASC)`.
 * - `branch_id = null` biểu thị tồn đầu kỳ chưa phân bổ kho (`opening_balance_unallocated`),
 *   không được tính là hàng sẵn tại chi nhánh nhận tại quầy.
 * - `unit_cost_vnd = null` biểu thị lô chưa xác định giá vốn (ví dụ tồn đầu kỳ trước khi áp dụng FIFO).
 */
class InventoryLot extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'origin_type' => InventoryLotOrigin::Procurement->value,
        'reserved_quantity' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'lot_code',
        'book_edition_id',
        'branch_id',
        'origin_type',
        'supplier_id',
        'purchase_order_id',
        'goods_receipt_id',
        'source_lot_id',
        'unit_cost_vnd',
        'original_quantity',
        'remaining_quantity',
        'reserved_quantity',
        'acquired_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'origin_type' => InventoryLotOrigin::class,
            'unit_cost_vnd' => 'integer',
            'original_quantity' => 'integer',
            'remaining_quantity' => 'integer',
            'reserved_quantity' => 'integer',
            'acquired_at' => 'datetime',
        ];
    }

    /**
     * Phiên bản sách in thuộc lô này.
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * Kho trung tâm hoặc chi nhánh đang giữ lô hàng (`null` nếu chưa phân bổ).
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Nhà cung cấp gốc của lô hàng (nếu có).
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Đơn đặt mua gốc sinh ra lô hàng (nếu có).
     *
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Phiếu nhập kho gốc sinh ra lô hàng (nếu có).
     *
     * @return BelongsTo<GoodsReceipt, $this>
     */
    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    /**
     * Lô nguồn trong trường hợp lô được tách ra từ điều chuyển nội bộ hoặc hoàn trả.
     *
     * @return BelongsTo<self, $this>
     */
    public function sourceLot(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_lot_id');
    }

    /**
     * Các lô con được tách ra từ lô này.
     *
     * @return HasMany<self, $this>
     */
    public function derivedLots(): HasMany
    {
        return $this->hasMany(self::class, 'source_lot_id');
    }

    /**
     * Số lượng khả dụng hiện tại có thể xuất kho từ lô (`max(0, remaining_quantity - reserved_quantity)`).
     */
    public function availableQuantity(): int
    {
        return max(0, (int) $this->remaining_quantity - (int) $this->reserved_quantity);
    }

    /**
     * Định dạng đơn giá vốn của lô theo chuẩn VNĐ (hoặc thông báo chưa xác định giá vốn).
     */
    public function formattedUnitCost(): string
    {
        if ($this->unit_cost_vnd === null) {
            return 'Chưa xác định giá vốn';
        }

        return Formatters::formatVnd((int) $this->unit_cost_vnd);
    }
}
