<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryDocumentStatus;
use App\Enums\InventoryDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chứng từ kho đặc biệt có kiểm soát phê duyệt hai cấp (Maker-Checker)
 * và ghi sổ kho đúng một lần (Exactly-Once Posting).
 */
class InventoryDocument extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'document_code',
        'document_type',
        'operation_subtype',
        'branch_id',
        'status',
        'origin_or_recipient',
        'reference_code',
        'reference_date',
        'reason',
        'notes',
        'created_by',
        'submitted_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'posted_by',
        'posted_at',
        'posting_idempotency_key',
        'cancelled_by',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type' => InventoryDocumentType::class,
            'status' => InventoryDocumentStatus::class,
            'branch_id' => 'integer',
            'reference_date' => 'date',
            'created_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'rejected_by' => 'integer',
            'rejected_at' => 'datetime',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<InventoryDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(InventoryDocumentLine::class, 'inventory_document_id');
    }

    /**
     * Toàn bộ dòng sổ cái biến động kho (gồm từng lô FIFO bị tiêu thụ) phát sinh khi ghi sổ chứng từ này.
     */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'reference_id')
            ->where(static function ($query): void {
                $query->where('reference_type', 'like', 'issue_%')
                    ->orWhere('reference_type', 'like', 'supplementary_%')
                    ->orWhere('reference_type', 'like', 'count_adjustment_%');
            });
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
    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function subtypeLabel(): string
    {
        $subtypes = $this->document_type instanceof InventoryDocumentType
            ? $this->document_type->allowedSubtypes()
            : [];

        return $subtypes[$this->operation_subtype] ?? $this->operation_subtype;
    }
}
