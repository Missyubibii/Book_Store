<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Mã hành động kiểm toán chuẩn hóa toàn hệ thống (cột `audit_logs.action`).
 *
 * Bao gồm quản trị nhân sự, phân quyền, chi nhánh, danh mục sách, bộ sưu tập,
 * đơn hàng thương mại điện tử, thanh toán COD và điều chỉnh tồn kho.
 */
enum AuditAction: string
{
    case StaffCreated = 'staff_created';
    case StaffLinked = 'staff_linked';
    case TempPasswordIssued = 'temp_password_issued';
    case ForcedPasswordChanged = 'forced_password_changed';
    case StaffActivationProposed = 'staff_activation_proposed';
    case StaffActivationApproved = 'staff_activation_approved';
    case StaffActivationRejected = 'staff_activation_rejected';
    case StaffSuspended = 'staff_suspended';
    case StaffReactivated = 'staff_reactivated';
    case RoleAssigned = 'role_assigned';
    case RoleRevoked = 'role_revoked';
    case BranchAssigned = 'branch_assigned';
    case BranchRemoved = 'branch_removed';
    case AccountSuspended = 'account_suspended';
    case AccountReactivated = 'account_reactivated';
    case SuperAdminBootstrapped = 'super_admin_bootstrapped';
    case BranchCreated = 'branch_created';
    case BranchUpdated = 'branch_updated';
    case BookCreated = 'book_created';
    case BookUpdated = 'book_updated';
    case BookStatusChanged = 'book_status_changed';
    case BookDeleted = 'book_deleted';
    case BookEditionCreated = 'book_edition_created';
    case BookEditionUpdated = 'book_edition_updated';
    case BookEditionDeleted = 'book_edition_deleted';
    case BookMediaUpdated = 'book_media_updated';
    case CatalogTaxonomyChanged = 'catalog_taxonomy_changed';
    case CollectionCreated = 'collection_created';
    case CollectionUpdated = 'collection_updated';
    case CollectionStatusChanged = 'collection_status_changed';
    case CollectionDeleted = 'collection_deleted';
    case CollectionItemsUpdated = 'collection_items_updated';
    case CollectionProposalGenerated = 'collection_proposal_generated';
    case CollectionProposalReviewed = 'collection_proposal_reviewed';
    case OrderCreated = 'order_created';
    case OrderConfirmed = 'order_confirmed';
    case OrderStatusChanged = 'order_status_changed';
    case OrderCancelled = 'order_cancelled';
    case PaymentConfirmed = 'payment_confirmed';
    case PaymentStatusChanged = 'payment_status_changed';
    case InventoryAdjusted = 'inventory_adjusted';
    case SupplierCreated = 'supplier_created';
    case SupplierUpdated = 'supplier_updated';
    case SupplierOfferUpdated = 'supplier_offer_updated';
    case PurchaseOrderCreated = 'purchase_order_created';
    case PurchaseOrderConfirmed = 'purchase_order_confirmed';
    case GoodsReceived = 'goods_received';
    case StockTransferCreated = 'stock_transfer_created';
    case StockTransferDispatched = 'stock_transfer_dispatched';
    case StockTransferReceived = 'stock_transfer_received';
    case StockTransferCancelled = 'stock_transfer_cancelled';
    case InvoiceIssued = 'invoice_issued';
    case InvoiceCancelled = 'invoice_cancelled';
    case ShipmentDispatched = 'shipment_dispatched';
    case ShipmentDelivered = 'shipment_delivered';
    case ReturnReceived = 'return_received';
    case CodReconciled = 'cod_reconciled';

    /**
     * Danh sách giá trị chuỗi hợp lệ lưu trong cơ sở dữ liệu.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Nhãn hiển thị tiếng Việt chuẩn hóa.
     */
    public function label(): string
    {
        return __('enums.audit_action.'.$this->value);
    }
}
