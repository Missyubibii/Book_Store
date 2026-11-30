<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Đơn đặt mua hàng nhập về Kho trung tâm Book_Store (`purchase_orders`).
 *
 * Quy tắc bất biến:
 * - Địa điểm nhận hàng (`warehouse_branch_id`) bắt buộc là Kho trung tâm (`BranchType::CentralWarehouse`).
 * - Xác nhận từ nhà cung cấp (`supplier_confirmed`) tuyệt đối KHÔNG tăng tồn kho vật lý;
 *   chỉ khi lập Phiếu nhập kho (`GoodsReceipt`) mới tạo lô tồn kho FIFO (`InventoryLot`).
 */
class PurchaseOrder extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => PurchaseOrderStatus::Draft->value,
        'currency' => 'VND',
        'subtotal_vnd' => 0,
        'total_amount_vnd' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'po_code',
        'supplier_id',
        'warehouse_branch_id',
        'status',
        'currency',
        'subtotal_vnd',
        'total_amount_vnd',
        'expected_delivery_date',
        'created_by',
        'submitted_by',
        'submitted_at',
        'supplier_confirmed_by',
        'supplier_confirmed_at',
        'supplier_note',
        'received_at',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatus::class,
            'subtotal_vnd' => 'integer',
            'total_amount_vnd' => 'integer',
            'expected_delivery_date' => 'date',
            'submitted_at' => 'datetime',
            'supplier_confirmed_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Nhà cung cấp thực hiện đơn đặt mua.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Kho trung tâm tiếp nhận hàng nhập.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function warehouseBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'warehouse_branch_id');
    }

    /**
     * Người lập đơn mua hàng.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Người gửi đơn cho nhà cung cấp.
     *
     * @return BelongsTo<User, $this>
     */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Đại diện nhà cung cấp đã xác nhận đơn.
     *
     * @return BelongsTo<User, $this>
     */
    public function supplierConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_confirmed_by');
    }

    /**
     * Người hủy đơn mua hàng (nếu có).
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Danh sách dòng sản phẩm trong đơn đặt mua.
     *
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * Danh sách phiếu nhập kho đã ghi nhận cho đơn đặt mua này.
     *
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * Danh sách lô tồn kho FIFO được tạo từ đơn đặt mua này.
     *
     * @return HasMany<InventoryLot, $this>
     */
    public function inventoryLots(): HasMany
    {
        return $this->hasMany(InventoryLot::class);
    }

    /**
     * Định dạng tổng giá trị đơn đặt mua theo chuẩn VNĐ.
     */
    public function formattedTotal(): string
    {
        return Formatters::formatVnd((int) $this->total_amount_vnd);
    }
}
