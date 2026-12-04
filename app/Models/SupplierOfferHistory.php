<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lịch sử báo giá bất biến theo thời gian của Nhà cung cấp (`supplier_offer_histories`).
 *
 * Quy tắc bất biến:
 * - Bản ghi chỉ ghi nối tiếp (append-only) mỗi khi báo giá được tạo mới hoặc cập nhật.
 * - Phân biệt rạch ròi nguồn ghi nhận:
 *   + `supplier_confirmed`: do tài khoản đại diện nhà cung cấp tự xác nhận qua Cổng đối tác.
 *   + `staff_recorded`: do nhân sự thu mua Book_Store ghi nhận trong khu vực quản trị.
 * - Tuyệt đối KHÔNG ghi đè giá vốn lô FIFO lịch sử hoặc đơn giá của các PO đã lập.
 */
class SupplierOfferHistory extends Model
{
    public const SOURCE_SUPPLIER_CONFIRMED = 'supplier_confirmed';

    public const SOURCE_STAFF_RECORDED = 'staff_recorded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_offer_id',
        'supplier_id',
        'book_edition_id',
        'unit_cost_vnd',
        'declared_stock_quantity',
        'lead_time_days',
        'source_type',
        'recorded_by',
        'effective_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_cost_vnd' => 'integer',
            'declared_stock_quantity' => 'integer',
            'lead_time_days' => 'integer',
            'effective_at' => 'datetime',
        ];
    }

    /**
     * Báo giá hiện hành tương ứng (có thể null nếu báo giá gốc bị xóa).
     *
     * @return BelongsTo<SupplierOffer, $this>
     */
    public function supplierOffer(): BelongsTo
    {
        return $this->belongsTo(SupplierOffer::class);
    }

    /**
     * Nhà cung cấp phát hành báo giá.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Phiên bản sách in được báo giá.
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * Tài khoản đã ghi nhận hoặc xác nhận mức giá này.
     *
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Nhãn tiếng Việt phân biệt rõ nguồn báo giá.
     */
    public function sourceLabel(): string
    {
        return match ($this->source_type) {
            self::SOURCE_SUPPLIER_CONFIRMED => 'Nhà cung cấp xác nhận',
            default => 'Nhân sự thu mua ghi nhận',
        };
    }

    /**
     * Định dạng đơn giá nhập lịch sử theo chuẩn tiền tệ VNĐ.
     */
    public function formattedUnitCost(): string
    {
        return Formatters::formatVnd((int) $this->unit_cost_vnd);
    }
}
