{{--
    Bố cục Cổng Nhà cung cấp (Supplier Portal Layout — Book_Store Liquid White)
    - Không gian vận hành riêng cho đối tác nhà cung cấp: loại bỏ giỏ hàng/khuyến mãi bán lẻ,
      tập trung vào Tổng quan, Đơn đặt mua, Báo giá, Lịch sử giao dịch và Hồ sơ đối tác.
    - Hỗ trợ chuyển đổi ngữ cảnh khi tài khoản đại diện nhiều nhà cung cấp đang hoạt động.
    - Vanilla JS thuần qua `initSupplierPortalUi` (`resources/js/supplier-portal.js`), không dùng Alpine directives.
--}}
@php
    $spUser = auth()->user();
    $spActiveSuppliers = isset($activeSuppliers) ? $activeSuppliers : collect();
    $spCurrentSupplier = $supplier ?? null;

    $spNeedsStaffPasswordChange = $spUser !== null
        && $spUser->must_change_password
        && in_array($spUser->staff_access_status, [\App\Enums\StaffAccessStatus::Pending, \App\Enums\StaffAccessStatus::Active], true);

    $spAdminLandingUrl = null;
    if ($spUser !== null && ! $spNeedsStaffPasswordChange) {
        $spAuthService = app(\App\Services\Authorization\AuthorizationService::class);
        $spCanDashboard = $spAuthService->isEffectiveSuperAdmin($spUser);
        $spCanCentralWh = $spAuthService->canAccessCentralWarehouse($spUser);
        $spCanBranches = $spUser->can('viewAny', \App\Models\Branch::class);
        $spCanCommerce = $spCanDashboard || $spCanCentralWh || ($spAuthService->managedRetailBranchIds($spUser) !== []);

        $spAdminLandingUrl = match (true) {
            $spCanDashboard => route('admin.dashboard'),
            $spCanCentralWh => route('admin.central-warehouse.show'),
            $spCanBranches => route('admin.branches.index'),
            $spCanCommerce => route('admin.orders.index'),
            default => null,
        };
    }

    $spUserInitial = $spUser !== null ? mb_strtoupper(mb_substr($spUser->name ?? 'N', 0, 1)) : 'N';
