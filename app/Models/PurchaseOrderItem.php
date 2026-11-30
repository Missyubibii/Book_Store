<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dòng chi tiết sản phẩm của Đơn đặt mua hàng (`purchase_order_items`).
 *
 * Lưu ảnh chụp bất biến tên sách, nhãn phiên bản, SKU và đơn giá nhập nguyên VNĐ.
 */
class PurchaseOrderItem extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'received_quantity' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'purchase_order_id',
        'book_edition_id',
        'book_title_snapshot',
        'edition_label_snapshot',
        'sku_snapshot',
        'ordered_quantity',
        'received_quantity',
        'unit_cost_vnd',
        'line_total_vnd',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ordered_quantity' => 'integer',
            'received_quantity' => 'integer',
            'unit_cost_vnd' => 'integer',
            'line_total_vnd' => 'integer',
        ];
    }

    /**
     * Đơn đặt mua chứa dòng sản phẩm này.
     *
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * Phiên bản sách in được đặt mua.
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * Số lượng còn lại chưa nhập kho cho dòng sản phẩm này.
     */
    public function remainingQuantity(): int
    {
        return max(0, (int) $this->ordered_quantity - (int) $this->received_quantity);
    }

    /**
     * Định dạng đơn giá nhập nguyên VNĐ.
     */
    public function formattedUnitCost(): string
    {
        return Formatters::formatVnd((int) $this->unit_cost_vnd);
    }

    /**
     * Định dạng thành tiền dòng nguyên VNĐ.
     */
    public function formattedLineTotal(): string
    {
        return Formatters::formatVnd((int) $this->line_total_vnd);
    }
}
