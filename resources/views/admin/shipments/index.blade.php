{{--
    Danh sách Vận đơn giao hàng vật lý (Admin Shipments Index)
    - Entry point: GET /quan-tri/van-don (`admin.shipments.index`)
--}}
@extends('layouts.admin')

@section('title', 'Quản lý vận đơn — Book_Store')
@section('header_title', 'Quản lý vận đơn')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Quản lý vận đơn giao hàng"
        subtitle="Theo dõi bàn giao vận chuyển, xác nhận giao hàng và kiểm soát kiện hàng giao thất bại."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Vận đơn</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                Danh sách đơn hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.content-card title="Bộ lọc vận đơn" heading-id="shipments-filter-heading">
        <form method="GET" action="{{ route('admin.shipments.index') }}" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <div class="md:col-span-6 min-w-0">
                <label for="shipment-search" class="block text-xs font-medium text-[#636366] mb-1">
                    Tìm kiếm (Mã vận đơn, mã theo dõi, mã đơn hàng, người nhận)
                </label>
                <input
                    id="shipment-search"
                    type="search"
                    name="search"
                    value="{{ $filters['search'] ?? '' }}"
                    placeholder="Ví dụ: SHP-2026..., ORD-2026..., GHN..."
                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>
            <div class="md:col-span-3 min-w-0">
                <label for="shipment-status" class="block text-xs font-medium text-[#636366] mb-1">
                    Trạng thái vận đơn
                </label>
                <select
                    id="shipment-status"
                    name="status"
                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
                    <option value="">Tất cả trạng thái</option>
                    @foreach ($statusOptions as $opt)
                        <option value="{{ $opt->value }}" @selected(($filters['status'] ?? '') === $opt->value)>
                            {{ $opt->label() }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="md:col-span-3 flex flex-wrap gap-2">
                <x-admin.button type="submit" variant="primary" size="sm">Lọc vận đơn</x-admin.button>
                <x-admin.button variant="secondary" size="sm" :href="route('admin.shipments.index')">Đặt lại</x-admin.button>
            </div>
        </form>
    </x-admin.content-card>

    <x-admin.content-card title="Danh sách vận đơn" heading-id="shipments-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">Tổng: {{ $shipments->total() }} vận đơn</span>
        </x-slot:headerActions>

        @if ($shipments->isEmpty())
            <p class="text-sm text-[#8E8E93]">Chưa có vận đơn nào khớp bộ lọc hiện tại.</p>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>MÃ VẬN ĐƠN</th>
                        <th>ĐƠN HÀNG &amp; KHO XUẤT</th>
                        <th>NGƯỜI NHẬN</th>
                        <th>ĐVVC / MÃ THEO DÕI</th>
                        <th class="text-right">THU HỘ COD</th>
                        <th>TRẠNG THÁI</th>
                        <th class="text-right">THAO TÁC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($shipments as $shipment)
                        <tr>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <span class="bs-ad-user-name">{{ $shipment->shipment_code }}</span>
                                    <span class="bs-ad-muted-meta">{{ \App\Support\Formatters::formatDateTime($shipment->created_at) }}</span>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    @if ($shipment->order)
                                        <a href="{{ route('admin.orders.show', $shipment->order) }}" class="font-medium text-[#007AFF] hover:underline">
                                            {{ $shipment->order->order_code }}
                                        </a>
                                    @else
                                        <span>—</span>
                                    @endif
                                    <span class="bs-ad-muted-meta break-words">{{ $shipment->branch?->name ?? 'Chưa gắn kho xuất' }}</span>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <span class="bs-ad-user-name break-words">{{ $shipment->recipient_name_snapshot }}</span>
                                    <span class="bs-ad-muted-meta">{{ $shipment->recipient_phone_snapshot }}</span>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <span class="text-xs text-[#1C1C1E] break-words">{{ $shipment->carrier_name ?? 'Chưa cập nhật' }}</span>
                                    @if ($shipment->tracking_number)
                                        <span class="bs-ad-muted-meta">{{ $shipment->tracking_number }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="text-right font-medium text-[#1C1C1E] whitespace-nowrap">
                                {{ $shipment->formattedCodAmount() }}
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$shipment->status->badgeVariant()">
                                    {{ $shipment->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td class="text-right">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    @if ($shipment->status === \App\Enums\ShipmentStatus::Preparing)
                                        <form
                                            method="POST"
                                            action="{{ route('admin.shipments.dispatch', $shipment) }}"
                                            data-confirm-state
                                            data-confirm-title="Bàn giao vận đơn vận chuyển"
                                            data-confirm-message="Xác nhận bàn giao vận đơn {{ $shipment->shipment_code }} cho đơn vị vận chuyển? Trạng thái vận đơn sẽ chuyển sang Đã bàn giao vận chuyển."
                                            data-confirm-action="Xác nhận bàn giao"
                                            data-confirm-variant="primary"
                                        >
                                            @csrf
                                            <x-admin.button type="submit" variant="primary" size="sm">Bàn giao</x-admin.button>
                                        </form>
                                    @elseif (in_array($shipment->status, [\App\Enums\ShipmentStatus::Dispatched, \App\Enums\ShipmentStatus::InTransit], true))
                                        <form
                                            method="POST"
                                            action="{{ route('admin.shipments.deliver', $shipment) }}"
                                            data-confirm-state
                                            data-confirm-title="Xác nhận đã giao vận đơn"
                                            data-confirm-message="Xác nhận vận đơn {{ $shipment->shipment_code }} đã giao thành công tới người nhận?"
                                            data-confirm-action="Xác nhận đã giao"
                                            data-confirm-variant="primary"
                                        >
                                            @csrf
                                            <x-admin.button type="submit" variant="primary" size="sm">Đã giao</x-admin.button>
                                        </form>
                                    @endif
                                    @if ($shipment->order)
                                        <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.show', $shipment->order)">
                                            Chi tiết đơn
                                        </x-admin.button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            @if ($shipments->hasPages())
                <div class="mt-4">
                    {{ $shipments->links() }}
                </div>
            @endif
        @endif
    </x-admin.content-card>
</div>
@endsection
