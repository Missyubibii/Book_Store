<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Vòng đời kiểm soát của chứng từ kho đặc biệt:
 * Phiếu nháp -> Chờ phê duyệt -> Đã phê duyệt -> Đã ghi sổ kho (hoặc Từ chối / Đã hủy).
 */
enum InventoryDocumentStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Posted = 'posted';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Phiếu nháp',
            self::PendingApproval => 'Chờ phê duyệt',
            self::Approved => 'Đã phê duyệt',
            self::Posted => 'Đã ghi sổ kho',
            self::Rejected => 'Từ chối',
            self::Cancelled => 'Đã hủy',
        };
    }

    public function badgeVariant(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::PendingApproval => 'warning',
            self::Approved => 'info',
            self::Posted => 'success',
            self::Rejected => 'danger',
            self::Cancelled => 'neutral',
        };
    }
}
