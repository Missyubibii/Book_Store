{{--
    Trang Lịch sử Thông báo cá nhân Quản trị
    - Entry point: GET /quan-tri/thong-bao (`admin.notifications.index`)
    - Hiển thị danh sách thông báo bền vững thuộc sở hữu của tài khoản đang đăng nhập,
      hỗ trợ lọc Tất cả / Chưa đọc, đánh dấu đã đọc từng mục hoặc toàn bộ và phân trang.
--}}
@extends('layouts.admin')

@section('title', 'Thông báo hệ thống — Book_Store')
@section('header_title', 'Thông báo')

@section('content')
<div class="bs-ad-dashboard-canvas bs-nt-page">
    <x-admin.page-header
        title="Thông báo vận hành"
        subtitle="Theo dõi các sự kiện đơn hàng, kho vận, thu mua và phê duyệt trong phạm vi quyền hạn của bạn."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Thông báo</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            @if ($tableReady && $unreadCount > 0)
                <form method="POST" action="{{ route('admin.notifications.read-all') }}">
                    @csrf
                    <x-admin.button type="submit" variant="secondary" size="sm">
                        Đánh dấu tất cả đã đọc ({{ number_format($unreadCount, 0, ',', '.') }})
                    </x-admin.button>
                </form>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    @if (! $tableReady)
        <x-admin.content-card title="Chưa khởi tạo bảng lưu trữ thông báo">
            <div class="bs-ad-card-body">
                <x-admin.empty-state
                    title="Bảng thông báo chưa được áp dụng trên CSDL hiện tại"
                    description="Migration tạo bảng `notifications` đã sẵn sàng. Vui lòng áp dụng migration để bắt đầu lưu trữ thông báo vận hành cá nhân."
                />
            </div>
        </x-admin.content-card>
    @else
        <x-admin.content-card title="Danh sách thông báo" heading-id="admin-notifications-heading">
            <x-slot:headerActions>
                <div class="bs-nt-filter-tabs" role="tablist" aria-label="Lọc trạng thái thông báo">
                    <a
                        href="{{ route('admin.notifications.index', ['filter' => 'all']) }}"
                        class="bs-nt-filter-tab {{ $filter === 'all' ? 'is-active' : '' }}"
                        role="tab"
                        aria-selected="{{ $filter === 'all' ? 'true' : 'false' }}"
                    >
                        Tất cả ({{ number_format($totalCount, 0, ',', '.') }})
                    </a>
                    <a
                        href="{{ route('admin.notifications.index', ['filter' => 'unread']) }}"
                        class="bs-nt-filter-tab {{ $filter === 'unread' ? 'is-active' : '' }}"
                        role="tab"
                        aria-selected="{{ $filter === 'unread' ? 'true' : 'false' }}"
                    >
                        Chưa đọc ({{ number_format($unreadCount, 0, ',', '.') }})
                    </a>
                </div>
            </x-slot:headerActions>

            <div class="bs-ad-card-body">
                @if ($notifications->isEmpty())
                    <x-admin.empty-state
                        :title="$filter === 'unread' ? 'Không có thông báo chưa đọc' : 'Chưa có thông báo nào'"
                        :description="$filter === 'unread' ? 'Bạn đã xem toàn bộ thông báo vận hành mới nhất.' : 'Các sự kiện đơn hàng, vận đơn, thu mua và cảnh báo tồn kho sẽ xuất hiện tại đây khi phát sinh.'"
                    />
                @else
                    <ul class="bs-nt-history-list" role="list">
                        @foreach ($notifications as $item)
                            <li class="bs-nt-history-item {{ $item['is_read'] ? 'is-read' : 'is-unread' }}">
                                <div class="bs-nt-item-icon bs-nt-icon-{{ $item['icon'] }}" aria-hidden="true">
                                    @switch($item['icon'])
                                        @case('cancel')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                                            @break
                                        @case('procurement')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
                                            @break
                                        @case('transfer')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="17 1 21 5 17 9"/><path d="M3 11V9a4 4 0 0 1 4-4h14"/><polyline points="7 23 3 19 7 15"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>
                                            @break
                                        @case('shipment')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                                            @break
                                        @case('payment')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                                            @break
                                        @case('stock')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                                            @break
                                        @case('staff')
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
                                            @break
                                        @default
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>
                                    @endswitch
                                </div>

                                <div class="bs-nt-history-body">
                                    <div class="bs-nt-history-top">
                                        <span class="bs-nt-item-title">{{ $item['title'] }}</span>
                                        @if (! $item['is_read'])
                                            <span class="bs-nt-unread-dot" title="Chưa đọc" aria-label="Chưa đọc"></span>
                                        @endif
                                    </div>
                                    <p class="bs-nt-item-desc">{{ $item['description'] }}</p>
                                    <div class="bs-nt-item-meta">
                                        <span>{{ $item['time_formatted'] }}</span>
                                        @if ($item['reference_code'])
                                            <span aria-hidden="true">·</span>
                                            <span class="bs-nt-ref-chip">{{ $item['reference_code'] }}</span>
                                        @endif
                                    </div>
                                </div>

                                <div class="bs-nt-history-actions">
                                    <form method="POST" action="{{ $item['read_endpoint'] }}">
                                        @csrf
                                        <input type="hidden" name="open" value="1">
                                        <x-admin.button type="submit" variant="secondary" size="sm">
                                            Mở hồ sơ
                                        </x-admin.button>
                                    </form>
                                    @if (! $item['is_read'])
                                        <form method="POST" action="{{ $item['read_endpoint'] }}">
                                            @csrf
                                            <x-admin.button type="submit" variant="ghost" size="sm">
                                                Đánh dấu đã đọc
                                            </x-admin.button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    @if ($notifications->hasPages())
                        <div class="mt-4">
                            {{ $notifications->links('components.pagination') }}
                        </div>
                    @endif
                @endif
            </div>
        </x-admin.content-card>
    @endif
</div>
@endsection
