{{--
    Danh sách Hóa đơn thương mại nội bộ (Admin Invoices Index)
    - Entry point: GET /quan-tri/hoa-don (`admin.invoices.index`)
    - Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử.
--}}
@extends('layouts.admin')

@section('title', 'Hóa đơn thương mại nội bộ — Book_Store')
@section('header_title', 'Hóa đơn thương mại nội bộ')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Hóa đơn thương mại nội bộ"
        subtitle="Theo dõi, in ấn và quản lý trạng thái hóa đơn thương mại nội bộ phát hành từ đơn hàng vật lý."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Hóa đơn</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                Danh sách đơn hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="p-3.5 rounded-2xl border border-[#E5E5EA] bg-[#FAFAFC] text-xs text-[#636366] leading-relaxed">
        <strong class="text-[#1C1C1E]">Lưu ý pháp lý:</strong>
        Tất cả chứng từ trong mục này là <strong>Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử</strong>.
        Hóa đơn đã phát hành không bị xóa khỏi lịch sử; khi hủy sẽ chuyển sang trạng thái <em>Đã hủy</em> để đối soát.
    </div>

    <x-admin.content-card title="Bộ lọc hóa đơn" heading-id="invoices-filter-heading">
        <form method="GET" action="{{ route('admin.invoices.index') }}" class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <div class="md:col-span-6 min-w-0">
                <label for="invoice-search" class="block text-xs font-medium text-[#636366] mb-1">
                    Tìm kiếm (Số hóa đơn, mã đơn hàng, tên / SĐT khách)
                </label>
                <input
                    id="invoice-search"
                    type="search"
                    name="search"
                    value="{{ $filters['search'] ?? '' }}"
                    placeholder="Ví dụ: INV-2026..., ORD-2026..., Nguyễn Văn A..."
                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>
            <div class="md:col-span-3 min-w-0">
                <label for="invoice-status" class="block text-xs font-medium text-[#636366] mb-1">
                    Trạng thái hóa đơn
                </label>
                <select
                    id="invoice-status"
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
                <x-admin.button type="submit" variant="primary" size="sm">Lọc hóa đơn</x-admin.button>
                <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.index')">Đặt lại</x-admin.button>
            </div>
        </form>
    </x-admin.content-card>

    <x-admin.content-card title="Danh sách hóa đơn" heading-id="invoices-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">Tổng: {{ $invoices->total() }} hóa đơn</span>
        </x-slot:headerActions>

        @if ($invoices->isEmpty())
            <p class="text-sm text-[#8E8E93]">Chưa có hóa đơn thương mại nội bộ nào khớp bộ lọc hiện tại.</p>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>SỐ HÓA ĐƠN</th>
                        <th>MÃ ĐƠN HÀNG</th>
                        <th>KHÁCH HÀNG</th>
                        <th class="text-right">TỔNG TIỀN</th>
                        <th>TRẠNG THÁI</th>
                        <th>PHÁT HÀNH</th>
                        <th class="text-right">THAO TÁC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoices as $invoice)
                        <tr>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <a href="{{ route('admin.invoices.show', $invoice) }}" class="bs-ad-user-name hover:text-[#007AFF]">
                                        {{ $invoice->invoice_number }}
                                    </a>
                                    <span class="bs-ad-muted-meta">Hóa đơn nội bộ</span>
                                </div>
                            </td>
                            <td>
                                @if ($invoice->order)
                                    <a href="{{ route('admin.orders.show', $invoice->order) }}" class="font-medium text-[#007AFF] hover:underline">
                                        {{ $invoice->order->order_code }}
                                    </a>
                                @else
                                    <span class="bs-ad-muted-meta">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <span class="bs-ad-user-name break-words">{{ $invoice->customer_name_snapshot }}</span>
                                    <span class="bs-ad-muted-meta">{{ $invoice->customer_phone_snapshot }}</span>
                                </div>
                            </td>
                            <td class="text-right font-semibold text-[#1C1C1E]">
                                {{ $invoice->formattedGrandTotal() }}
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$invoice->status->badgeVariant()">
                                    {{ $invoice->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <span class="text-xs text-[#1C1C1E]">{{ \App\Support\Formatters::formatDateTime($invoice->issued_at) }}</span>
                                    <span class="bs-ad-muted-meta">{{ $invoice->issuedBy?->name ?? 'Hệ thống' }}</span>
                                </div>
                            </td>
                            <td class="text-right">
                                <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.show', $invoice)">
                                    Xem / In
                                </x-admin.button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            @if ($invoices->hasPages())
                <div class="mt-4">
                    {{ $invoices->links() }}
                </div>
            @endif
        @endif
    </x-admin.content-card>
</div>
@endsection
