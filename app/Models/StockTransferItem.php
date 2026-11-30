<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dòng sản phẩm trong Phiếu điều chuyển tồn kho nội bộ (`stock_transfer_items`).
 */
class StockTransferItem extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'dispatched_quantity' => 0,
        'received_quantity' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'stock_transfer_id',
        'book_edition_id',
        'requested_quantity',
        'dispatched_quantity',
        'received_quantity',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_quantity' => 'integer',
            'dispatched_quantity' => 'integer',
            'received_quantity' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StockTransfer, $this>
     */
    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    /**
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * @return HasMany<StockTransferLotAllocation, $this>
     */
    public function lotAllocations(): HasMany
    {
        return $this->hasMany(StockTransferLotAllocation::class)->orderBy('id');
    }
}
