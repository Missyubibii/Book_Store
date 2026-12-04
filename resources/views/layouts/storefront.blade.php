{{--
    Bố cục Trang chủ & Hiệu sách Công khai (Public Storefront Layout — iOS 27 Inspired Liquid White)
    - Phong cách thiết kế: "Book_Store — Liquid White" (Nền trắng #FFFFFF, bề mặt #F5F5F7, chữ đậm #1D1D1F, nhấn xanh rừng #1E4D3B)
    - Thanh điều hướng Sticky Translucent với bố cục 3 vùng gọn gàng, hỗ trợ đầy đủ Tìm kiếm, Danh mục, Yêu thích, Giỏ hàng và Tài khoản.
--}}
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Book_Store — Hiệu sách Trực tuyến & Thư viện eBook')</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bs-sf-body">
    <a href="#main-content" class="bs-skip-link">Chuyển đến nội dung chính</a>

    @php
        $sfCart = app(\App\Services\Storefront\ShoppingCartService::class)->summary();
        $sfCartQty = (int) ($sfCart['total_quantity'] ?? 0);
        $sfCartLines = (array) ($sfCart['lines'] ?? []);

        $sfAuthUser = auth()->user();
        $sfNeedsStaffPasswordChange = $sfAuthUser !== null
            && $sfAuthUser->must_change_password
            && in_array($sfAuthUser->staff_access_status, [\App\Enums\StaffAccessStatus::Pending, \App\Enums\StaffAccessStatus::Active], true);

        $sfAdminLandingUrl = null;
        $sfCanAccessSupplierPortal = false;
        if ($sfAuthUser !== null) {
            $sfAuthService = app(\App\Services\Authorization\AuthorizationService::class);
            if (! $sfNeedsStaffPasswordChange && $sfAuthService->canAccessAdminWorkspace($sfAuthUser)) {
                $sfAdminLandingUrl = $sfAuthService->resolveDefaultWorkspaceRoute($sfAuthUser);
            }

            $sfCanAccessSupplierPortal = \Illuminate\Support\Facades\Schema::hasTable('supplier_users')
                && \Illuminate\Support\Facades\Schema::hasTable('suppliers')
                && \Illuminate\Support\Facades\Gate::forUser($sfAuthUser)->allows('accessPortal', \App\Models\Supplier::class);
        }
    @endphp

    <div class="bs-sf-shell" data-storefront-root>
        <header class="bs-sf-header">
            <div class="bs-sf-header-inner">
                <div class="bs-sf-brand-group">
                    <a href="{{ route('home') }}" class="bs-sf-brand" aria-label="Trang chủ Book_Store">
                        <span class="bs-sf-brand-mark" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                            </svg>
                        </span>
                        <span class="bs-sf-brand-name">Book_Store</span>
                    </a>

                    <nav class="bs-sf-nav-desktop" aria-label="Điều hướng hiệu sách">
                        <a
                            href="{{ route('home') }}"
                            class="bs-sf-nav-link {{ request()->routeIs('home') ? 'is-current' : '' }}"
                            @if (request()->routeIs('home')) aria-current="page" @endif
                        >
                            Khám phá
                        </a>
                        <a
                            href="{{ route('storefront.books.index') }}"
                            class="bs-sf-nav-link {{ request()->routeIs('storefront.books.*') ? 'is-current' : '' }}"
                            @if (request()->routeIs('storefront.books.*')) aria-current="page" @endif
                        >
                            Danh mục sách
                        </a>
                        <a href="{{ route('home') }}#kham-pha-the-loai" class="bs-sf-nav-link">
                            Thể loại
                        </a>
                        {{-- <a href="{{ route('home') }}#tim-kiem-sach" class="bs-sf-nav-link">
                            Tìm kiếm
                        </a> --}}
                        @auth
                            {{-- <a
                                href="{{ route('storefront.wishlist.index') }}"
                                class="bs-sf-nav-link {{ request()->routeIs('storefront.wishlist.*') ? 'is-current' : '' }}"
                                @if (request()->routeIs('storefront.wishlist.*')) aria-current="page" @endif
                            >
                                Yêu thích
                            </a>
                            <a
                                href="{{ route('storefront.orders.index') }}"
                                class="bs-sf-nav-link {{ request()->routeIs('storefront.orders.*') ? 'is-current' : '' }}"
                                @if (request()->routeIs('storefront.orders.*')) aria-current="page" @endif
                            >
                                Đơn hàng của tôi
                            </a> --}}
                        @endauth
                    </nav>
                </div>

                <div class="bs-sf-actions">
                    {{-- Điểm vào Tìm kiếm nhanh trên thanh điều hướng --}}
                    {{-- <a
                        href="{{ request()->routeIs('home') ? '#tim-kiem-sach' : route('storefront.books.index') }}"
                        class="bs-sf-icon-btn bs-sf-header-search-pill"
                        aria-label="Mở tìm kiếm sách"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="8"/>
                            <path d="m21 21-4.3-4.3"/>
                        </svg>
                        <span class="bs-sf-header-search-label">Tìm sách...</span>
                    </a>

                    @auth
                        <a
                            href="{{ route('storefront.wishlist.index') }}"
                            class="bs-sf-icon-btn bs-sf-wishlist-btn"
                            aria-label="Tủ sách yêu thích"
                            title="Tủ sách yêu thích"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
                            </svg>
                        </a>
                    @endauth --}}

                    {{-- Điểm vào Giỏ hàng Phiên làm việc --}}
                    <div class="bs-sf-popover-wrap" data-popover-container="cart">
                        <button
                            type="button"
                            class="bs-sf-icon-btn"
                            data-panel-toggle="cart"
                            aria-controls="sf-cart-panel"
                            aria-expanded="false"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/>
                                <path d="M3 6h18"/>
                                <path d="M16 10a4 4 0 0 1-8 0"/>
                            </svg>
                            <span class="bs-sf-cart-label">Giỏ hàng</span>
                            <span class="bs-sf-cart-count" aria-label="{{ $sfCartQty }} sản phẩm">{{ $sfCartQty }}</span>
                        </button>

                        <div
                            id="sf-cart-panel"
                            class="bs-sf-popover bs-hidden"
                            data-panel-content="cart"
                            role="region"
                            aria-label="Thông tin giỏ hàng"
                        >
                            <div class="bs-sf-popover-head">
                                <h2 class="bs-sf-popover-title">Giỏ hàng của bạn</h2>
                                <button type="button" class="bs-sf-popover-close" data-panel-close="cart" aria-label="Đóng bảng giỏ hàng">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M18 6 6 18"/>
                                        <path d="m6 6 12 12"/>
                                    </svg>
                                </button>
                            </div>

                            @if ($sfCartLines === [])
                                <p class="bs-sf-popover-copy">
                                    Chưa có ấn phẩm nào trong giỏ hàng. Khám phá danh mục sách in và eBook để chọn phiên bản phù hợp.
                                </p>
                                <div class="bs-sf-popover-actions">
                                    <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent-sm">
                                        Khám phá danh mục sách
                                    </a>
                                    <a href="{{ route('storefront.cart.index') }}" class="bs-sf-btn-ghost">
                                        Xem trang giỏ hàng
                                    </a>
                                </div>
                            @else
                                <div class="bs-sf-mini-cart-list">
                                    @foreach (array_slice($sfCartLines, 0, 3) as $line)
                                        <div class="bs-sf-mini-cart-item">
                                            <div class="bs-sf-mini-cart-info">
                                                <p class="bs-sf-mini-cart-title">{{ $line['book_title'] }}</p>
                                                <p class="bs-sf-mini-cart-meta">{{ $line['edition_label'] }} · SL: {{ $line['quantity'] }}</p>
                                            </div>
                                            <span class="bs-sf-mini-cart-price">{{ $line['formatted_line_subtotal'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="bs-sf-mini-cart-total">
                                    <span>Tạm tính ({{ $sfCartQty }} sản phẩm):</span>
                                    <strong>{{ $sfCart['formatted_subtotal'] }}</strong>
                                </div>
                                <div class="bs-sf-popover-actions">
                                    <a href="{{ route('storefront.cart.index') }}" class="bs-sf-btn-accent-sm">
                                        Xem chi tiết giỏ hàng
                                    </a>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Điều hướng Khách hoặc Tài khoản Độc giả --}}
                    @auth
                        <div class="bs-sf-popover-wrap bs-sf-auth-desktop" data-popover-container="account">
                            <button
                                type="button"
                                class="bs-sf-account-trigger"
                                data-panel-toggle="account"
                                aria-controls="sf-account-panel"
                                aria-expanded="false"
                            >
                                <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/>
                                    <circle cx="12" cy="7" r="4"/>
                                </svg>
                                <span class="bs-sf-account-name">{{ auth()->user()->name }}</span>
                            </button>

                            <div
                                id="sf-account-panel"
                                class="bs-sf-popover bs-hidden"
                                data-panel-content="account"
                                role="region"
                                aria-label="Điều hướng tài khoản độc giả"
                            >
                                <div class="bs-sf-popover-head">
                                    <h2 class="bs-sf-popover-title">Tài khoản độc giả</h2>
                                    <button type="button" class="bs-sf-popover-close" data-panel-close="account" aria-label="Đóng trình đơn tài khoản">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M18 6 6 18"/>
                                            <path d="m6 6 12 12"/>
                                        </svg>
                                    </button>
                                </div>

                                <div class="bs-sf-account-meta">
                                    <p class="bs-sf-account-fullname">{{ auth()->user()->name }}</p>
                                    <p class="bs-sf-account-email">{{ auth()->user()->email }}</p>
                                    @if (auth()->user()->hasVerifiedEmail())
                                        <p class="bs-sf-verify-pill is-verified">Email đã xác thực</p>
                                    @else
                                        <p class="bs-sf-verify-pill is-pending">Email chưa xác thực</p>
                                    @endif
                                </div>

                                <div class="bs-sf-popover-actions">
                                    @if ($sfNeedsStaffPasswordChange)
                                        <a href="{{ route('staff.onboarding.password.edit') }}" class="bs-sf-btn-accent-sm">
                                            Đổi mật khẩu bắt buộc
                                        </a>
                                    @endif

                                    <div class="bs-ws-switcher" role="group" aria-label="Chuyển không gian làm việc">
                                        <p class="bs-ws-heading">Không gian làm việc</p>
                                        <a href="{{ route('home') }}" class="bs-ws-item is-active" aria-current="true">
                                            <span class="bs-ws-label">Trang chủ Book_Store</span>
                                            <span class="bs-ws-active-pill">Đang mở</span>
                                        </a>
                                        @if ($sfAdminLandingUrl !== null)
                                            <a href="{{ $sfAdminLandingUrl }}" class="bs-ws-item">
                                                <span class="bs-ws-label">Trang quản trị</span>
                                            </a>
                                        @endif
                                        @if ($sfCanAccessSupplierPortal)
                                            <a href="{{ route('supplier.portal.index') }}" class="bs-ws-item">
                                                <span class="bs-ws-label">Cổng nhà cung cấp</span>
                                            </a>
                                        @endif
                                    </div>

                                    @unless (auth()->user()->hasVerifiedEmail())
                                        <a href="{{ route('verification.notice') }}" class="bs-sf-btn-accent-sm">
                                            Xác thực địa chỉ email
                                        </a>
                                    @endunless

                                    <a href="{{ route('storefront.orders.index') }}" class="bs-sf-btn-outline-sm">
                                        Đơn hàng của tôi
                                    </a>

                                    <a href="{{ route('storefront.wishlist.index') }}" class="bs-sf-btn-outline-sm">
                                        Tủ sách yêu thích
                                    </a>

                                    <a href="{{ route('account.security') }}" class="bs-sf-btn-outline-sm">
                                        Bảo mật &amp; Phương thức đăng nhập
                                    </a>

                                    <form method="POST" action="{{ route('logout') }}" data-auth-form>
                                        @csrf
                                        <button type="submit" class="bs-sf-btn-ghost" data-loading-text="Đang đăng xuất...">
                                            <span data-submit-label>Đăng xuất tài khoản</span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @else
                        <div class="bs-sf-guest-desktop">
                            <a href="{{ route('login') }}" class="bs-sf-btn-header-ghost">Đăng nhập</a>
                            <a href="{{ route('register') }}" class="bs-sf-btn-header-primary">Đăng ký</a>
                        </div>
                    @endauth

                    <button
                        type="button"
                        class="bs-sf-menu-toggle"
                        data-panel-toggle="mobile-menu"
                        aria-controls="sf-mobile-drawer"
                        aria-expanded="false"
                        aria-label="Mở trình đơn điều hướng"
                    >
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="4" x2="20" y1="6" y2="6"/>
                            <line x1="4" x2="20" y1="12" y2="12"/>
                            <line x1="4" x2="20" y1="18" y2="18"/>
                        </svg>
                    </button>
                </div>
            </div>

            {{-- Ngăn điều hướng di động / cửa sổ hẹp --}}
            <div
                id="sf-mobile-drawer"
                class="bs-sf-mobile-drawer bs-hidden"
                data-panel-content="mobile-menu"
            >
                <nav class="bs-sf-mobile-nav" aria-label="Điều hướng di động">
                    <a href="{{ route('home') }}#tim-kiem-sach" class="bs-sf-mobile-link" data-panel-close="mobile-menu">Tìm kiếm sách</a>
                    <a
                        href="{{ route('storefront.books.index') }}"
                        class="bs-sf-mobile-link"
                        @if (request()->routeIs('storefront.books.*')) aria-current="page" @endif
                        data-panel-close="mobile-menu"
                    >
                        Danh mục sách
                    </a>
                    <a href="{{ route('home') }}#kham-pha-the-loai" class="bs-sf-mobile-link" data-panel-close="mobile-menu">Khám phá thể loại</a>
                    <a
                        href="{{ route('storefront.cart.index') }}"
                        class="bs-sf-mobile-link"
                        @if (request()->routeIs('storefront.cart.*')) aria-current="page" @endif
                        data-panel-close="mobile-menu"
                    >
                        Giỏ hàng ({{ $sfCartQty }})
                    </a>
                    @auth
                        <a
                            href="{{ route('storefront.orders.index') }}"
                            class="bs-sf-mobile-link"
                            @if (request()->routeIs('storefront.orders.*')) aria-current="page" @endif
                            data-panel-close="mobile-menu"
                        >
                            Đơn hàng của tôi
                        </a>
                        <a
                            href="{{ route('storefront.wishlist.index') }}"
                            class="bs-sf-mobile-link"
                            @if (request()->routeIs('storefront.wishlist.*')) aria-current="page" @endif
                            data-panel-close="mobile-menu"
                        >
                            Tủ sách yêu thích
                        </a>
                    @endauth
                </nav>

                <div class="bs-sf-mobile-account">
                    @auth
                        <div class="bs-sf-account-meta">
                            <p class="bs-sf-account-fullname">{{ auth()->user()->name }}</p>
                            <p class="bs-sf-account-email">{{ auth()->user()->email }}</p>
                        </div>

                        @if ($sfNeedsStaffPasswordChange)
                            <a href="{{ route('staff.onboarding.password.edit') }}" class="bs-sf-btn-accent-sm">
                                Đổi mật khẩu bắt buộc
                            </a>
                        @endif

                        <div class="bs-ws-switcher" role="group" aria-label="Chuyển không gian làm việc">
                            <p class="bs-ws-heading">Không gian làm việc</p>
                            <a href="{{ route('home') }}" class="bs-ws-item is-active" aria-current="true" data-panel-close="mobile-menu">
                                <span class="bs-ws-label">Trang chủ Book_Store</span>
                                <span class="bs-ws-active-pill">Đang mở</span>
                            </a>
                            @if ($sfAdminLandingUrl !== null)
                                <a href="{{ $sfAdminLandingUrl }}" class="bs-ws-item" data-panel-close="mobile-menu">
                                    <span class="bs-ws-label">Trang quản trị</span>
                                </a>
                            @endif
                            @if ($sfCanAccessSupplierPortal)
                                <a href="{{ route('supplier.portal.index') }}" class="bs-ws-item" data-panel-close="mobile-menu">
                                    <span class="bs-ws-label">Cổng nhà cung cấp</span>
                                </a>
                            @endif
                        </div>

                        @unless (auth()->user()->hasVerifiedEmail())
                            <a href="{{ route('verification.notice') }}" class="bs-sf-btn-accent-sm">
                                Xác thực địa chỉ email
                            </a>
                        @endunless

                        <form method="POST" action="{{ route('logout') }}" data-auth-form>
                            @csrf
                            <button type="submit" class="bs-sf-btn-ghost" data-loading-text="Đang đăng xuất...">
                                <span data-submit-label>Đăng xuất tài khoản</span>
                            </button>
                        </form>
                    @else
                        <div class="bs-sf-mobile-auth-grid">
                            <a href="{{ route('login') }}" class="bs-sf-btn-outline">Đăng nhập</a>
                            <a href="{{ route('register') }}" class="bs-sf-btn-accent">Mở tài khoản độc giả</a>
                        </div>
                    @endauth
                </div>
            </div>
        </header>

        <x-notification-center error-title="Thông báo hệ thống:" />

        <main id="main-content" class="bs-sf-main">
            @yield('content')
        </main>

        <footer class="bs-sf-footer">
            <div class="bs-sf-footer-inner">
                <div class="bs-sf-footer-brand">
                    <a href="{{ route('home') }}" class="bs-sf-brand" aria-label="Về đầu trang Book_Store">
                        <span class="bs-sf-brand-mark" aria-hidden="true">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>
                            </svg>
                        </span>
                        <span class="bs-sf-brand-name">Book_Store</span>
                    </a>
                    <p class="bs-sf-footer-copy">
                        Hiệu sách trực tuyến kết hợp ấn phẩm sách in chính hãng và thư viện eBook bản quyền gắn trực tiếp với tài khoản độc giả.
                    </p>
                </div>

                <div class="bs-sf-footer-columns">
                    <div class="bs-sf-footer-col">
                        <h2 class="bs-sf-footer-heading">Khám phá</h2>
                        <ul class="bs-sf-footer-list">
                            <li><a href="{{ route('storefront.books.index') }}" class="bs-sf-footer-link">Toàn bộ danh mục sách</a></li>
                            <li><a href="{{ route('storefront.books.index', ['dinh_dang' => 'printed']) }}" class="bs-sf-footer-link">Sách in truyền thống</a></li>
                            <li><a href="{{ route('storefront.books.index', ['dinh_dang' => 'ebook']) }}" class="bs-sf-footer-link">eBook bản quyền</a></li>
                            <li><a href="{{ route('storefront.books.index', ['ngon_ngu' => 'en']) }}" class="bs-sf-footer-link">Ấn phẩm Tiếng Anh</a></li>
                        </ul>
                    </div>

                    <div class="bs-sf-footer-col">
                        <h2 class="bs-sf-footer-heading">Độc giả</h2>
                        <ul class="bs-sf-footer-list">
                            <li><a href="{{ route('storefront.cart.index') }}" class="bs-sf-footer-link">Giỏ hàng của bạn</a></li>
                            @auth
                                <li><a href="{{ route('storefront.orders.index') }}" class="bs-sf-footer-link">Đơn hàng của tôi</a></li>
                                <li><a href="{{ route('storefront.wishlist.index') }}" class="bs-sf-footer-link">Tủ sách yêu thích</a></li>
                                @unless (auth()->user()->hasVerifiedEmail())
                                    <li><a href="{{ route('verification.notice') }}" class="bs-sf-footer-link">Xác thực địa chỉ email</a></li>
                                @endunless
                                <li>
                                    <form method="POST" action="{{ route('logout') }}" data-auth-form>
                                        @csrf
                                        <button type="submit" class="bs-sf-footer-btn" data-loading-text="Đang đăng xuất...">
                                            <span data-submit-label>Đăng xuất tài khoản</span>
                                        </button>
                                    </form>
                                </li>
                            @else
                                <li><a href="{{ route('login') }}" class="bs-sf-footer-link">Đăng nhập</a></li>
                                <li><a href="{{ route('register') }}" class="bs-sf-footer-link">Mở tài khoản độc giả</a></li>
                            @endauth
                        </ul>
                    </div>
                </div>
            </div>

            <div class="bs-sf-footer-bottom">
                <span>&copy; {{ date('Y') }} Book_Store</span>
                <span>Không gian Sách in Đa chi nhánh &amp; Thư viện eBook Bản quyền</span>
            </div>
        </footer>
    </div>
</body>
</html>
