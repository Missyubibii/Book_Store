<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupplierStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Nhà cung cấp sách cho Book_Store (bảng `suppliers`).
 *
 * Quy tắc bất biến:
 * - Nhà cung cấp tách biệt hoàn toàn khỏi Nhà xuất bản (`publishers`) và Chi nhánh (`branches`).
 * - Số lượng khai báo tại nhà cung cấp (`supplier_offers.declared_available_qty`) không bao giờ
 *   được tính là tồn kho thuộc sở hữu của Book_Store.
 */
class Supplier extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => SupplierStatus::Active->value,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'status',
        'contact_name',
        'contact_email',
        'contact_phone',
        'tax_code',
        'address',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SupplierStatus::class,
        ];
    }

    /**
     * Danh sách liên kết tài khoản người dùng đại diện nhà cung cấp.
     *
     * @return HasMany<SupplierUser, $this>
     */
    public function supplierUsers(): HasMany
    {
        return $this->hasMany(SupplierUser::class);
    }

    /**
     * Danh sách tài khoản `User` được liên kết với nhà cung cấp này.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'supplier_users')
            ->withPivot(['role_label', 'is_active', 'assigned_by', 'assigned_at'])
            ->withTimestamps();
    }

    /**
     * Danh sách báo giá và số lượng khai báo của nhà cung cấp.
     *
     * @return HasMany<SupplierOffer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(SupplierOffer::class);
    }

    /**
     * Danh sách đơn đặt mua hàng (PO) gửi cho nhà cung cấp.
     *
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    /**
     * Danh sách phiếu nhập kho từ nhà cung cấp này.
     *
     * @return HasMany<GoodsReceipt, $this>
     */
    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    /**
     * Danh sách lô tồn kho FIFO có nguồn gốc từ nhà cung cấp này.
     *
     * @return HasMany<InventoryLot, $this>
     */
    public function inventoryLots(): HasMany
    {
        return $this->hasMany(InventoryLot::class);
    }

    /**
     * Kiểm tra nhà cung cấp đang ở trạng thái hoạt động hay không.
     */
    public function isActive(): bool
    {
        return $this->status === SupplierStatus::Active;
    }
}
