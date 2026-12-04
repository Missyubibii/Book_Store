{{--
    Layout dùng chung cho Khu vực Quản trị Hệ thống Book_Store — "Book_Store — Liquid White"
    - Cấu trúc: Left Sidebar cố định/thu gọn (1 nút điều khiển duy nhất trên Top Header), Top Header và Main Canvas.
    - Đáp ứng liên tục 320px -> 1920px+ và phóng đại 200%, không tràn ngang, trợ năng ARIA đầy đủ.
--}}
@php
    $currentUser = auth()->user();
    $authService = app(\App\Services\Authorization\AuthorizationService::class);
    $staffService = app(\App\Services\Staff\StaffAdministrationService::class);

    $canAccessDashboard = $currentUser !== null && $authService->isEffectiveSuperAdmin($currentUser);
    $canViewBranches = $currentUser !== null && $currentUser->can('viewAny', \App\Models\Branch::class);
    $canAccessCentralWarehouse = $currentUser !== null && $authService->canAccessCentralWarehouse($currentUser);
    $managedRetailBranchIds = $currentUser !== null ? $authService->managedRetailBranchIds($currentUser) : [];
    $hasManagedRetailBranches = $managedRetailBranchIds !== [];
    $canAccessSuppliersAndProcurement = $canAccessDashboard || $canAccessCentralWarehouse;
    $canAccessCommerceOperations = $canAccessDashboard || $canAccessCentralWarehouse || $hasManagedRetailBranches;
    $accessibleCommerceBranchIds = $currentUser !== null ? $authService->accessibleCommerceBranchIds($currentUser) : [];
    $canViewStaff = $currentUser !== null && $staffService->canViewStaffDirectory($currentUser);
    $canApproveStaff = $currentUser !== null && $authService->hasGlobalPermission($currentUser, 'staff.approve_activation');

    $brandHomeUrl = match (true) {
        $canAccessDashboard => route('admin.dashboard'),
        $canAccessCentralWarehouse => route('admin.central-warehouse.show'),
        $canViewBranches => route('admin.branches.index'),
        $canAccessCommerceOperations => route('admin.orders.index'),
        default => route('home'),
    };

    $pendingApprovalCount = 0;
    if ($canApproveStaff && \Illuminate\Support\Facades\Schema::hasTable('staff_activation_proposals')) {
        $pendingApprovalCount = \App\Models\StaffActivationProposal::query()
            ->where('status', \App\Enums\StaffApprovalStatus::Pending->value)
            ->count();
    }

    $pendingOrderCount = 0;
    if ($canAccessCommerceOperations && \Illuminate\Support\Facades\Schema::hasTable('orders')) {
        $pendingOrderCount = \App\Models\Order::query()
            ->where('status', \App\Enums\OrderStatus::PendingConfirmation->value)
            ->when($accessibleCommerceBranchIds !== null, static function ($query) use ($accessibleCommerceBranchIds): void {
                $query->where(static function ($nested) use ($accessibleCommerceBranchIds): void {
                    $nested->whereIn('fulfillment_branch_id', $accessibleCommerceBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleCommerceBranchIds);
                });
            })
            ->count();
    }

    $roleBadgeText = match (true) {
        $canAccessDashboard => 'Quản trị viên cấp cao',
        $canAccessCentralWarehouse && ! $canViewBranches => 'Quản lý Kho trung tâm',
        $canViewBranches => 'Quản trị viên chi nhánh',
        default => 'Nhân sự Book_Store',
    };

    $canAccessSupplierPortal = $currentUser !== null
        && \Illuminate\Support\Facades\Schema::hasTable('supplier_users')
        && \Illuminate\Support\Facades\Schema::hasTable('suppliers')
        && \Illuminate\Support\Facades\Gate::forUser($currentUser)->allows('accessPortal', \App\Models\Supplier::class);

    $userInitial = $currentUser !== null ? mb_strtoupper(mb_substr($currentUser->name ?? 'A', 0, 1)) : 'A';
    $sidebarUserScope = $currentUser !== null ? (string) $currentUser->id : 'guest';
    $initialUnreadNotifications = ($currentUser !== null && \Illuminate\Support\Facades\Schema::hasTable('notifications'))
        ? $currentUser->unreadNotifications()->count()
        : 0;
