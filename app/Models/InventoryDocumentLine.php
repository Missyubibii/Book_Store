<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chi tiết từng dòng phiên bản sách in trong một chứng từ kho đặc biệt.
 */
class InventoryDocumentLine extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'inventory_document_id',
        'book_edition_id',
        'quantity',
        'recorded_physical_quantity',
        'recorded_reserved_quantity',
        'cost_mode',
        'unit_cost_vnd',
        'cost_note',
        'inventory_movement_id',
        'inventory_lot_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'inventory_document_id' => 'integer',
            'book_edition_id' => 'integer',
            'quantity' => 'integer',
            'recorded_physical_quantity' => 'integer',
            'recorded_reserved_quantity' => 'integer',
            'unit_cost_vnd' => 'integer',
            'inventory_movement_id' => 'integer',
            'inventory_lot_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<InventoryDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(InventoryDocument::class, 'inventory_document_id');
    }

    /**
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class, 'book_edition_id');
    }

    /**
     * @return BelongsTo<InventoryMovement, $this>
     */
    public function inventoryMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'inventory_movement_id');
    }

    /**
     * @return BelongsTo<InventoryLot, $this>
     */
    public function inventoryLot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'inventory_lot_id');
    }
}
