{{--
    Màn hình Danh sách Điều chuyển Tồn kho Nội bộ qua Kho trung tâm (Module 08)
    - Entry point: GET /quan-tri/dieu-chuyen-kho (`admin.transfers.index`)
--}}
@extends('layouts.admin')

@section('title', 'Điều chuyển tồn kho nội bộ — Book_Store')
@section('header_title', 'Điều chuyển tồn kho nội bộ')

@section('content')
@php
    $hasActiveFilters = ($filters['search'] ?? '') !== '' || ($filters['status'] ?? '') !== '';
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Điều chuyển tồn kho nội bộ"
        subtitle="Luân chuyển sách in giữa Kho trung tâm và các Chi nhánh bán lẻ, bảo toàn nguồn gốc và giá vốn FIFO"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory.index') }}">Quản lý kho hàng</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Điều chuyển nội bộ</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="primary" size="sm" :href="route('admin.transfers.create')">
                <span>+ Tạo phiếu điều chuyển</span>
            </x-admin.button>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index')">
                <span>Quay lại kho hàng</span>
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng phiếu điều chuyển"
            :value="number_format($transfers->total(), 0, ',', '.')"
            subtext="Tất cả phiếu điều chuyển nội bộ"
            variant="blue"
        />
        <x-admin.kpi-card
            label="Hàng đang vận chuyển"
            :value="number_format((int) ($inTransitUnits ?? 0), 0, ',', '.').' cuốn'"
            subtext="Đã xuất khỏi kho nguồn, chờ kho đích xác nhận"
            variant="amber"
        />
    </div>

    <x-admin.content-card title="Danh sách phiếu điều chuyển" heading-id="transfers-list-heading">
        <x-admin.filter-toolbar :action="route('admin.transfers.index')">
            <x-admin.search-field
                id="transfer-search"
                name="search"
                :value="$filters['search'] ?? ''"
                label="Tìm theo mã phiếu"
                placeholder="Nhập mã phiếu (VD: TRF-...)"
            />

            <x-admin.filter-select id="transfer-status-filter" name="status" label="Trạng thái">
                <option value="">Tất cả trạng thái</option>
                @foreach ($statuses as $st)
                    <option value="{{ $st->value }}" @selected(($filters['status'] ?? '') === $st->value)>
                        {{ $st->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($hasActiveFilters)
                <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($transfers->isEmpty())
            <x-admin.empty-state
                title="Chưa có phiếu điều chuyển nào"
                description="Mọi điều chuyển giữa Kho trung tâm và Chi nhánh bán lẻ (hoặc 2 chặng liên chi nhánh qua Kho trung tâm) sẽ hiển thị tại đây."
            >
                <x-admin.button variant="primary" size="sm" :href="route('admin.transfers.create')">
                    Tạo phiếu điều chuyển đầu tiên
                </x-admin.button>
            </x-admin.empty-state>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>MÃ PHIẾU</th>
                        <th>LUỒNG ĐIỀU CHUYỂN</th>
                        <th>SỐ DÒNG</th>
                        <th>TRẠNG THÁI</th>
                        <th>NGÀY TẠO</th>
                        <th class="bs-ad-th-action">THAO TÁC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($transfers as $transfer)
                        <tr>
                            <td class="whitespace-nowrap">
                                <a href="{{ route('admin.transfers.show', $transfer) }}" class="bs-ad-user-name text-[#007AFF] hover:underline">
                                    {{ $transfer->transfer_code }}
                                </a>
                                @if ($transfer->parentTransfer)
                                    <div class="bs-ad-muted-meta">
                                        Chặng 2 của {{ $transfer->parentTransfer->transfer_code }}
                                    </div>
                                @endif
                                @if ($transfer->linkedOrder)
                                    <div class="bs-ad-muted-meta">
                                        Gom hàng đơn: {{ $transfer->linkedOrder->order_code }}
                                    </div>
                                @endif
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <span class="text-sm font-medium text-[#1C1C1E] break-words">
                                        {{ $transfer->sourceBranch?->name ?? '#'.$transfer->source_branch_id }}
                                        <span class="text-[#8E8E93]" aria-hidden="true">→</span>
                                        {{ $transfer->destinationBranch?->name ?? '#'.$transfer->destination_branch_id }}
                                    </span>
                                    @if ($transfer->notes)
                                        <span class="bs-ad-muted-meta break-words">{{ \Illuminate\Support\Str::limit($transfer->notes, 90) }}</span>
                                    @endif
                                </div>
                            </td>
                            <td class="whitespace-nowrap">
                                {{ number_format((int) $transfer->items_count, 0, ',', '.') }} phiên bản
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$transfer->status->badgeVariant()">
                                    {{ $transfer->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td class="whitespace-nowrap text-sm text-[#6E6E73]">
                                {{ \App\Support\Formatters::formatDateTime($transfer->created_at) }}
                            </td>
                            <td class="bs-ad-td-action">
                                <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.show', $transfer)">
                                    Chi tiết
                                </x-admin.button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            <x-admin.pagination :paginator="$transfers" />
        @endif
    </x-admin.content-card>
</div>
@endsection