@endphp
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Cổng Nhà cung cấp — Book_Store')</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bs-sp-body">
    <a href="#main-content" class="bs-skip-link">Chuyển đến nội dung chính</a>

    <div class="bs-sp-shell" data-supplier-portal-root>
        <header class="bs-sp-header">
            <div class="bs-sp-header-inner">
                <div class="bs-sp-brand-group">
                    <a href="{{ route('supplier.portal.index') }}" class="bs-sp-brand" aria-label="Tổng quan Cổng Nhà cung cấp Book_Store">
                        <span class="bs-sp-brand-mark" aria-hidden="true">
                            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                            </svg>
                        </span>
                        <span class="bs-sp-brand-copy">
                            <span class="bs-sp-brand-name">Book_Store</span>
                            <span class="bs-sp-brand-tag">Cổng nhà cung cấp</span>
                        </span>
                    </a>
                </div>

                {{-- Điều hướng chính 5 khu vực vận hành (Desktop) --}}
                <nav class="bs-sp-nav-desktop" aria-label="Điều hướng cổng nhà cung cấp">
                    <a
                        href="{{ route('supplier.portal.index') }}"
                        class="bs-sp-nav-link {{ request()->routeIs('supplier.portal.index') ? 'is-active' : '' }}"
                        @if (request()->routeIs('supplier.portal.index')) aria-current="page" @endif
                    >
                        Tổng quan
                    </a>
                    <a
                        href="{{ route('supplier.portal.purchase-orders') }}"
                        class="bs-sp-nav-link {{ request()->routeIs('supplier.portal.purchase-orders', 'supplier.portal.purchase-orders.show') ? 'is-active' : '' }}"
                        @if (request()->routeIs('supplier.portal.purchase-orders', 'supplier.portal.purchase-orders.show')) aria-current="page" @endif
                    >
                        Đơn đặt mua
                    </a>
                    <a
                        href="{{ route('supplier.portal.offers') }}"
                        class="bs-sp-nav-link {{ request()->routeIs('supplier.portal.offers') ? 'is-active' : '' }}"
                        @if (request()->routeIs('supplier.portal.offers')) aria-current="page" @endif
                    >
                        Báo giá
                    </a>
                    <a
                        href="{{ route('supplier.portal.transactions') }}"
                        class="bs-sp-nav-link {{ request()->routeIs('supplier.portal.transactions') ? 'is-active' : '' }}"
                        @if (request()->routeIs('supplier.portal.transactions')) aria-current="page" @endif
                    >
                        Lịch sử giao dịch
                    </a>
                    <a
                        href="{{ route('supplier.portal.profile') }}"
                        class="bs-sp-nav-link {{ request()->routeIs('supplier.portal.profile') ? 'is-active' : '' }}"
                        @if (request()->routeIs('supplier.portal.profile')) aria-current="page" @endif
                    >
                        Hồ sơ nhà cung cấp
                    </a>
                </nav>

                <div class="bs-sp-header-actions">
                    {{-- Bộ chuyển đổi ngữ cảnh Nhà cung cấp khi tài khoản đại diện từ 2 đối tác trở lên --}}
                    @if ($spActiveSuppliers->count() >= 2 && $spCurrentSupplier !== null)
                        <form
                            method="POST"
                            action="{{ route('supplier.portal.switch-supplier') }}"
                            class="bs-sp-context-form"
                            data-sp-context-form
                        >
                            @csrf
                            <label for="sp-supplier-context-select" class="bs-sr-only">Chọn nhà cung cấp đang làm việc</label>
                            <select
                                id="sp-supplier-context-select"
                                name="supplier_id"
                                class="bs-sp-context-select"
                                aria-label="Chuyển nhà cung cấp đang làm việc"
                                data-sp-context-select
                            >
                                @foreach ($spActiveSuppliers as $item)
                                    <option value="{{ $item->id }}" @selected((int) $item->id === (int) $spCurrentSupplier->id)>
                                        {{ $item->name }} ({{ $item->code }})
                                    </option>
                                @endforeach
                            </select>
                            <noscript>
                                <button type="submit" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm">Chuyển</button>
                            </noscript>
                        </form>
                    @endif

                    {{-- Menu tài khoản & Chuyển không gian làm việc --}}
                    <div class="bs-sp-dropdown-wrap" data-sp-dropdown>
                        <button
                            type="button"
                            class="bs-sp-user-btn"
                            data-sp-dropdown-toggle
                            aria-expanded="false"
                            aria-haspopup="menu"
                            aria-controls="sp-user-dropdown-menu"
                        >
                            <span class="bs-sp-user-avatar" aria-hidden="true">{{ $spUserInitial }}</span>
                            <span class="bs-sp-user-meta">
                                <span class="bs-sp-user-name">{{ $spUser?->name ?? 'Đối tác' }}</span>
                                @if ($spCurrentSupplier !== null)
                                    <span class="bs-sp-user-supplier">{{ $spCurrentSupplier->code }}</span>
                                @endif
                            </span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="6 9 12 15 18 9"/>
                            </svg>
                        </button>

                        <div
                            id="sp-user-dropdown-menu"
                            class="bs-sp-dropdown bs-hidden"
                            data-sp-dropdown-panel
                            role="menu"
                        >
                            <div class="bs-sp-dropdown-head">
                                <p class="bs-sp-dropdown-name">{{ $spUser?->name }}</p>
                                <p class="bs-sp-dropdown-email">{{ $spUser?->email }}</p>
                            </div>

                            @if ($spNeedsStaffPasswordChange)
                                <div class="bs-sp-dropdown-pad">
                                    <a href="{{ route('staff.onboarding.password.edit') }}" class="bs-ui-btn bs-ui-btn-primary bs-ui-btn-sm w-full" role="menuitem">
                                        Đổi mật khẩu bắt buộc
                                    </a>
                                </div>
                            @endif

                            <div class="bs-ws-switcher bs-ws-switcher-compact" role="group" aria-label="Chuyển không gian làm việc">
                                <p class="bs-ws-heading">Không gian làm việc</p>
                                <a href="{{ route('home') }}" class="bs-ws-item" role="menuitem">
                                    <span class="bs-ws-label">Trang chủ Book_Store</span>
                                </a>
                                @if ($spAdminLandingUrl !== null)
                                    <a href="{{ $spAdminLandingUrl }}" class="bs-ws-item" role="menuitem">
                                        <span class="bs-ws-label">Trang quản trị</span>
                                    </a>
                                @endif
                                <a href="{{ route('supplier.portal.index') }}" class="bs-ws-item is-active" role="menuitem" aria-current="true">
                                    <span class="bs-ws-label">Cổng nhà cung cấp</span>
                                    <span class="bs-ws-active-pill">Đang mở</span>
                                </a>
                            </div>

                            <div class="bs-sp-dropdown-sep" role="separator"></div>

                            <a href="{{ route('account.security') }}" class="bs-sp-dropdown-link" role="menuitem">
                                Bảo mật tài khoản
                            </a>

                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="bs-sp-dropdown-link is-danger" role="menuitem">
                                    Đăng xuất
                                </button>
                            </form>
                        </div>
                    </div>

                    {{-- Nút mở điều hướng trên màn hình hẹp --}}
                    <button
                        type="button"
                        class="bs-sp-mobile-toggle"
                        data-sp-mobile-toggle
                        aria-expanded="false"
                        aria-controls="sp-mobile-drawer"
                        aria-label="Mở trình đơn cổng nhà cung cấp"
                    >
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="4" y1="6" x2="20" y2="6"/>
                            <line x1="4" y1="12" x2="20" y2="12"/>
                            <line x1="4" y1="18" x2="20" y2="18"/>
                        </svg>
                    </button>
                </div>
            </div>

            {{-- Ngăn điều hướng di động --}}
            <div id="sp-mobile-drawer" class="bs-sp-mobile-drawer bs-hidden" data-sp-mobile-drawer>
                @if ($spActiveSuppliers->count() >= 2 && $spCurrentSupplier !== null)
                    <form
                        method="POST"
                        action="{{ route('supplier.portal.switch-supplier') }}"
                        class="bs-sp-mobile-context-form"
                        data-sp-context-form
                    >
                        @csrf
                        <label for="sp-mobile-supplier-select" class="bs-sp-mobile-context-label">Nhà cung cấp đang làm việc</label>
                        <select
                            id="sp-mobile-supplier-select"
                            name="supplier_id"
                            class="bs-sp-context-select w-full"
                            data-sp-context-select
                        >
                            @foreach ($spActiveSuppliers as $item)
                                <option value="{{ $item->id }}" @selected((int) $item->id === (int) $spCurrentSupplier->id)>
                                    {{ $item->name }} ({{ $item->code }})
                                </option>
                            @endforeach
                        </select>
                    </form>
                @endif

                <nav class="bs-sp-mobile-nav" aria-label="Điều hướng cổng nhà cung cấp di động">
                    <a href="{{ route('supplier.portal.index') }}" class="bs-sp-mobile-link {{ request()->routeIs('supplier.portal.index') ? 'is-active' : '' }}">Tổng quan</a>
                    <a href="{{ route('supplier.portal.purchase-orders') }}" class="bs-sp-mobile-link {{ request()->routeIs('supplier.portal.purchase-orders', 'supplier.portal.purchase-orders.show') ? 'is-active' : '' }}">Đơn đặt mua</a>
                    <a href="{{ route('supplier.portal.offers') }}" class="bs-sp-mobile-link {{ request()->routeIs('supplier.portal.offers') ? 'is-active' : '' }}">Báo giá</a>
                    <a href="{{ route('supplier.portal.transactions') }}" class="bs-sp-mobile-link {{ request()->routeIs('supplier.portal.transactions') ? 'is-active' : '' }}">Lịch sử giao dịch</a>
                    <a href="{{ route('supplier.portal.profile') }}" class="bs-sp-mobile-link {{ request()->routeIs('supplier.portal.profile') ? 'is-active' : '' }}">Hồ sơ nhà cung cấp</a>
                </nav>

                <div class="bs-sp-mobile-workspaces">
                    <div class="bs-ws-switcher" role="group" aria-label="Chuyển không gian làm việc">
                        <p class="bs-ws-heading">Không gian làm việc</p>
                        <a href="{{ route('home') }}" class="bs-ws-item">
                            <span class="bs-ws-label">Trang chủ Book_Store</span>
                        </a>
                        @if ($spAdminLandingUrl !== null)
                            <a href="{{ $spAdminLandingUrl }}" class="bs-ws-item">
                                <span class="bs-ws-label">Trang quản trị</span>
                            </a>
                        @endif
                        <a href="{{ route('supplier.portal.index') }}" class="bs-ws-item is-active" aria-current="true">
                            <span class="bs-ws-label">Cổng nhà cung cấp</span>
                            <span class="bs-ws-active-pill">Đang mở</span>
                        </a>
                    </div>
                </div>
            </div>
        </header>

        <x-notification-center error-title="Thông báo Cổng nhà cung cấp:" />

        <main id="main-content" class="bs-sp-main">
            <div class="bs-sp-container">
                @yield('content')
            </div>
        </main>

        <footer class="bs-sp-footer">
            <div class="bs-sp-footer-inner">
                <span>&copy; {{ date('Y') }} Book_Store — Cổng Đối tác Nhà cung cấp</span>
                <span>Dữ liệu được cách ly riêng theo từng nhà cung cấp được ủy quyền</span>
            </div>
        </footer>
    </div>

    {{-- Modal xác nhận chuẩn hóa cho các thao tác nghiệp vụ trên Cổng Nhà cung cấp --}}
    <x-admin.modal
        id="supplier-state-confirm-modal"
        title="Xác nhận đơn đặt mua"
        size="md"
        :open="false"
    >
        <p class="text-sm text-[#3A3A3C] leading-relaxed break-words" data-sp-confirm-message>
            Bạn có chắc chắn muốn thực hiện thao tác này?
        </p>

        <x-slot:footer>
            <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-close data-sp-confirm-cancel>
                Hủy bỏ
            </x-admin.button>
            <x-admin.button type="button" variant="primary" size="sm" data-sp-confirm-submit>
                Xác nhận
            </x-admin.button>
        </x-slot:footer>
    </x-admin.modal>
</body>
</html>
