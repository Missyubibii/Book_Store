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

];
