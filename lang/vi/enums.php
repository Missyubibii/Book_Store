<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Nhãn hiển thị tiếng Việt cho các Enum nghiệp vụ chuẩn hóa
    |--------------------------------------------------------------------------
    */

    'account_status' => [
        'active' => 'Đang hoạt động',
        'suspended' => 'Đã bị khóa',
    ],

    'staff_access_status' => [
        'not_applicable' => 'Khách hàng (không áp dụng)',
        'pending' => 'Chờ kích hoạt quyền nhân viên',
        'active' => 'Đang hoạt động (nhân viên)',
        'inactive' => 'Đã vô hiệu hóa quyền nhân viên',
    ],

    'login_event_type' => [
        'register_success' => 'Đăng ký thành công',
        'login_success' => 'Đăng nhập thành công',
        'login_failed' => 'Đăng nhập thất bại',
        'account_locked' => 'Tài khoản bị khóa khi đăng nhập',
        'logout' => 'Đăng xuất',
        'session_revoked' => 'Thu hồi phiên làm việc',
    ],

    'branch_type' => [
        'central_warehouse' => 'Kho trung tâm',
        'retail_branch' => 'Chi nhánh bán lẻ',
    ],

    'branch_status' => [
        'active' => 'Đang hoạt động',
        'inactive' => 'Ngừng hoạt động',
    ],

    'role_scope' => [
        'global' => 'Toàn hệ thống',
        'branch' => 'Theo chi nhánh',
    ],

    'branch_assignment_status' => [
        'active' => 'Đang phân công',
        'inactive' => 'Ngừng phân công',
    ],

    'staff_approval_status' => [
        'pending' => 'Chờ phê duyệt',
        'approved' => 'Đã phê duyệt',
        'rejected' => 'Đã từ chối',
        'cancelled' => 'Đã hủy',
    ],

    'audit_action' => [
        'staff_created' => 'Tạo hồ sơ nhân viên',
        'staff_linked' => 'Liên kết tài khoản thành nhân viên',
        'temp_password_issued' => 'Cấp mật khẩu tạm thời',
        'forced_password_changed' => 'Đổi mật khẩu bắt buộc lần đầu',
        'staff_activation_proposed' => 'Đề xuất kích hoạt nhân viên',
        'staff_activation_approved' => 'Phê duyệt kích hoạt nhân viên',
        'staff_activation_rejected' => 'Từ chối kích hoạt nhân viên',
        'staff_suspended' => 'Tạm đình chỉ quyền nhân viên',
        'staff_reactivated' => 'Khôi phục quyền nhân viên',
        'role_assigned' => 'Gán vai trò',
        'role_revoked' => 'Thu hồi vai trò',
        'branch_assigned' => 'Phân công chi nhánh',
        'branch_removed' => 'Gỡ phân công chi nhánh',
        'account_suspended' => 'Khóa tài khoản người dùng',
        'account_reactivated' => 'Mở khóa tài khoản người dùng',
        'super_admin_bootstrapped' => 'Khởi tạo Super Admin hệ thống',
        'branch_created' => 'Tạo chi nhánh mới',
        'branch_updated' => 'Cập nhật thông tin chi nhánh',
        'book_created' => 'Tạo tác phẩm sách mới',
        'book_updated' => 'Cập nhật thông tin tác phẩm sách',
        'book_status_changed' => 'Thay đổi trạng thái phát hành sách',
        'book_deleted' => 'Xóa tác phẩm sách',
        'book_edition_created' => 'Thêm phiên bản sách',
        'book_edition_updated' => 'Cập nhật phiên bản & giá bán sách',
        'book_edition_deleted' => 'Xóa phiên bản sách',
        'book_media_updated' => 'Cập nhật hình ảnh sản phẩm sách',
        'catalog_taxonomy_changed' => 'Cập nhật danh mục phân loại sách',
        'collection_created' => 'Tạo bộ sưu tập sách',
        'collection_updated' => 'Cập nhật bộ sưu tập sách',
        'collection_status_changed' => 'Thay đổi trạng thái bộ sưu tập sách',
        'collection_deleted' => 'Xóa bộ sưu tập sách',
        'collection_items_updated' => 'Cập nhật danh sách sách trong bộ sưu tập',
        'collection_proposal_generated' => 'Tạo đề xuất bộ sưu tập sách',
        'collection_proposal_reviewed' => 'Phê duyệt / từ chối đề xuất bộ sưu tập sách',
        'order_created' => 'Tạo đơn hàng mới',
        'order_confirmed' => 'Xác nhận đơn hàng',
        'order_status_changed' => 'Cập nhật trạng thái đơn hàng',
        'order_cancelled' => 'Hủy đơn hàng',
        'payment_confirmed' => 'Xác nhận thu tiền thanh toán COD',
        'payment_status_changed' => 'Cập nhật trạng thái thanh toán',
        'inventory_adjusted' => 'Điều chỉnh tồn kho sách in',
        'supplier_created' => 'Tạo hồ sơ nhà cung cấp mới',
        'supplier_updated' => 'Cập nhật hồ sơ nhà cung cấp',
        'supplier_offer_updated' => 'Cập nhật báo giá & tồn khai báo nhà cung cấp',
        'purchase_order_created' => 'Tạo đơn đặt mua hàng (PO)',
        'purchase_order_confirmed' => 'Nhà cung cấp xác nhận đơn đặt mua',
        'goods_received' => 'Nhập kho theo đơn đặt mua (tạo lô FIFO)',
        'stock_transfer_created' => 'Tạo phiếu điều chuyển tồn kho nội bộ',
        'stock_transfer_dispatched' => 'Xuất kho điều chuyển nội bộ',
        'stock_transfer_received' => 'Nhận hàng điều chuyển nội bộ vào kho đích',
        'stock_transfer_cancelled' => 'Hủy phiếu điều chuyển tồn kho nội bộ',
        'invoice_issued' => 'Phát hành hóa đơn thương mại nội bộ',
        'invoice_cancelled' => 'Hủy hóa đơn thương mại nội bộ',
        'shipment_dispatched' => 'Bàn giao vận đơn cho đơn vị vận chuyển',
        'shipment_delivered' => 'Xác nhận vận đơn đã giao thành công',
        'return_received' => 'Tiếp nhận hàng hoàn trả về kho',
        'cod_reconciled' => 'Đối soát giao dịch thu hộ COD',
    ],

    'book_status' => [
        'draft' => 'Bản nháp',
        'published' => 'Đang phát hành',
        'archived' => 'Ngừng kinh doanh',
    ],

    'book_format' => [
        'printed' => 'Sách in',
        'ebook' => 'eBook',
    ],

    'edition_status' => [
        'active' => 'Đang bán',
        'inactive' => 'Tạm ngừng',
    ],

    'collection_type' => [
        'manual' => 'Thủ công',
        'rule_based' => 'Theo quy tắc',
        'ai_proposed' => 'Đề xuất bằng AI',
    ],

    'collection_status' => [
        'draft' => 'Bản nháp',
        'pending_review' => 'Chờ phê duyệt',
        'published' => 'Đang hiển thị',
        'hidden' => 'Đang ẩn',
        'archived' => 'Đã lưu trữ',
    ],

    'collection_placement' => [
        'homepage' => 'Trang chủ',
        'catalog' => 'Danh mục sách',
        'book_detail' => 'Trang chi tiết sách',
        'author_publisher' => 'Trang tác giả / NXB',
        'all' => 'Tất cả vị trí',
    ],

    'collection_proposal_status' => [
        'pending' => 'Chờ phê duyệt',
        'approved' => 'Đã phê duyệt',
        'rejected' => 'Đã từ chối',
    ],

    'order_status' => [
        'pending_confirmation' => 'Chờ xác nhận',
        'confirmed' => 'Đã xác nhận',
        'processing' => 'Đang chuẩn bị hàng',
        'shipping' => 'Đang giao hàng',
        'delivered' => 'Đã giao hàng',
        'completed' => 'Hoàn tất',
        'cancelled' => 'Đã hủy',
        'delivery_failed' => 'Giao hàng thất bại',
    ],

    'payment_method' => [
        'cod' => 'Thanh toán khi nhận hàng (COD)',
    ],

    'payment_status' => [
        'unpaid' => 'Chưa thanh toán',
        'paid' => 'Đã thanh toán',
        'failed' => 'Thanh toán thất bại',
        'cancelled' => 'Đã hủy',
        'refunded' => 'Đã hoàn tiền',
    ],

    'fulfillment_method' => [
        'standard_delivery' => 'Giao hàng tận nơi',
        'branch_pickup' => 'Nhận tại chi nhánh Book_Store',
    ],

    'inventory_movement_type' => [
        'order_deduction' => 'Trừ kho khi đặt hàng',
        'order_cancellation_restore' => 'Hoàn kho khi hủy đơn',
        'manual_receipt' => 'Nhập kho thủ công',
        'manual_issue' => 'Xuất kho thủ công',
        'manual_adjustment' => 'Điều chỉnh tồn kho thủ công',
    ],

    'supplier_status' => [
        'active' => 'Đang hợp tác',
        'inactive' => 'Tạm ngừng hợp tác',
    ],

    'purchase_order_status' => [
        'draft' => 'Bản nháp',
        'submitted' => 'Đã gửi nhà cung cấp',
        'supplier_confirmed' => 'Nhà cung cấp đã xác nhận',
        'partially_received' => 'Đã nhận một phần',
        'received' => 'Đã nhận đủ hàng',
        'cancelled' => 'Đã hủy',
    ],

    'inventory_lot_origin' => [
        'procurement' => 'Nhập từ đơn mua hàng',
        'transfer' => 'Điều chuyển nội bộ',
        'opening_balance_unallocated' => 'Tồn đầu kỳ chưa phân bổ kho',
        'manual_receipt' => 'Nhập kho thủ công',
        'return_restock' => 'Nhập hoàn trả hàng bán',
    ],

    'stock_transfer_status' => [
        'draft' => 'Bản nháp',
        'approved' => 'Đã duyệt',
        'in_transit' => 'Đang vận chuyển',
        'received' => 'Đã nhận đủ',
        'cancelled' => 'Đã hủy',
    ],

    'invoice_status' => [
        'issued' => 'Đã phát hành',
        'cancelled' => 'Đã hủy',
        'corrected' => 'Đã điều chỉnh',
    ],

    'shipment_status' => [
        'preparing' => 'Đang chuẩn bị vận đơn',
        'dispatched' => 'Đã bàn giao vận chuyển',
        'in_transit' => 'Đang vận chuyển',
        'delivered' => 'Đã giao thành công',
        'delivery_failed' => 'Giao hàng thất bại',
        'return_in_transit' => 'Đang hoàn trả về kho',
        'returned' => 'Đã hoàn về kho',
    ],

    'order_return_status' => [
        'pending' => 'Chờ tiếp nhận hoàn kho',
        'received' => 'Đã tiếp nhận hoàn kho',
        'closed' => 'Đã đóng phiếu hoàn',
    ],

];
