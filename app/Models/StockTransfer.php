<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StockTransferStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Phiếu điều chuyển tồn kho nội bộ (`stock_transfers`).
 *
 * Quy tắc bất biến Kho trung tâm (Central Warehouse Hub):
 * - Mọi phiếu điều chuyển 1 chặng bắt buộc phải có Kho trung tâm là kho xuất hoặc kho nhận.
 * - Điều chuyển giữa 2 chi nhánh bán lẻ được mô hình hóa thành 2 phiếu liên kết qua `parent_transfer_id`:
 *   Chặng 1 (`Chi nhánh xuất -> Kho trung tâm`) và Chặng 2 (`Kho trung tâm -> Chi nhánh nhận`).
 * - Điều chuyển nội bộ tuyệt đối không tạo doanh thu thương mại và luôn bảo toàn giá vốn/nguồn gốc lô FIFO.
 */
class StockTransfer extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => StockTransferStatus::Draft->value,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'transfer_code',
        'source_branch_id',
        'destination_branch_id',
        'parent_transfer_id',
        'linked_order_id',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
        'dispatched_by',
        'dispatched_at',
        'received_by',
        'received_at',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
        'dispatch_idempotency_key',
        'receive_idempotency_key',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StockTransferStatus::class,
            'approved_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Kho hoặc chi nhánh xuất hàng.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    /**
     * Kho hoặc chi nhánh nhận hàng.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    /**
     * Phiếu chặng trước (khi đây là chặng 2 trong luồng điều chuyển liên chi nhánh qua Kho trung tâm).
     *
     * @return BelongsTo<self, $this>
     */
    public function parentTransfer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_transfer_id');
    }

    /**
     * Các phiếu chặng sau liên kết với phiếu này.
     *
     * @return HasMany<self, $this>
     */
    public function childTransfers(): HasMany
    {
        return $this->hasMany(self::class, 'parent_transfer_id')->orderBy('id');
    }

    /**
     * Đơn hàng khách hàng được gom hàng liên kết với phiếu điều chuyển (nếu có).
     *
     * @return BelongsTo<Order, $this>
     */
    public function linkedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'linked_order_id');
    }

    /**
     * Danh sách dòng phiên bản sách in cần điều chuyển.
     *
     * @return HasMany<StockTransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class)->orderBy('id');
    }

    /**
     * Danh sách phân bổ lô FIFO thực tế khi xuất kho điều chuyển.
     *
     * @return HasMany<StockTransferLotAllocation, $this>
     */
    public function lotAllocations(): HasMany
    {
        return $this->hasMany(StockTransferLotAllocation::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