@endphp
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Quản trị Hệ thống — Book_Store')</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <script data-bs-sidebar-init>
        (function () {
            try {
                if (window.localStorage.getItem('bs_admin_sidebar_collapsed') === '1') {
                    document.documentElement.setAttribute('data-sidebar-collapsed', 'true');
                    document.documentElement.classList.add('is-sidebar-collapsed');
                }
            } catch (e) {}
        })();
    </script>
</head>
<body class="bs-ad-body">
    <a href="#main-content" class="bs-skip-link">Chuyển đến nội dung chính</a>

    <div
        class="bs-ad-app"
        data-admin-shell
    >
        {{-- Lớp phủ mờ nền khi mở Mobile Sidebar Drawer --}}
        <div
            class="bs-ad-mobile-backdrop lg:hidden"
            data-mobile-sidebar-backdrop
            aria-hidden="true"
        ></div>

        {{-- ==================== 1. LEFT SIDEBAR ==================== --}}
        <aside
            id="admin-primary-sidebar"
            class="bs-ad-sidebar"
            data-admin-sidebar
            aria-label="Thanh điều hướng quản trị chính"
        >
            {{-- Logo Header --}}
            <a href="{{ $brandHomeUrl }}" class="bs-ad-sidebar-brand" title="Book_Store — Quản trị">
                <span class="bs-ad-brand-icon-lines" aria-hidden="true">
                    {{-- Biểu tượng 4 gáy sách nghiêng đứng chuẩn thiết kế --}}
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                        <line x1="4" y1="20" x2="4" y2="4"/>
                        <line x1="9" y1="20" x2="9" y2="6"/>
                        <line x1="14" y1="20" x2="14" y2="4"/>
                        <line x1="19" y1="20" x2="19" y2="7"/>
                    </svg>
                </span>
                <span class="bs-ad-brand-title">Book_Store</span>
            </a>

            {{-- Danh mục menu cuộn (lưu và khôi phục vị trí cuộn theo tài khoản) --}}
            <nav
                class="bs-ad-sidebar-nav"
                data-sidebar-scroll-container
                data-sidebar-user-id="{{ $sidebarUserScope }}"
            >
                {{-- NHÓM: BẢNG ĐIỀU KHIỂN --}}
                @if ($canAccessDashboard)
                    <div class="bs-ad-sidebar-section-title">
                        BẢNG ĐIỀU KHIỂN
                    </div>

                    <a
                        href="{{ route('admin.dashboard') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.dashboard') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.dashboard')) aria-current="page" @endif
                        title="Tổng quan hệ thống"
                        aria-label="Tổng quan hệ thống"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="3" width="7" height="7" rx="1"/>
                            <rect x="14" y="3" width="7" height="7" rx="1"/>
                            <rect x="14" y="14" width="7" height="7" rx="1"/>
                            <rect x="3" y="14" width="7" height="7" rx="1"/>
                        </svg>
                        <span class="bs-ad-nav-label">Tổng quan</span>
                    </a>
                @endif

                {{-- NHÓM: HỆ THỐNG --}}
                @if ($canViewBranches || $canAccessCentralWarehouse)
                    <div class="bs-ad-sidebar-section-title">
                        HỆ THỐNG
                    </div>

                    @if ($canViewBranches)
                        <a
                            href="{{ route('admin.branches.index') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.branches.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.branches.*')) aria-current="page" @endif
                            title="Quản lý chi nhánh"
                            aria-label="Quản lý chi nhánh"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 21h18"/>
                                <path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"/>
                                <path d="M9 9h1"/>
                                <path d="M9 13h1"/>
                                <path d="M9 17h1"/>
                                <path d="M14 9h1"/>
                                <path d="M14 13h1"/>
                                <path d="M14 17h1"/>
                            </svg>
                            <span class="bs-ad-nav-label">Quản lý chi nhánh</span>
                        </a>
                    @endif

                    @if ($canAccessCentralWarehouse)
                        <a
                            href="{{ route('admin.central-warehouse.show') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.central-warehouse.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.central-warehouse.*')) aria-current="page" @endif
                            title="Kho trung tâm"
                            aria-label="Kho trung tâm"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                                <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                                <line x1="12" y1="22.08" x2="12" y2="12"/>
                            </svg>
                            <span class="bs-ad-nav-label">Kho trung tâm</span>
                        </a>
                    @endif
                @endif

                {{-- NHÓM: NHÂN SỰ & NGƯỜI DÙNG --}}
                @if ($canViewStaff || $canApproveStaff || $canAccessDashboard)
                    <div class="bs-ad-sidebar-section-title">
                        NHÂN SỰ &amp; NGƯỜI DÙNG
                    </div>

                    @if ($canAccessDashboard)
                        @php
                            $isAccountSectionActive = request()->routeIs(
                                'admin.accounts.*',
                                'admin.staff.index',
                                'admin.staff.create',
                                'admin.staff.link.*',
                                'admin.staff.show'
                            );
                        @endphp
                        <a
                            href="{{ route('admin.accounts.index') }}"
                            class="bs-ad-sidebar-link {{ $isAccountSectionActive ? 'is-active' : '' }}"
                            @if ($isAccountSectionActive) aria-current="page" @endif
                            title="Quản lý tài khoản"
                            aria-label="Quản lý tài khoản"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="4" width="18" height="16" rx="2"/>
                                <circle cx="9" cy="10" r="2"/>
                                <line x1="15" y1="8" x2="17" y2="8"/>
                                <line x1="15" y1="12" x2="17" y2="12"/>
                                <line x1="7" y1="16" x2="17" y2="16"/>
                            </svg>
                            <span class="bs-ad-nav-label">Quản lý tài khoản</span>
                        </a>
                    @elseif ($canViewStaff)
                        @php
                            $isBranchStaffActive = request()->routeIs(
                                'admin.staff.index',
                                'admin.staff.create',
                                'admin.staff.link.*',
                                'admin.staff.show'
                            );
                        @endphp
                        <a
                            href="{{ route('admin.staff.index') }}"
                            class="bs-ad-sidebar-link {{ $isBranchStaffActive ? 'is-active' : '' }}"
                            @if ($isBranchStaffActive) aria-current="page" @endif
                            title="Quản lý tài khoản"
                            aria-label="Quản lý tài khoản"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                                <circle cx="9" cy="7" r="4"/>
                                <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                            </svg>
                            <span class="bs-ad-nav-label">Quản lý tài khoản</span>
                        </a>
                    @endif

                    @if ($canApproveStaff)
                        <a
                            href="{{ route('admin.staff.approvals.index') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.staff.approvals.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.staff.approvals.*')) aria-current="page" @endif
                            @if ($pendingApprovalCount > 0) data-has-badge="true" @endif
                            title="Phê duyệt nhân sự{{ $pendingApprovalCount > 0 ? ' ('.$pendingApprovalCount.' chờ duyệt)' : '' }}"
                            aria-label="Phê duyệt nhân sự{{ $pendingApprovalCount > 0 ? ' ('.$pendingApprovalCount.' chờ duyệt)' : '' }}"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                                <circle cx="9" cy="7" r="4"/>
                                <polyline points="16 11 18 13 22 9"/>
                            </svg>
                            <span class="bs-ad-nav-label">Phê duyệt nhân sự</span>
                            @if ($pendingApprovalCount > 0)
                                <span class="bs-ad-sidebar-badge">
                                    {{ $pendingApprovalCount }}
                                </span>
                            @endif
                        </a>
                    @endif
                @endif

                {{-- NHÓM: CUNG ỨNG & KHO HÀNG --}}
                @if ($canAccessCommerceOperations)
                    <div class="bs-ad-sidebar-section-title">
                        CUNG ỨNG &amp; KHO HÀNG
                    </div>

                    @if ($canAccessSuppliersAndProcurement)
                        <a
                            href="{{ route('admin.suppliers.index') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.suppliers.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.suppliers.*')) aria-current="page" @endif
                            title="Nhà cung cấp"
                            aria-label="Nhà cung cấp"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                                <circle cx="9" cy="7" r="4"/>
                                <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                            </svg>
                            <span class="bs-ad-nav-label">Nhà cung cấp</span>
                        </a>

                        <a
                            href="{{ route('admin.procurement.index') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.procurement.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.procurement.*')) aria-current="page" @endif
                            title="Đơn nhập hàng"
                            aria-label="Đơn nhập hàng"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                <polyline points="14 2 14 8 20 8"/>
                                <line x1="16" y1="13" x2="8" y2="13"/>
                                <line x1="16" y1="17" x2="8" y2="17"/>
                            </svg>
                            <span class="bs-ad-nav-label">Đơn nhập hàng</span>
                        </a>
                    @endif

                    <a
                        href="{{ route('admin.inventory.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.inventory.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.inventory.*')) aria-current="page" @endif
                        title="Kho hàng & Lô FIFO"
                        aria-label="Kho hàng & Lô FIFO"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/>
                            <path d="M12 22V12"/>
                            <path d="m3.3 7 7.703 4.734a2 2 0 0 0 1.994 0L20.7 7"/>
                            <path d="m7.5 4.27 9 5.15"/>
                        </svg>
                        <span class="bs-ad-nav-label">Kho hàng &amp; Lô FIFO</span>
                    </a>

                    <a
                        href="{{ route('admin.transfers.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.transfers.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.transfers.*')) aria-current="page" @endif
                        title="Điều chuyển kho"
                        aria-label="Điều chuyển kho"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="17 1 21 5 17 9"/>
                            <path d="M3 11V9a4 4 0 0 1 4-4h14"/>
                            <polyline points="7 23 3 19 7 15"/>
                            <path d="M21 13v2a4 4 0 0 1-4 4H3"/>
                        </svg>
                        <span class="bs-ad-nav-label">Điều chuyển kho</span>
                    </a>

                    <div class="bs-ad-sidebar-section-title">
                        THƯƠNG MẠI &amp; ĐƠN HÀNG
                    </div>

                    <a
                        href="{{ route('admin.orders.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.orders.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.orders.*')) aria-current="page" @endif
                        @if ($pendingOrderCount > 0) data-has-badge="true" @endif
                        title="Đơn hàng{{ $pendingOrderCount > 0 ? ' ('.$pendingOrderCount.' chờ xác nhận)' : '' }}"
                        aria-label="Đơn hàng{{ $pendingOrderCount > 0 ? ' ('.$pendingOrderCount.' chờ xác nhận)' : '' }}"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/>
                            <path d="M3 6h18"/>
                            <path d="M16 10a4 4 0 0 1-8 0"/>
                        </svg>
                        <span class="bs-ad-nav-label">Đơn hàng</span>
                        @if ($pendingOrderCount > 0)
                            <span class="bs-ad-sidebar-badge">
                                {{ $pendingOrderCount }}
                            </span>
                        @endif
                    </a>

                    <a
                        href="{{ route('admin.invoices.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.invoices.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.invoices.*')) aria-current="page" @endif
                        title="Hóa đơn"
                        aria-label="Hóa đơn"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/>
                            <path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/>
                            <path d="M12 17.5v-11"/>
                        </svg>
                        <span class="bs-ad-nav-label">Hóa đơn</span>
                    </a>

                    <a
                        href="{{ route('admin.shipments.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.shipments.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.shipments.*')) aria-current="page" @endif
                        title="Giao hàng"
                        aria-label="Giao hàng"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="1" y="3" width="15" height="13"/>
                            <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/>
                            <circle cx="5.5" cy="18.5" r="2.5"/>
                            <circle cx="18.5" cy="18.5" r="2.5"/>
                        </svg>
                        <span class="bs-ad-nav-label">Giao hàng</span>
                    </a>

                    <a
                        href="{{ route('admin.reports.commerce') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.reports.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.reports.*')) aria-current="page" @endif
                        title="Báo cáo kinh doanh"
                        aria-label="Báo cáo kinh doanh"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 3v18h18"/>
                            <path d="m19 9-5 5-4-4-3 3"/>
                        </svg>
                        <span class="bs-ad-nav-label">Báo cáo kinh doanh</span>
                    </a>
                @endif

                {{-- NHÓM: DANH MỤC SÁCH --}}
                @if ($canAccessDashboard)
                    <div class="bs-ad-sidebar-section-title">
                        DANH MỤC SÁCH
                    </div>

                    <a
                        href="{{ route('admin.books.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.books.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.books.*')) aria-current="page" @endif
                        title="Quản lý sách"
                        aria-label="Quản lý sách"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                            <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                        </svg>
                        <span class="bs-ad-nav-label">Quản lý sách</span>
                    </a>

                    <a
                        href="{{ route('admin.catalog.taxonomy.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.catalog.taxonomy.*', 'admin.catalog.categories.*', 'admin.catalog.authors.*', 'admin.catalog.publishers.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.catalog.taxonomy.*', 'admin.catalog.categories.*', 'admin.catalog.authors.*', 'admin.catalog.publishers.*')) aria-current="page" @endif
                        title="Phân loại danh mục"
                        aria-label="Phân loại danh mục"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/>
                            <line x1="7" y1="7" x2="7.01" y2="7"/>
                        </svg>
                        <span class="bs-ad-nav-label">Phân loại danh mục</span>
                    </a>

                    <a
                        href="{{ route('admin.collections.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.collections.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.collections.*')) aria-current="page" @endif
                        title="Bộ sưu tập sách"
                        aria-label="Bộ sưu tập sách"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polygon points="12 2 2 7 12 12 22 7 12 2"/>
                            <polyline points="2 17 12 22 22 17"/>
                            <polyline points="2 12 12 17 22 12"/>
                        </svg>
                        <span class="bs-ad-nav-label">Bộ sưu tập sách</span>
                    </a>

                    <a
                        href="{{ route('admin.catalog.statistics.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.catalog.statistics.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.catalog.statistics.*')) aria-current="page" @endif
                        title="Thống kê danh mục"
                        aria-label="Thống kê danh mục"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="18" y1="20" x2="18" y2="10"/>
                            <line x1="12" y1="20" x2="12" y2="4"/>
                            <line x1="6" y1="20" x2="6" y2="14"/>
                        </svg>
                        <span class="bs-ad-nav-label">Thống kê danh mục</span>
                    </a>
                @endif

                {{-- NHÓM: QUẢN TRỊ --}}
                @if ($canAccessDashboard)
                    <div class="bs-ad-sidebar-section-title">
                        QUẢN TRỊ
                    </div>

                    <a
                        href="{{ route('admin.audit-logs.index') }}"
                        class="bs-ad-sidebar-link {{ request()->routeIs('admin.audit-logs.*') ? 'is-active' : '' }}"
                        @if (request()->routeIs('admin.audit-logs.*')) aria-current="page" @endif
                        title="Nhật ký hoạt động"
                        aria-label="Nhật ký hoạt động"
                    >
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                        </svg>
                        <span class="bs-ad-nav-label">Nhật ký hoạt động</span>
                    </a>

                    @if (\App\Support\Environment\DeveloperToolsGate::isEnabled())
                        <a
                            href="{{ route('admin.devtools.index') }}"
                            class="bs-ad-sidebar-link {{ request()->routeIs('admin.devtools.*', 'admin.catalog.structure.*', 'admin.catalog.import.*') ? 'is-active' : '' }}"
                            @if (request()->routeIs('admin.devtools.*', 'admin.catalog.structure.*', 'admin.catalog.import.*')) aria-current="page" @endif
                            title="Công cụ phát triển"
                            aria-label="Công cụ phát triển"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="16 18 22 12 16 6"/>
                                <polyline points="8 6 2 12 8 18"/>
                            </svg>
                            <span class="bs-ad-nav-label">Công cụ phát triển</span>
                        </a>
                    @endif
                @endif
            </nav>
            <script data-bs-sidebar-scroll-restore>
                (function () {
                    try {
                        var nav = document.querySelector('[data-sidebar-scroll-container]');
                        if (!nav) return;
                        var uid = nav.getAttribute('data-sidebar-user-id') || 'guest';
                        var raw = window.sessionStorage.getItem('bs_admin_sidebar_scroll:' + uid);
                        if (raw !== null) {
                            var saved = parseInt(raw, 10);
                            if (!isNaN(saved) && saved >= 0) {
                                var maxScroll = Math.max(0, nav.scrollHeight - nav.clientHeight);
                                nav.scrollTop = Math.min(saved, maxScroll);
                            }
                        }
                    } catch (e) {}
                })();
            </script>
        </aside>

        {{-- ==================== 2. MAIN CONTENT WRAPPER ==================== --}}
        <div class="bs-ad-main-wrap">
            {{-- Top Header Bar --}}
            <header class="bs-ad-topbar">
                <div class="bs-ad-topbar-left">
                    {{-- Nút duy nhất điều khiển Sidebar (Desktop: thu gọn/mở rộng; Mobile: mở/đóng drawer) --}}
                    <button
                        type="button"
                        class="bs-ad-topbar-btn"
                        data-sidebar-toggle
                        aria-controls="admin-primary-sidebar"
                        aria-expanded="true"
                        title="Thu gọn thanh điều hướng"
                        aria-label="Thu gọn hoặc mở rộng thanh điều hướng"
                    >
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="3" y1="12" x2="21" y2="12"/>
                            <line x1="3" y1="6" x2="21" y2="6"/>
                            <line x1="3" y1="18" x2="21" y2="18"/>
                        </svg>
                    </button>

                    <h1 class="bs-ad-topbar-title">@yield('header_title', 'Tổng quan hệ thống')</h1>
                </div>

                <div class="bs-ad-topbar-right">
                    {{-- Nút kích hoạt Tìm kiếm toàn cục quản trị (Ctrl+K / Cmd+K) --}}
                    <button
                        type="button"
                        class="bs-gs-trigger"
                        data-global-search-trigger
                        aria-haspopup="dialog"
                        aria-controls="admin-global-search-modal"
                        aria-label="Mở tìm kiếm toàn cục quản trị (Ctrl+K)"
                        title="Tìm kiếm toàn cục (Ctrl+K)"
                    >
                        <svg class="bs-gs-trigger-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="8"/>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                        </svg>
                        <span class="bs-gs-trigger-text">Tìm kiếm toàn cục...</span>
                        <kbd class="bs-gs-trigger-kbd" aria-hidden="true">Ctrl K</kbd>
                    </button>

                    {{-- Trung tâm Thông báo cá nhân bền vững (Dropdown Header + Polling nhẹ 30s) --}}
                    <div
                        class="bs-nt-bell-wrap"
                        data-admin-notifications
                        data-summary-url="{{ route('admin.notifications.summary') }}"
                        data-read-all-url="{{ route('admin.notifications.read-all') }}"
                    >
                        <button
                            type="button"
                            class="bs-ad-topbar-btn bs-nt-bell-btn"
                            data-notif-trigger
                            aria-haspopup="menu"
                            aria-expanded="false"
                            aria-controls="admin-notifications-dropdown"
                            aria-label="{{ $initialUnreadNotifications > 0 ? 'Thông báo (' . $initialUnreadNotifications . ' chưa đọc)' : 'Thông báo' }}"
                            title="Thông báo vận hành"
                        >
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                                <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                            </svg>
                            <span
                                class="bs-nt-bell-badge"
                                data-notif-badge
                                @if ($initialUnreadNotifications === 0) hidden @endif
                            >{{ $initialUnreadNotifications > 99 ? '99+' : $initialUnreadNotifications }}</span>
                        </button>

                        <div
                            id="admin-notifications-dropdown"
                            class="bs-nt-dropdown"
                            data-notif-dropdown
                            role="region"
                            aria-label="Danh sách thông báo vận hành"
                            hidden
                        >
                            <div class="bs-nt-dropdown-header">
                                <div class="bs-nt-dropdown-title-row">
                                    <h2 class="bs-nt-dropdown-title">Thông báo</h2>
                                </div>
                                <button
                                    type="button"
                                    class="bs-nt-mark-all-btn"
                                    data-notif-mark-all
                                    @if ($initialUnreadNotifications === 0) disabled @endif
                                >
                                    Đánh dấu tất cả đã đọc
                                </button>
                            </div>

                            <div class="bs-nt-dropdown-filters" role="tablist" aria-label="Lọc thông báo">
                                <button
                                    type="button"
                                    class="bs-nt-filter-tab is-active"
                                    data-notif-filter="all"
                                    role="tab"
                                    aria-selected="true"
                                >
                                    Tất cả
                                </button>
                                <button
                                    type="button"
                                    class="bs-nt-filter-tab"
                                    data-notif-filter="unread"
                                    role="tab"
                                    aria-selected="false"
                                >
                                    Chưa đọc
                                </button>
                            </div>

                            <div class="bs-nt-dropdown-list" data-notif-list role="menu"></div>

                            <div class="bs-nt-dropdown-footer">
                                <a href="{{ route('admin.notifications.index') }}" class="bs-nt-all-link">
                                    Xem tất cả thông báo
                                </a>
                            </div>
                        </div>
                    </div>

                    {{-- Thông tin Quản trị viên & Menu Dropdown --}}
                    <div class="relative">
                        <button
                            type="button"
                            class="bs-ad-user-menu-btn"
                            data-user-menu-toggle
                            aria-expanded="false"
                            aria-haspopup="true"
                        >
                            <span class="bs-ad-user-avatar" aria-hidden="true">
                                {{ $userInitial }}
                            </span>
                            <div class="bs-ad-user-info">
                                <span class="bs-ad-user-name-text">{{ $currentUser?->name ?? 'Quản trị viên' }}</span>
                                <span class="bs-ad-user-role-text">{{ $roleBadgeText }}</span>
                            </div>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="text-neutral-400" aria-hidden="true">
                                <polyline points="6 9 12 15 18 9"/>
                            </svg>
                        </button>

                        {{-- Dropdown popover menu --}}
                        <div
                            class="bs-ad-user-dropdown"
                            data-user-menu-dropdown
                            hidden
                            role="menu"
                        >
                            <div class="bs-ad-dropdown-user-header">
                                <div class="font-semibold text-xs text-neutral-800">{{ $currentUser?->name }}</div>
                                <div class="bs-ad-dropdown-email">{{ $currentUser?->email }}</div>
                            </div>

                            <div class="bs-ws-switcher bs-ws-switcher-compact" role="group" aria-label="Chuyển không gian làm việc">
                                <p class="bs-ws-heading">Không gian làm việc</p>
                                <a href="{{ route('home') }}" class="bs-ws-item" role="menuitem">
                                    <span class="bs-ws-label">Trang chủ Book_Store</span>
                                </a>
                                <a href="{{ $brandHomeUrl }}" class="bs-ws-item is-active" role="menuitem" aria-current="true">
                                    <span class="bs-ws-label">Trang quản trị</span>
                                    <span class="bs-ws-active-pill">Đang mở</span>
                                </a>
                                @if ($canAccessSupplierPortal)
                                    <a href="{{ route('supplier.portal.index') }}" class="bs-ws-item" role="menuitem">
                                        <span class="bs-ws-label">Cổng nhà cung cấp</span>
                                    </a>
                                @endif
                            </div>

                            <div class="my-1 border-t border-neutral-100" role="separator"></div>

                            <a href="{{ route('account.security') }}" class="bs-ad-dropdown-item" role="menuitem">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                </svg>
                                <span>Bảo mật tài khoản</span>
                            </a>

                            <div class="my-1 border-t border-neutral-100" role="separator"></div>

                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="bs-ad-dropdown-item is-danger" role="menuitem">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/>
                                        <polyline points="16 17 21 12 16 7"/>
                                        <line x1="21" y1="12" x2="9" y2="12"/>
                                    </svg>
                                    <span>Đăng xuất</span>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </header>

            {{-- Thông báo toàn cục unified toast --}}
            <x-notification-center error-title="Thông báo quản trị:" />

            {{-- Nội dung trang quản trị chính --}}
            <main id="main-content" class="flex-1 w-full">
                @yield('content')
            </main>

            {{-- Footer tối giản --}}
            <footer class="py-4 px-6 border-t border-[#E5E5EA] bg-white text-xs text-[#8E8E93] flex flex-wrap justify-between items-center gap-2">
                <span>&copy; {{ date('Y') }} Book_Store — Hệ thống Quản trị Doanh nghiệp</span>
                <span>Múi giờ máy chủ: Asia/Ho_Chi_Minh</span>
            </footer>
        </div>
    </div>

    {{-- Modal xác nhận chuẩn hóa toàn cục cho các thao tác thay đổi trạng thái nghiệp vụ Quản trị --}}
    <x-admin.modal
        id="admin-state-confirm-modal"
        title="Xác nhận thay đổi trạng thái"
        size="md"
        :open="false"
    >
        <p class="text-sm text-[#3A3A3C] leading-relaxed break-words" data-state-confirm-message>
            Bạn có chắc chắn muốn thực hiện thao tác này?
        </p>

        <x-slot:footer>
            <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-close data-state-confirm-cancel>
                Hủy bỏ
            </x-admin.button>
            <x-admin.button type="button" variant="primary" size="sm" data-state-confirm-submit>
                Xác nhận
            </x-admin.button>
        </x-slot:footer>
    </x-admin.modal>
    {{-- Modal Tìm kiếm toàn cục quản trị (có kiểm soát phân quyền theo vai trò và chi nhánh) --}}
    <div
        id="admin-global-search-modal"
        class="bs-gs-modal"
        data-global-search-modal
        data-suggest-url="{{ route('admin.search.suggest') }}"
        data-results-url="{{ route('admin.search.index') }}"
        role="dialog"
        aria-modal="true"
        aria-label="Tìm kiếm toàn cục quản trị"
        hidden
    >
        <div class="bs-gs-backdrop" data-global-search-backdrop aria-hidden="true"></div>
        <div class="bs-gs-panel" data-global-search-panel>
            <div class="bs-gs-header">
                <svg class="bs-gs-header-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                </svg>
                <label for="admin-global-search-input" class="bs-gs-sr-only">Tìm kiếm toàn cục quản trị</label>
                <input
                    id="admin-global-search-input"
                    type="search"
                    class="bs-gs-input"
                    data-global-search-input
                    placeholder="Tìm mã đơn hàng, SKU, ISBN, sách, vận đơn, hóa đơn, nhân sự..."
                    autocomplete="off"
                >
                <button type="button" class="bs-gs-close-btn" data-global-search-close aria-label="Đóng hộp thoại tìm kiếm">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"/>
                        <line x1="6" y1="6" x2="18" y2="18"/>
                    </svg>
                </button>
            </div>
            <div class="bs-gs-sr-only" data-global-search-status aria-live="polite"></div>
            <div class="bs-gs-body" data-global-search-body></div>
            <div class="bs-gs-footer">
                <div class="bs-gs-hints" aria-hidden="true">
                    <span class="bs-gs-hint-item"><kbd class="bs-gs-kbd">↑</kbd><kbd class="bs-gs-kbd">↓</kbd> Di chuyển</span>
                    <span class="bs-gs-hint-item"><kbd class="bs-gs-kbd">Enter</kbd> Mở</span>
                    <span class="bs-gs-hint-item"><kbd class="bs-gs-kbd">Esc</kbd> Đóng</span>
                </div>
                <a href="{{ route('admin.search.index') }}" class="bs-gs-all-link" data-global-search-all-link>Xem tất cả kết quả</a>
            </div>
        </div>
    </div>
</body>
</html>
