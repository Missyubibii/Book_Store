<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Báo giá và số lượng sẵn có do Nhà cung cấp khai báo (`supplier_offers`).
 *
 * Quy tắc bất biến:
 * - `declared_available_qty` chỉ là tồn kho khai báo của nhà cung cấp, KHÔNG thay đổi `book_editions.stock_quantity`.
 * - `quoted_unit_cost_vnd` là giá nhập nguyên VNĐ, KHÔNG bao giờ tự động ghi đè `book_editions.price_vnd`.
 */
class SupplierOffer extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'declared_available_qty' => 0,
        'is_active' => true,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'book_edition_id',
        'supplier_sku',
        'quoted_unit_cost_vnd',
        'declared_available_qty',
        'lead_time_days',
        'is_active',
        'notes',
        'last_quoted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quoted_unit_cost_vnd' => 'integer',
            'declared_available_qty' => 'integer',
            'lead_time_days' => 'integer',
            'is_active' => 'boolean',
            'last_quoted_at' => 'datetime',
        ];
    }

    /**
     * Nhà cung cấp gửi báo giá.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Phiên bản sách tương ứng trong danh mục Book_Store.
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * Định dạng đơn giá nhập báo giá theo chuẩn tiền tệ VNĐ.
     */
    public function formattedQuotedCost(): string
    {
        return Formatters::formatVnd((int) $this->quoted_unit_cost_vnd);
    }
}
