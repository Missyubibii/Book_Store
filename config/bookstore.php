<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Xác thực email Demo cục bộ (Chỉ dành cho môi trường local)
    |--------------------------------------------------------------------------
    | Tắt hoàn toàn theo mặc định. Chỉ kích hoạt khi APP_ENV=local và biến
    | BOOKSTORE_DEMO_EMAIL_VERIFICATION=true được cấu hình tường minh.
    */
    'demo_email_verification' => env('APP_ENV') === 'local'
        && filter_var(env('BOOKSTORE_DEMO_EMAIL_VERIFICATION', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Cờ kích hoạt Công cụ Phát triển (Developer-Only Tools)
    |--------------------------------------------------------------------------
    | Mặc định TẮT (false). Công cụ phát triển (tạo cấu trúc danh mục AI,
    | thu thập & nhập sách hàng loạt, xem manifest thô) chỉ được mở khi ĐỒNG THỜI
    | APP_ENV=local VÀ BOOKSTORE_DEV_TOOLS_ENABLED=true (xem DeveloperToolsGate).
    */
    'dev_tools_enabled' => filter_var(env('BOOKSTORE_DEV_TOOLS_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Cấu hình Nguồn Dữ liệu Sách & Tìm kiếm Hình ảnh (Dev Bulk Importer)
    |--------------------------------------------------------------------------
    | Không giả định khóa API đã tồn tại; hệ thống tự động nhận diện nguồn khả dụng.
    */
    'google_books_api_key' => env('GOOGLE_BOOKS_API_KEY'),
    'google_cse_api_key' => env('GOOGLE_CSE_API_KEY'),
    'google_cse_cx' => env('GOOGLE_CSE_CX'),
    'brave_search_api_key' => env('BRAVE_SEARCH_API_KEY'),
    'python_binary' => env('BOOKSTORE_PYTHON_BIN', 'python'),

    /*
    |--------------------------------------------------------------------------
    | Cấu hình Đặt hàng, Vận chuyển & Phương thức Thanh toán (Checkout)
    |--------------------------------------------------------------------------
    | Mọi mức phí đều sử dụng số nguyên VNĐ. Miễn phí vận chuyển khi nhận tại
    | chi nhánh, đơn hàng chỉ gồm eBook, hoặc tạm tính đạt ngưỡng miễn phí.
    */
    'checkout' => [
        'standard_shipping_fee_vnd' => (int) env('BOOKSTORE_STANDARD_SHIPPING_FEE_VND', 30000),
        'free_shipping_threshold_vnd' => (int) env('BOOKSTORE_FREE_SHIPPING_THRESHOLD_VND', 300000),
        'enabled_payment_methods' => ['cod'],
    ],
];
