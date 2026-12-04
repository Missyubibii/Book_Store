<?php

use App\Http\Controllers\Admin\AccountManagementController;
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BookCollectionController;
use App\Http\Controllers\Admin\BookController;
use App\Http\Controllers\Admin\BranchController;
use App\Http\Controllers\Admin\CatalogImportController;
use App\Http\Controllers\Admin\CatalogStructureController;
use App\Http\Controllers\Admin\CatalogTaxonomyController;
use App\Http\Controllers\Admin\CentralWarehouseController;
use App\Http\Controllers\Admin\CommercialReportController;
use App\Http\Controllers\Admin\DeveloperToolsController;
use App\Http\Controllers\Admin\GlobalSearchController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\InventoryDocumentController;
use App\Http\Controllers\Admin\InvoiceController as AdminInvoiceController;
use App\Http\Controllers\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\PurchaseOrderController;
use App\Http\Controllers\Admin\ShipmentController as AdminShipmentController;
use App\Http\Controllers\Admin\StaffApprovalController;
use App\Http\Controllers\Admin\StaffController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\WarehouseTransferController;
use App\Http\Controllers\Auth\AccountSecurityController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Staff\MandatoryPasswordChangeController;
use App\Http\Controllers\Staff\StaffGoogleOnboardingController;
use App\Http\Controllers\Storefront\AuthorDiscoveryController;
use App\Http\Controllers\Storefront\BookCatalogController;
use App\Http\Controllers\Storefront\BookMediaController;
use App\Http\Controllers\Storefront\CheckoutController;
use App\Http\Controllers\Storefront\CollectionDiscoveryController;
use App\Http\Controllers\Storefront\CustomerInvoiceController;
use App\Http\Controllers\Storefront\CustomerOrderController;
use App\Http\Controllers\Storefront\HomeController;
use App\Http\Controllers\Storefront\PublisherDiscoveryController;
use App\Http\Controllers\Storefront\ShoppingCartController;
use App\Http\Controllers\Storefront\WishlistController;
use App\Http\Controllers\Supplier\SupplierPortalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes - Book_Store E-commerce & Store Management
|--------------------------------------------------------------------------
*/

// Trang chủ công khai hiệu sách (Storefront Public Entry Point -> HomeController)
Route::get('/', HomeController::class)->name('home');

// Danh mục sách công khai, Chi tiết tác phẩm & Tệp đọc thử/ảnh sản phẩm di động
Route::get('/sach', [BookCatalogController::class, 'index'])->name('storefront.books.index');
Route::get('/sach/{book:slug}', [BookCatalogController::class, 'show'])->name('storefront.books.show');
Route::get('/tac-gia/{author:slug}', [AuthorDiscoveryController::class, 'show'])->name('storefront.authors.show');
Route::get('/nha-xuat-ban/{publisher:slug}', [PublisherDiscoveryController::class, 'show'])->name('storefront.publishers.show');
Route::get('/bo-suu-tap/{slug}', [CollectionDiscoveryController::class, 'show'])->name('storefront.collections.show');
Route::get('/sach/{book:slug}/doc-thu/{edition}', [BookMediaController::class, 'preview'])
    ->whereNumber('edition')
    ->name('storefront.books.preview');
Route::get('/phuong-tien-sach/{book}/bia', [BookMediaController::class, 'cover'])
    ->whereNumber('book')
    ->name('storefront.books.cover');
Route::get('/phuong-tien-sach/{book}/anh/{image}', [BookMediaController::class, 'image'])
    ->whereNumber(['book', 'image'])
    ->name('storefront.books.image');

// Giỏ hàng Phiên làm việc (Session-Based Shopping Cart — Module 3)
Route::get('/gio-hang', [ShoppingCartController::class, 'index'])->name('storefront.cart.index');
Route::post('/gio-hang/them', [ShoppingCartController::class, 'store'])->name('storefront.cart.store');
Route::patch('/gio-hang/cap-nhat/{edition}', [ShoppingCartController::class, 'update'])
    ->whereNumber('edition')
    ->name('storefront.cart.update');
Route::delete('/gio-hang/xoa/{edition}', [ShoppingCartController::class, 'destroy'])
    ->whereNumber('edition')
    ->name('storefront.cart.destroy');
Route::delete('/gio-hang/lam-trong', [ShoppingCartController::class, 'clear'])
    ->name('storefront.cart.clear');

/*
|--------------------------------------------------------------------------
| Tuyến đường Xác thực Khách (Guest Authentication Routes)
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    // Đăng ký tài khoản
    Route::get('/dang-ky', [RegisterController::class, 'create'])->name('register');
    Route::post('/dang-ky', [RegisterController::class, 'store']);

    // Đăng nhập
    Route::get('/dang-nhap', [LoginController::class, 'create'])->name('login');
    Route::post('/dang-nhap', [LoginController::class, 'store']);
});

/*
|--------------------------------------------------------------------------
| Tuyến đường Google OAuth (Dành cho cả Khách đăng nhập & Người dùng liên kết)
|--------------------------------------------------------------------------
*/
Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');

/*
|--------------------------------------------------------------------------
| Tuyến đường Yêu cầu Đăng nhập (Authenticated Routes)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'account.active'])->group(function () {
    // Đăng xuất
    Route::post('/dang-xuat', [LogoutController::class, 'destroy'])->name('logout');

    // Xác thực địa chỉ email (không áp dụng 'verified' để tài khoản chưa xác thực có thể thao tác)
    Route::get('/xac-thuc-email', [EmailVerificationController::class, 'notice'])
        ->name('verification.notice');

    Route::get('/xac-thuc-email/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('/xac-thuc-email/gui-lai', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::post('/xac-thuc-email/demo', [EmailVerificationController::class, 'verifyDemo'])
        ->middleware('throttle:6,1')
        ->name('verification.demo');

    // Cài đặt bảo mật & Phương thức đăng nhập người dùng (Stage 01B.6)
    Route::get('/tai-khoan/bao-mat', [AccountSecurityController::class, 'show'])
        ->name('account.security');

    Route::post('/tai-khoan/lien-ket-google', [AccountSecurityController::class, 'linkGoogle'])
        ->name('account.google.link');

    Route::post('/tai-khoan/huy-lien-ket-google', [AccountSecurityController::class, 'unlinkGoogle'])
        ->name('account.google.unlink');

    // Tủ sách Yêu thích của độc giả (Wishlist / Favorites — Module 3)
    Route::get('/yeu-thich', [WishlistController::class, 'index'])
        ->name('storefront.wishlist.index');
    Route::post('/yeu-thich/{book}', [WishlistController::class, 'store'])
        ->whereNumber('book')
        ->name('storefront.wishlist.store');
    Route::delete('/yeu-thich/{book}', [WishlistController::class, 'destroy'])
        ->whereNumber('book')
        ->name('storefront.wishlist.destroy');

    // Đặt hàng (Checkout COD) & Lịch sử đơn hàng của khách hàng
    Route::get('/thanh-toan', [CheckoutController::class, 'index'])
        ->name('storefront.checkout.index');
    Route::post('/thanh-toan', [CheckoutController::class, 'store'])
        ->name('storefront.checkout.store');
    Route::get('/thanh-toan/xac-nhan/{orderCode}', [CheckoutController::class, 'confirmation'])
        ->name('storefront.checkout.confirmation');

    Route::get('/don-hang', [CustomerOrderController::class, 'index'])
        ->name('storefront.orders.index');
    Route::get('/don-hang/{orderCode}', [CustomerOrderController::class, 'show'])
        ->name('storefront.orders.show');
    Route::post('/don-hang/{orderCode}/huy', [CustomerOrderController::class, 'cancel'])
        ->name('storefront.orders.cancel');

    // Hóa đơn thương mại nội bộ của khách hàng (bảo vệ bởi InvoicePolicy::view)
    Route::get('/hoa-don/{invoiceNumber}', [CustomerInvoiceController::class, 'show'])
        ->name('storefront.invoices.show');

    // Cổng Nhà cung cấp (cách ly dữ liệu nghiêm ngặt theo `supplier_users` và ngữ cảnh nhà cung cấp đang chọn)
    Route::prefix('nha-cung-cap')
        ->name('supplier.portal.')
        ->group(function () {
            Route::get('/', [SupplierPortalController::class, 'index'])
                ->name('index');
            Route::post('/chuyen-nha-cung-cap', [SupplierPortalController::class, 'switchSupplier'])
                ->name('switch-supplier');
            Route::get('/don-dat-mua', [SupplierPortalController::class, 'purchaseOrders'])
                ->name('purchase-orders');
            Route::get('/don-dat-mua/{purchaseOrder}', [SupplierPortalController::class, 'showPurchaseOrder'])
                ->whereNumber('purchaseOrder')
                ->name('purchase-orders.show');
            Route::get('/bao-gia', [SupplierPortalController::class, 'offers'])
                ->name('offers');
            Route::post('/bao-gia', [SupplierPortalController::class, 'updateOffer'])
                ->name('offers.update');
            Route::post('/don-nhap-hang/{purchaseOrder}/xac-nhan', [SupplierPortalController::class, 'confirmPurchaseOrder'])
                ->whereNumber('purchaseOrder')
                ->name('purchase-orders.confirm');
            Route::get('/lich-su-giao-dich', [SupplierPortalController::class, 'transactions'])
                ->name('transactions');
            Route::get('/ho-so', [SupplierPortalController::class, 'profile'])
                ->name('profile');
        });
});

// Liên kết tài khoản Google Doanh nghiệp có chữ ký số bảo mật cho nhân sự (Corporate Google Onboarding)
Route::get('/nhan-su/onboarding/google/{user}', [StaffGoogleOnboardingController::class, 'claim'])
    ->whereNumber('user')
    ->name('staff.onboarding.google.claim');

/*
|--------------------------------------------------------------------------
| Tuyến đường Đổi Mật Khẩu Onboarding Nhân sự (Tách biệt khỏi `staff.active`)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'account.active', 'staff.onboarding'])
    ->prefix('nhan-su')
    ->name('staff.onboarding.')
    ->group(function () {
        Route::get('/doi-mat-khau-bat-buoc', [MandatoryPasswordChangeController::class, 'edit'])
            ->name('password.edit');

        Route::post('/doi-mat-khau-bat-buoc', [MandatoryPasswordChangeController::class, 'update'])
            ->middleware('throttle:6,1')
            ->name('password.update');
    });

/*
|--------------------------------------------------------------------------
| Điểm vào Quản trị Hệ thống Tối giản (Protected Admin Entry Point)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'account.active', 'staff.active', 'super_admin.effective'])
    ->group(function () {
        Route::get('/quan-tri', AdminDashboardController::class)
            ->name('admin.dashboard');
    });

/*
|--------------------------------------------------------------------------
| Quản trị Chi nhánh Bán lẻ & Kho Trung tâm Bất biến (Stage 01B.4)
|--------------------------------------------------------------------------
| Bảo vệ bởi `auth`, `account.active`, `staff.active` kết hợp `BranchPolicy` (`branches.*`).
*/
Route::middleware(['auth', 'account.active', 'staff.active'])
    ->prefix('quan-tri')
    ->name('admin.')
    ->group(function () {
        Route::get('/chi-nhanh', [BranchController::class, 'index'])
            ->name('branches.index');

        Route::get('/chi-nhanh/tao-moi', [BranchController::class, 'create'])
            ->name('branches.create');

        Route::post('/chi-nhanh', [BranchController::class, 'store'])
            ->name('branches.store');

        Route::get('/chi-nhanh/{branch}', [BranchController::class, 'show'])
            ->whereNumber('branch')
            ->name('branches.show');

        Route::get('/chi-nhanh/{branch}/nhat-ky-hoat-dong', [BranchController::class, 'auditLogs'])
            ->whereNumber('branch')
            ->name('branches.audit-logs');

        Route::patch('/chi-nhanh/{branch}', [BranchController::class, 'update'])
            ->whereNumber('branch')
            ->name('branches.update');

        Route::patch('/chi-nhanh/{branch}/trang-thai', [BranchController::class, 'updateStatus'])
            ->whereNumber('branch')
            ->name('branches.status.update');

        Route::get('/kho-trung-tam', CentralWarehouseController::class)
            ->name('central-warehouse.show');

        Route::get('/nhan-su', [StaffController::class, 'index'])
            ->name('staff.index');

        Route::get('/nhan-su/tao-moi', [StaffController::class, 'create'])
            ->name('staff.create');

        Route::post('/nhan-su', [StaffController::class, 'store'])
            ->name('staff.store');

        Route::get('/nhan-su/lien-ket', [StaffController::class, 'createLink'])
            ->name('staff.link.create');

        Route::post('/nhan-su/lien-ket', [StaffController::class, 'storeLink'])
            ->name('staff.link.store');

        Route::get('/nhan-su/phe-duyet', [StaffApprovalController::class, 'index'])
            ->name('staff.approvals.index');

        Route::post('/nhan-su/phe-duyet/{proposal}/duyet', [StaffApprovalController::class, 'approve'])
            ->whereNumber('proposal')
            ->name('staff.approvals.approve');

        Route::post('/nhan-su/phe-duyet/{proposal}/tu-choi', [StaffApprovalController::class, 'reject'])
            ->whereNumber('proposal')
            ->name('staff.approvals.reject');

        Route::get('/nhan-su/{staff}', [StaffController::class, 'show'])
            ->whereNumber('staff')
            ->name('staff.show');

        Route::get('/nhan-su/{staff}/nhat-ky-hoat-dong', [StaffController::class, 'auditLogs'])
            ->whereNumber('staff')
            ->name('staff.audit-logs');

        Route::post('/nhan-su/{staff}/phan-cong', [StaffController::class, 'upsertAssignment'])
            ->whereNumber('staff')
            ->name('staff.assignments.upsert');

        Route::delete('/nhan-su/{staff}/phan-cong/{branch}', [StaffController::class, 'deactivateAssignment'])
            ->whereNumber(['staff', 'branch'])
            ->name('staff.assignments.deactivate');

        Route::post('/nhan-su/{staff}/de-xuat-kich-hoat', [StaffController::class, 'submitProposal'])
            ->whereNumber('staff')
            ->name('staff.proposals.store');

        Route::post('/nhan-su/{staff}/kich-hoat-truc-tiep', [StaffController::class, 'activateDirect'])
            ->whereNumber('staff')
            ->name('staff.activate-direct');

        Route::patch('/nhan-su/{staff}/dinh-chi', [StaffController::class, 'suspend'])
            ->whereNumber('staff')
            ->name('staff.suspend');

        Route::patch('/nhan-su/{staff}/khoi-phuc', [StaffController::class, 'reactivate'])
            ->whereNumber('staff')
            ->name('staff.reactivate');

        // Tạo liên kết mời Google Onboarding cho nhân sự
        Route::post('/nhan-su/{staff}/tao-link-google', [StaffGoogleOnboardingController::class, 'generateInviteLink'])
            ->whereNumber('staff')
            ->name('staff.google-invite');

        // Trung tâm Quản trị Tài khoản (Stage 01B.6 - Super Admin only)
        Route::get('/tai-khoan', [AccountManagementController::class, 'index'])
            ->middleware('super_admin.effective')
            ->name('accounts.index');

        Route::get('/tai-khoan/khach-hang/{user}', [AccountManagementController::class, 'showCustomer'])
            ->whereNumber('user')
            ->middleware('super_admin.effective')
            ->name('accounts.customer.show');

        Route::patch('/tai-khoan/khach-hang/{user}/trang-thai', [AccountManagementController::class, 'updateCustomerStatus'])
            ->whereNumber('user')
            ->middleware('super_admin.effective')
            ->name('accounts.customer.status');

        Route::get('/nhat-ky-hoat-dong', [AuditLogController::class, 'index'])
            ->middleware('super_admin.effective')
            ->name('audit-logs.index');

        Route::get('/nhat-ky-hoat-dong/{auditLog}', [AuditLogController::class, 'show'])
            ->whereNumber('auditLog')
            ->middleware('super_admin.effective')
            ->name('audit-logs.show');

        // Quản trị Danh mục sách: Phân loại (Thể loại, Tác giả, NXB) & Tác phẩm / Phiên bản in-eBook
        Route::middleware('super_admin.effective')->group(function () {
            Route::get('/danh-muc-sach', [CatalogTaxonomyController::class, 'index'])
                ->name('catalog.taxonomy.index');

            // Thống kê độ phủ danh mục dành cho vận hành chính thức (Production-safe analytics)
            Route::get('/danh-muc-sach/thong-ke', [CatalogStructureController::class, 'statistics'])
                ->name('catalog.statistics.index');

            // Công cụ phát triển (Developer-Only Routes: trả về HTTP 404 khi ở Production hoặc khi tắt cờ dev_tools_enabled)
            Route::middleware('dev.tools')->group(function () {
                Route::get('/cong-cu-phat-trien', [DeveloperToolsController::class, 'index'])
                    ->name('devtools.index');

                Route::get('/danh-muc-sach/cau-truc', [CatalogStructureController::class, 'index'])
                    ->name('catalog.structure.index');
                Route::post('/danh-muc-sach/cau-truc/tao-de-xuat', [CatalogStructureController::class, 'generate'])
                    ->name('catalog.structure.generate');
                Route::post('/danh-muc-sach/cau-truc/{manifestId}/phe-duyet', [CatalogStructureController::class, 'approve'])
                    ->where('manifestId', '[A-Za-z0-9_\-]+')
                    ->name('catalog.structure.approve');

                Route::get('/danh-muc-sach/nhap-du-lieu', [CatalogImportController::class, 'index'])
                    ->name('catalog.import.index');
                Route::post('/danh-muc-sach/nhap-du-lieu/thu-thap', [CatalogImportController::class, 'collect'])
                    ->name('catalog.import.collect');
                Route::post('/danh-muc-sach/nhap-du-lieu/{manifestId}/phe-duyet', [CatalogImportController::class, 'approve'])
                    ->where('manifestId', '[A-Za-z0-9_\-]+')
                    ->name('catalog.import.approve');
            });

            Route::post('/danh-muc-sach/the-loai', [CatalogTaxonomyController::class, 'storeCategory'])
                ->name('catalog.categories.store');
            Route::patch('/danh-muc-sach/the-loai/{category}', [CatalogTaxonomyController::class, 'updateCategory'])
                ->whereNumber('category')
                ->name('catalog.categories.update');
            Route::delete('/danh-muc-sach/the-loai/{category}', [CatalogTaxonomyController::class, 'destroyCategory'])
                ->whereNumber('category')
                ->name('catalog.categories.destroy');

            Route::post('/danh-muc-sach/tac-gia', [CatalogTaxonomyController::class, 'storeAuthor'])
                ->name('catalog.authors.store');
            Route::patch('/danh-muc-sach/tac-gia/{author}', [CatalogTaxonomyController::class, 'updateAuthor'])
                ->whereNumber('author')
                ->name('catalog.authors.update');
            Route::delete('/danh-muc-sach/tac-gia/{author}', [CatalogTaxonomyController::class, 'destroyAuthor'])
                ->whereNumber('author')
                ->name('catalog.authors.destroy');

            Route::post('/danh-muc-sach/nha-xuat-ban', [CatalogTaxonomyController::class, 'storePublisher'])
                ->name('catalog.publishers.store');
            Route::post('/danh-muc-sach/the-mo-ta', [CatalogTaxonomyController::class, 'storeTag'])
                ->name('catalog.tags.store');
            Route::patch('/danh-muc-sach/nha-xuat-ban/{publisher}', [CatalogTaxonomyController::class, 'updatePublisher'])
                ->whereNumber('publisher')
                ->name('catalog.publishers.update');
            Route::delete('/danh-muc-sach/nha-xuat-ban/{publisher}', [CatalogTaxonomyController::class, 'destroyPublisher'])
                ->whereNumber('publisher')
                ->name('catalog.publishers.destroy');

            Route::get('/sach', [BookController::class, 'index'])
                ->name('books.index');
            Route::post('/sach/phat-hanh-hang-loat', [BookController::class, 'bulkPublish'])
                ->name('books.bulk-publish');
            Route::get('/sach/tao-moi', [BookController::class, 'create'])
                ->name('books.create');
            Route::post('/sach', [BookController::class, 'store'])
                ->name('books.store');
            Route::get('/sach/{book}', [BookController::class, 'show'])
                ->whereNumber('book')
                ->name('books.show');
            Route::get('/sach/{book}/chinh-sua', [BookController::class, 'edit'])
                ->whereNumber('book')
                ->name('books.edit');
            Route::patch('/sach/{book}', [BookController::class, 'update'])
                ->whereNumber('book')
                ->name('books.update');
            Route::delete('/sach/{book}', [BookController::class, 'destroy'])
                ->whereNumber('book')
                ->name('books.destroy');
            Route::patch('/sach/{book}/trang-thai', [BookController::class, 'updateStatus'])
                ->whereNumber('book')
                ->name('books.status.update');

            Route::post('/sach/{book}/hinh-anh', [BookController::class, 'storeImage'])
                ->whereNumber('book')
                ->name('books.images.store');
            Route::patch('/sach/{book}/hinh-anh/{image}/anh-bia', [BookController::class, 'setPrimaryImage'])
                ->whereNumber(['book', 'image'])
                ->name('books.images.primary');
            Route::delete('/sach/{book}/hinh-anh/{image}', [BookController::class, 'destroyImage'])
                ->whereNumber(['book', 'image'])
                ->name('books.images.destroy');

            Route::post('/sach/{book}/phien-ban', [BookController::class, 'storeEdition'])
                ->whereNumber('book')
                ->name('books.editions.store');
            Route::patch('/sach/{book}/phien-ban/{edition}', [BookController::class, 'updateEdition'])
                ->whereNumber(['book', 'edition'])
                ->name('books.editions.update');
            Route::patch('/sach/{book}/phien-ban/{edition}/gia-ban', [BookController::class, 'updateEditionPrice'])
                ->whereNumber(['book', 'edition'])
                ->name('books.editions.price.update');
            Route::delete('/sach/{book}/phien-ban/{edition}', [BookController::class, 'destroyEdition'])
                ->whereNumber(['book', 'edition'])
                ->name('books.editions.destroy');

            // Quản trị Bộ sưu tập Sách thông minh (Thủ công, Theo quy tắc, Đề xuất AI cần phê duyệt)
            Route::get('/bo-suu-tap', [BookCollectionController::class, 'index'])
                ->name('collections.index');
            Route::get('/bo-suu-tap/tao-moi', [BookCollectionController::class, 'create'])
                ->name('collections.create');
            Route::post('/bo-suu-tap', [BookCollectionController::class, 'store'])
                ->name('collections.store');
            Route::get('/bo-suu-tap/{collection}', [BookCollectionController::class, 'show'])
                ->whereNumber('collection')
                ->name('collections.show');
            Route::get('/bo-suu-tap/{collection}/chinh-sua', [BookCollectionController::class, 'edit'])
                ->whereNumber('collection')
                ->name('collections.edit');
            Route::put('/bo-suu-tap/{collection}', [BookCollectionController::class, 'update'])
                ->whereNumber('collection')
                ->name('collections.update');
            Route::delete('/bo-suu-tap/{collection}', [BookCollectionController::class, 'destroy'])
                ->whereNumber('collection')
                ->name('collections.destroy');
            Route::patch('/bo-suu-tap/{collection}/trang-thai', [BookCollectionController::class, 'updateStatus'])
                ->whereNumber('collection')
                ->name('collections.status.update');
            Route::post('/bo-suu-tap/{collection}/sach', [BookCollectionController::class, 'addItem'])
                ->whereNumber('collection')
                ->name('collections.items.store');
            Route::delete('/bo-suu-tap/{collection}/sach/{book}', [BookCollectionController::class, 'removeItem'])
                ->whereNumber(['collection', 'book'])
                ->name('collections.items.destroy');
            Route::post('/bo-suu-tap/{collection}/sach/{book}/ghim', [BookCollectionController::class, 'togglePin'])
                ->whereNumber(['collection', 'book'])
                ->name('collections.items.pin');
            Route::post('/bo-suu-tap/{collection}/sach/{book}/loai-tru', [BookCollectionController::class, 'toggleExclude'])
                ->whereNumber(['collection', 'book'])
                ->name('collections.items.exclude');
            Route::post('/bo-suu-tap/{collection}/sap-xep', [BookCollectionController::class, 'reorderItems'])
                ->whereNumber('collection')
                ->name('collections.items.reorder');
            Route::post('/bo-suu-tap/{collection}/lam-moi', [BookCollectionController::class, 'refresh'])
                ->whereNumber('collection')
                ->name('collections.refresh');
            Route::post('/bo-suu-tap/{collection}/de-xuat-ai', [BookCollectionController::class, 'aiPropose'])
                ->whereNumber('collection')
                ->name('collections.ai-propose');
            Route::post('/bo-suu-tap/{collection}/de-xuat/{proposal}/phe-duyet', [BookCollectionController::class, 'approveProposal'])
                ->whereNumber(['collection', 'proposal'])
                ->name('collections.proposals.approve');
            Route::post('/bo-suu-tap/{collection}/de-xuat/{proposal}/tu-choi', [BookCollectionController::class, 'rejectProposal'])
                ->whereNumber(['collection', 'proposal'])
                ->name('collections.proposals.reject');
        });

        // Quản trị Đơn hàng & Xác nhận thu tiền thanh toán COD (phân quyền theo chi nhánh qua OrderPolicy & AuthorizationService)
        Route::get('/don-hang', [AdminOrderController::class, 'index'])
            ->name('orders.index');
        Route::get('/don-hang/{order}', [AdminOrderController::class, 'show'])
            ->whereNumber('order')
            ->name('orders.show');
        Route::post('/don-hang/{order}/xac-nhan', [AdminOrderController::class, 'confirm'])
            ->whereNumber('order')
            ->name('orders.confirm');
        Route::post('/don-hang/{order}/xu-ly', [AdminOrderController::class, 'process'])
            ->whereNumber('order')
            ->name('orders.process');
        Route::post('/don-hang/{order}/giao-hang', [AdminOrderController::class, 'ship'])
            ->whereNumber('order')
            ->name('orders.ship');
        Route::post('/don-hang/{order}/da-giao', [AdminOrderController::class, 'deliver'])
            ->whereNumber('order')
            ->name('orders.deliver');
        Route::post('/don-hang/{order}/giao-that-bai', [AdminOrderController::class, 'deliveryFailed'])
            ->whereNumber('order')
            ->name('orders.delivery-failed');
        Route::post('/don-hang/{order}/hoan-tat', [AdminOrderController::class, 'complete'])
            ->whereNumber('order')
            ->name('orders.complete');
        Route::post('/don-hang/{order}/huy', [AdminOrderController::class, 'cancel'])
            ->whereNumber('order')
            ->name('orders.cancel');
        Route::post('/don-hang/{order}/xac-nhan-cod', [AdminOrderController::class, 'confirmCod'])
            ->whereNumber('order')
            ->name('orders.confirm-cod');
        Route::post('/don-hang/{order}/doi-soat-cod', [AdminOrderController::class, 'reconcileCod'])
            ->whereNumber('order')
            ->name('orders.reconcile-cod');
        Route::post('/don-hang/{order}/xac-nhan-gom-hang', [AdminOrderController::class, 'markConsolidated'])
            ->whereNumber('order')
            ->name('orders.mark-consolidated');

        // Quản trị Nhà cung cấp (M06 — Super Admin & Quản lý Kho trung tâm qua SupplierPolicy)
        Route::get('/nha-cung-cap', [SupplierController::class, 'index'])
            ->name('suppliers.index');
        Route::get('/nha-cung-cap/tao-moi', [SupplierController::class, 'create'])
            ->name('suppliers.create');
        Route::post('/nha-cung-cap', [SupplierController::class, 'store'])
            ->name('suppliers.store');
        Route::get('/nha-cung-cap/{supplier}', [SupplierController::class, 'show'])
            ->whereNumber('supplier')
            ->name('suppliers.show');
        Route::patch('/nha-cung-cap/{supplier}', [SupplierController::class, 'update'])
            ->whereNumber('supplier')
            ->name('suppliers.update');
        Route::post('/nha-cung-cap/{supplier}/bao-gia', [SupplierController::class, 'upsertOffer'])
            ->whereNumber('supplier')
            ->name('suppliers.offers.upsert');
        Route::post('/nha-cung-cap/{supplier}/lien-ket-tai-khoan', [SupplierController::class, 'linkUser'])
            ->whereNumber('supplier')
            ->name('suppliers.users.link');
        Route::delete('/nha-cung-cap/{supplier}/lien-ket-tai-khoan/{user}', [SupplierController::class, 'unlinkUser'])
            ->whereNumber(['supplier', 'user'])
            ->name('suppliers.users.unlink');

        // Quản trị Đơn đặt mua hàng & Phiếu nhập kho FIFO (M07 — Super Admin & Quản lý Kho trung tâm qua SupplierPolicy)
        Route::get('/nhap-hang', [PurchaseOrderController::class, 'index'])
            ->name('procurement.index');
        Route::get('/nhap-hang/tao-moi', [PurchaseOrderController::class, 'create'])
            ->name('procurement.create');
        Route::get('/nhap-hang/so-sanh-nha-cung-cap', [PurchaseOrderController::class, 'supplierComparison'])
            ->name('procurement.supplier-comparison');
        Route::post('/nhap-hang/nha-cung-cap-nhanh', [PurchaseOrderController::class, 'storeQuickSupplier'])
            ->name('procurement.quick-supplier');
        Route::post('/nhap-hang/ghi-nhan-bao-gia', [PurchaseOrderController::class, 'storeQuickOffer'])
            ->name('procurement.quick-offer');
        Route::post('/nhap-hang', [PurchaseOrderController::class, 'store'])
            ->name('procurement.store');
        Route::get('/nhap-hang/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
            ->whereNumber('purchaseOrder')
            ->name('procurement.show');
        Route::post('/nhap-hang/{purchaseOrder}/gui', [PurchaseOrderController::class, 'submit'])
            ->whereNumber('purchaseOrder')
            ->name('procurement.submit');
        Route::post('/nhap-hang/{purchaseOrder}/nhap-kho', [PurchaseOrderController::class, 'receive'])
            ->whereNumber('purchaseOrder')
            ->name('procurement.receive');
        Route::post('/nhap-hang/{purchaseOrder}/huy', [PurchaseOrderController::class, 'cancel'])
            ->whereNumber('purchaseOrder')
            ->name('procurement.cancel');

        // Quản trị Điều chuyển tồn kho nội bộ qua Kho trung tâm (M08)
        Route::get('/dieu-chuyen', [WarehouseTransferController::class, 'index'])
            ->name('transfers.index');
        Route::get('/dieu-chuyen/tao-moi', [WarehouseTransferController::class, 'create'])
            ->name('transfers.create');
        Route::get('/dieu-chuyen/ton-kho', [WarehouseTransferController::class, 'inventoryGrid'])
            ->name('transfers.inventory-grid');
        Route::post('/dieu-chuyen', [WarehouseTransferController::class, 'store'])
            ->name('transfers.store');
        Route::post('/dieu-chuyen/lien-chi-nhanh', [WarehouseTransferController::class, 'storeBranchToBranch'])
            ->name('transfers.store-branch-to-branch');
        Route::get('/dieu-chuyen/{transfer}', [WarehouseTransferController::class, 'show'])
            ->whereNumber('transfer')
            ->name('transfers.show');
        Route::post('/dieu-chuyen/{transfer}/phe-duyet', [WarehouseTransferController::class, 'approve'])
            ->whereNumber('transfer')
            ->name('transfers.approve');
        Route::post('/dieu-chuyen/{transfer}/xuat-kho', [WarehouseTransferController::class, 'dispatch'])
            ->whereNumber('transfer')
            ->name('transfers.dispatch');
        Route::post('/dieu-chuyen/{transfer}/nhan-hang', [WarehouseTransferController::class, 'receive'])
            ->whereNumber('transfer')
            ->name('transfers.receive');
        Route::post('/dieu-chuyen/{transfer}/huy', [WarehouseTransferController::class, 'cancel'])
            ->whereNumber('transfer')
            ->name('transfers.cancel');

        // Chứng từ kho đặc biệt có kiểm soát phê duyệt (Maker-Checker) & ghi sổ kho
        Route::get('/chung-tu-kho', [InventoryDocumentController::class, 'index'])
            ->name('inventory-documents.index');
        Route::get('/chung-tu-kho/tao-moi', [InventoryDocumentController::class, 'create'])
            ->name('inventory-documents.create');
        Route::post('/chung-tu-kho', [InventoryDocumentController::class, 'store'])
            ->name('inventory-documents.store');
        Route::get('/chung-tu-kho/{document}', [InventoryDocumentController::class, 'show'])
            ->whereNumber('document')
            ->name('inventory-documents.show');
        Route::post('/chung-tu-kho/{document}/gui-duyet', [InventoryDocumentController::class, 'submit'])
            ->whereNumber('document')
            ->name('inventory-documents.submit');
        Route::post('/chung-tu-kho/{document}/phe-duyet', [InventoryDocumentController::class, 'approve'])
            ->whereNumber('document')
            ->name('inventory-documents.approve');
        Route::post('/chung-tu-kho/{document}/tu-choi', [InventoryDocumentController::class, 'reject'])
            ->whereNumber('document')
            ->name('inventory-documents.reject');
        Route::post('/chung-tu-kho/{document}/ghi-so', [InventoryDocumentController::class, 'post'])
            ->whereNumber('document')
            ->name('inventory-documents.post');
        Route::post('/chung-tu-kho/{document}/huy', [InventoryDocumentController::class, 'cancel'])
            ->whereNumber('document')
            ->name('inventory-documents.cancel');

        // Quản trị Tồn kho Sách in, Lô FIFO & Sổ cái biến động kho
        Route::get('/kho-hang', [InventoryController::class, 'index'])
            ->name('inventory.index');
        Route::get('/kho-hang/lich-su', [InventoryController::class, 'movements'])
            ->name('inventory.movements');
        Route::post('/kho-hang/nhap-hang-loat', [InventoryController::class, 'bulkReceive'])
            ->name('inventory.bulk-receive');
        Route::post('/kho-hang/doi-soat-dau-ky/{lot}', [InventoryController::class, 'reconcileOpening'])
            ->whereNumber('lot')
            ->name('inventory.reconcile-opening');
        Route::post('/kho-hang/{edition}/nhap-kho', [InventoryController::class, 'receive'])
            ->whereNumber('edition')
            ->name('inventory.receive');
        Route::post('/kho-hang/{edition}/xuat-kho', [InventoryController::class, 'issue'])
            ->whereNumber('edition')
            ->name('inventory.issue');
        Route::post('/kho-hang/{edition}/dieu-chinh', [InventoryController::class, 'adjust'])
            ->whereNumber('edition')
            ->name('inventory.adjust');

        // Quản trị Hóa đơn thương mại nội bộ
        Route::get('/hoa-don', [AdminInvoiceController::class, 'index'])
            ->name('invoices.index');
        Route::get('/hoa-don/{invoice}', [AdminInvoiceController::class, 'show'])
            ->whereNumber('invoice')
            ->name('invoices.show');
        Route::post('/don-hang/{order}/phat-hanh-hoa-don', [AdminInvoiceController::class, 'issue'])
            ->whereNumber('order')
            ->name('invoices.issue');
        Route::post('/hoa-don/{invoice}/huy', [AdminInvoiceController::class, 'cancel'])
            ->whereNumber('invoice')
            ->name('invoices.cancel');

        // Quản trị Vận đơn giao hàng & Tiếp nhận hoàn kho
        Route::get('/van-don', [AdminShipmentController::class, 'index'])
            ->name('shipments.index');
        Route::get('/van-don/{shipment}', [AdminShipmentController::class, 'show'])
            ->whereNumber('shipment')
            ->name('shipments.show');
        Route::post('/don-hang/{order}/van-don', [AdminShipmentController::class, 'store'])
            ->whereNumber('order')
            ->name('shipments.store');
        Route::post('/van-don/{shipment}/xuat-giao', [AdminShipmentController::class, 'dispatch'])
            ->whereNumber('shipment')
            ->name('shipments.dispatch');
        Route::post('/van-don/{shipment}/da-giao', [AdminShipmentController::class, 'deliver'])
            ->whereNumber('shipment')
            ->name('shipments.deliver');
        Route::post('/van-don/{shipment}/giao-that-bai', [AdminShipmentController::class, 'fail'])
            ->whereNumber('shipment')
            ->name('shipments.fail');
        Route::post('/don-hang/{order}/hoan-hang', [AdminShipmentController::class, 'receiveReturn'])
            ->whereNumber('order')
            ->name('shipments.receive-return');

        // Báo cáo kinh doanh, Tồn kho theo chi nhánh & Giá vốn FIFO
        Route::get('/bao-cao-kinh-doanh', [CommercialReportController::class, 'index'])
            ->name('reports.commerce');
        Route::get('/bao-cao-kinh-doanh/xuat-csv', [CommercialReportController::class, 'exportCsv'])
            ->name('reports.commerce.export');

        // Tìm kiếm toàn cục quản trị (có kiểm soát phân quyền theo vai trò & phạm vi chi nhánh)
        Route::get('/tim-kiem/goi-y', [GlobalSearchController::class, 'suggest'])
            ->name('search.suggest');
        Route::get('/tim-kiem', [GlobalSearchController::class, 'index'])
            ->name('search.index');

        // Trung tâm Thông báo cá nhân bền vững cho nhân sự quản trị (kiểm soát sở hữu theo tài khoản)
        Route::get('/thong-bao/tom-tat', [AdminNotificationController::class, 'summary'])
            ->name('notifications.summary');
        Route::get('/thong-bao', [AdminNotificationController::class, 'index'])
            ->name('notifications.index');
        Route::post('/thong-bao/doc-tat-ca', [AdminNotificationController::class, 'markAllAsRead'])
            ->name('notifications.read-all');
        Route::post('/thong-bao/{notification}/da-doc', [AdminNotificationController::class, 'markAsRead'])
            ->whereUuid('notification')
            ->name('notifications.read');
    });
