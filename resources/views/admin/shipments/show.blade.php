{{--
    Chi tiết Vận đơn giao hàng vật lý (Admin Shipment Show)
    - Entry point: GET /quan-tri/van-don/{shipment} (`admin.shipments.show`)
    - Hiển thị dòng thời gian thực tế đã ghi nhận trong DB, ảnh chụp người nhận, sản phẩm,
      trạng thái COD/thanh toán tách biệt, phiếu hoàn hàng và bảng thao tác theo trạng thái.
--}}
@extends('layouts.admin')

@section('title', 'Vận đơn '.$shipment->shipment_code.' — Book_Store')
@section('header_title', 'Chi tiết vận đơn')

@section('content')
@php
    $latestPayment = $order->latestPayment;
    $isPreparing = $shipment->status === \App\Enums\ShipmentStatus::Preparing;
    $isInTransit = in_array($shipment->status, [\App\Enums\ShipmentStatus::Dispatched, \App\Enums\ShipmentStatus::InTransit], true);
    $isFailedOrReturning = in_array($shipment->status, [\App\Enums\ShipmentStatus::DeliveryFailed, \App\Enums\ShipmentStatus::ReturnInTransit], true);
    $defaultReceivingBranchId = old('receiving_branch_id', $shipment->branch_id ?? $order->fulfillment_branch_id ?? $order->pickup_branch_id);
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        :title="'Vận đơn '.$shipment->shipment_code"
        :subtitle="'Thuộc đơn hàng '.$order->order_code.' · Tạo lúc '.\App\Support\Formatters::formatDateTime($shipment->created_at)"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.shipments.index') }}">Vận đơn</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $shipment->shipment_code }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.status-badge :variant="$shipment->status->badgeVariant()">
                {{ $shipment->status->label() }}
            </x-admin.status-badge>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.show', $order)">
                Xem đơn {{ $order->order_code }}
            </x-admin.button>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.shipments.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @if ($shipment->status === \App\Enums\ShipmentStatus::DeliveryFailed)
        <div class="bs-fd-notice bs-fd-notice-warning" role="status">
            <strong>Lưu ý tồn kho:</strong>
            Giao hàng thất bại <strong>không tự động hoàn trả tồn kho</strong> khi kiện hàng còn ở ngoài kho.
            Tồn kho sách in chỉ được hoàn về lô FIFO gốc sau khi kho thực hiện kiểm đếm và lập <strong>Phiếu tiếp nhận hàng hoàn</strong> bên dưới.
        </div>
    @endif

    <div class="bs-fd-detail-grid">
        {{-- ==================== LEFT COLUMN: TIMELINE, RECIPIENT, ITEMS, RETURNS ==================== --}}
        <div class="bs-fd-stack">
            {{-- 1. Thông tin vận chuyển & người nhận --}}
            <x-admin.content-card title="Thông tin vận chuyển và người nhận" heading-id="shipment-recipient-heading">
                <div class="bs-ad-card-body bs-fd-stack">
                    <div class="bs-fd-meta-grid">
                        <div class="bs-fd-meta-tile">
                            <span class="bs-fd-meta-tile-label">Người nhận (ảnh chụp)</span>
                            <div class="bs-fd-meta-tile-value">{{ $shipment->recipient_name_snapshot }}</div>
                            <div class="bs-fd-meta-tile-sub">SĐT: {{ $shipment->recipient_phone_snapshot }}</div>
                        </div>

                        <div class="bs-fd-meta-tile">
                            <span class="bs-fd-meta-tile-label">Kho / Chi nhánh xuất</span>
                            <div class="bs-fd-meta-tile-value">{{ $shipment->branch?->name ?? 'Chưa gắn kho xuất' }}</div>
                            @if ($shipment->branch?->code)
                                <div class="bs-fd-meta-tile-sub">Mã kho: {{ $shipment->branch->code }}</div>
                            @endif
                        </div>

                        <div class="bs-fd-meta-tile">
                            <span class="bs-fd-meta-tile-label">Đơn vị vận chuyển</span>
                            <div class="bs-fd-meta-tile-value">{{ $shipment->carrier_name ?? 'Chưa cập nhật' }}</div>
                            <div class="bs-fd-meta-tile-sub">
                                Mã theo dõi: {{ $shipment->tracking_number ?? 'Chưa có mã theo dõi' }}
                            </div>
                        </div>

                        <div class="bs-fd-meta-tile">
                            <span class="bs-fd-meta-tile-label">Đơn hàng liên kết</span>
                            <div class="bs-fd-meta-tile-value">
                                <a href="{{ route('admin.orders.show', $order) }}" class="text-[#1E4D3B] hover:underline">
                                    {{ $order->order_code }}
                                </a>
                            </div>
                            <div class="bs-fd-meta-tile-sub">
                                Trạng thái đơn: {{ $order->status->label() }}
                                @if ($order->latestInvoice)
                                    · <a href="{{ route('admin.invoices.show', $order->latestInvoice) }}" class="text-[#1E4D3B] hover:underline">{{ $order->latestInvoice->invoice_number }}</a>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="bs-fd-meta-tile">
                        <span class="bs-fd-meta-tile-label">Địa chỉ giao hàng (ảnh chụp tại thời điểm tạo vận đơn)</span>
                        <div class="bs-fd-meta-tile-value">
                            {{ $shipment->shipping_address_snapshot ?? 'Không có địa chỉ giao hàng' }}
                        </div>
                        @if ($shipment->notes)
                            <div class="bs-fd-meta-tile-sub">Ghi chú vận đơn: {{ $shipment->notes }}</div>
                        @endif
                    </div>

                    @if ($shipment->failure_reason)
                        <div class="bs-fd-notice bs-fd-notice-danger">
                            <strong>Lý do giao hàng thất bại:</strong> {{ $shipment->failure_reason }}
                            @if ($shipment->failed_at)
                                <div class="text-xs mt-1">Ghi nhận lúc: {{ \App\Support\Formatters::formatDateTime($shipment->failed_at) }}</div>
                            @endif
                        </div>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- 2. Dòng thời gian thực tế đã ghi nhận --}}
            <x-admin.content-card title="Dòng thời gian đã ghi nhận" heading-id="shipment-timeline-heading">
                <x-slot:headerActions>
                    <span class="bs-ad-muted-meta">Chỉ hiển thị dấu mốc thực tế từ hệ thống</span>
                </x-slot:headerActions>

                <div class="bs-ad-card-body">
                    @if ($timelineEvents === [])
                        <p class="text-sm text-[#6E6E73]">Chưa có dấu mốc thời gian nào được ghi nhận.</p>
                    @else
                        <ol class="bs-fd-timeline">
                            @foreach ($timelineEvents as $event)
                                <li class="bs-fd-timeline-item">
                                    <span class="bs-fd-timeline-dot is-{{ $event['tone'] }}" aria-hidden="true"></span>
                                    <div class="bs-fd-timeline-body">
                                        <div class="bs-fd-timeline-head">
                                            <span class="bs-fd-timeline-title">{{ $event['title'] }}</span>
                                            <time class="bs-fd-timeline-time">
                                                {{ \App\Support\Formatters::formatDateTime($event['timestamp']) }}
                                            </time>
                                        </div>
                                        @if (! empty($event['detail']))
                                            <p class="bs-fd-timeline-detail">{{ $event['detail'] }}</p>
                                        @endif
                                        @if (! empty($event['actor']))
                                            <p class="bs-fd-timeline-actor">Thực hiện bởi: {{ $event['actor'] }}</p>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- 3. Danh sách sản phẩm trong đơn hàng --}}
            <x-admin.content-card title="Sản phẩm trong kiện hàng" heading-id="shipment-items-heading">
                <x-slot:headerActions>
                    <span class="bs-ad-muted-meta bs-fd-tabular">{{ $order->items->count() }} dòng sản phẩm</span>
                </x-slot:headerActions>

                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>SẢN PHẨM &amp; PHIÊN BẢN</th>
                            <th>ĐỊNH DẠNG</th>
                            <th class="text-right">SL</th>
                            <th class="text-right">ĐƠN GIÁ</th>
                            <th class="text-right">THÀNH TIỀN</th>
                        </tr>
                    </x-slot:head>

                    @foreach ($order->items as $item)
                        <tr>
                            <td>
                                <div class="bs-ad-branch-cell min-w-0">
                                    <span class="bs-ad-user-name break-words">{{ $item->book_title_snapshot }}</span>
                                    <span class="bs-ad-muted-meta break-words">
                                        {{ $item->edition_label_snapshot }}
                                        @if ($item->sku_snapshot) · SKU: {{ $item->sku_snapshot }} @endif
                                    </span>
                                </div>
                            </td>
                            <td>{{ $item->formatLabel() }}</td>
                            <td class="text-right bs-fd-tabular whitespace-nowrap">{{ (int) $item->quantity }}</td>
                            <td class="text-right bs-fd-tabular whitespace-nowrap">{{ $item->formattedUnitPrice() }}</td>
                            <td class="text-right font-semibold bs-fd-tabular whitespace-nowrap">{{ $item->formattedLineTotal() }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            </x-admin.content-card>

            {{-- 4. Lịch sử phiếu hoàn hàng (nếu có) --}}
            @if ($order->returns->isNotEmpty())
                <x-admin.content-card title="Phiếu tiếp nhận hàng hoàn" heading-id="shipment-returns-heading">
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta bs-fd-tabular">{{ $order->returns->count() }} phiếu hoàn</span>
                    </x-slot:headerActions>

                    <x-admin.data-table>
                        <x-slot:head>
                            <tr>
                                <th>MÃ PHIẾU HOÀN</th>
                                <th>KHO TIẾP NHẬN</th>
                                <th class="text-right">BÁN LẠI ĐƯỢC</th>
                                <th class="text-right">HƯ HỎNG</th>
                                <th>THỜI ĐIỂM &amp; NGƯỜI NHẬN</th>
                                <th>LÝ DO</th>
                            </tr>
                        </x-slot:head>

                        @foreach ($order->returns as $orderReturn)
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name">{{ $orderReturn->return_code }}</span>
                                        <x-admin.status-badge :variant="$orderReturn->status->badgeVariant()">
                                            {{ $orderReturn->status->label() }}
                                        </x-admin.status-badge>
                                    </div>
                                </td>
                                <td>{{ $orderReturn->receivingBranch?->name ?? '—' }}</td>
                                <td class="text-right font-semibold text-[#157F3B] bs-fd-tabular">{{ (int) $orderReturn->sellable_quantity }}</td>
                                <td class="text-right font-semibold text-[#D92D20] bs-fd-tabular">{{ (int) $orderReturn->damaged_quantity }}</td>
                                <td>
                                    <div class="bs-ad-branch-cell bs-fd-tabular">
                                        <span class="text-xs text-[#1D1D1F]">{{ \App\Support\Formatters::formatDateTime($orderReturn->received_at) }}</span>
                                        <span class="bs-ad-muted-meta">{{ $orderReturn->receivedBy?->name ?? 'Hệ thống' }}</span>
                                    </div>
                                </td>
                                <td class="break-words text-xs text-[#48484A]">{{ $orderReturn->reason }}</td>
                            </tr>
                        @endforeach
                    </x-admin.data-table>
                </x-admin.content-card>
            @endif
        </div>

        {{-- ==================== RIGHT COLUMN: COD / PAYMENT & STATE-GATED ACTIONS ==================== --}}
        <div class="bs-fd-stack">
            {{-- 1. Đối soát COD & Trạng thái thanh toán (tách biệt trạng thái vận đơn) --}}
            <x-admin.content-card title="Thu hộ COD và Thanh toán" heading-id="shipment-cod-heading">
                <div class="bs-ad-card-body bs-fd-stack">
                    <div class="bs-fd-cod-box">
                        <div class="bs-fd-cod-row">
                            <span class="text-[#6E6E73]">Số tiền COD trên vận đơn</span>
                            <strong class="text-base text-[#1D1D1F] bs-fd-tabular">{{ $shipment->formattedCodAmount() }}</strong>
                        </div>
                        <div class="bs-fd-cod-row">
                            <span class="text-[#6E6E73]">Phí vận chuyển đơn hàng</span>
                            <span class="font-medium text-[#1D1D1F] bs-fd-tabular">
                                {{ (int) $order->shipping_fee_vnd > 0 ? $order->formattedShippingFee() : 'Miễn phí (0 ₫)' }}
                            </span>
                        </div>
                        <div class="bs-fd-cod-row">
                            <span class="text-[#6E6E73]">Tổng giá trị đơn hàng</span>
                            <span class="font-semibold text-[#1D1D1F] bs-fd-tabular">{{ $order->formattedGrandTotal() }}</span>
                        </div>
                        <div class="bs-fd-cod-row">
                            <span class="text-[#6E6E73]">Phương thức thanh toán</span>
                            <span class="font-medium text-[#1D1D1F]">{{ $order->payment_method->label() }}</span>
                        </div>
                        <div class="bs-fd-cod-row">
                            <span class="text-[#6E6E73]">Trạng thái thanh toán đơn</span>
                            <x-admin.status-badge :variant="$order->payment_status->badgeVariant()">
                                {{ $order->payment_status->label() }}
                            </x-admin.status-badge>
                        </div>
                        @if ($latestPayment)
                            <div class="bs-fd-cod-row">
                                <span class="text-[#6E6E73]">Số tiền đã xác nhận thu</span>
                                <strong class="text-[#157F3B] bs-fd-tabular">{{ $latestPayment->formattedPaidAmount() }}</strong>
                            </div>
                            @if ($latestPayment->confirmed_at)
                                <div class="bs-fd-cod-row">
                                    <span class="text-[#6E6E73]">Xác nhận thu lúc</span>
                                    <span class="text-xs text-[#1D1D1F] bs-fd-tabular">
                                        {{ \App\Support\Formatters::formatDateTime($latestPayment->confirmed_at) }}
                                        @if ($latestPayment->confirmedBy) · {{ $latestPayment->confirmedBy->name }} @endif
                                    </span>
                                </div>
                            @endif
                            @if ($latestPayment->reconciliation_status)
                                <div class="bs-fd-cod-row">
                                    <span class="text-[#6E6E73]">Trạng thái đối soát COD</span>
                                    <span class="text-xs font-medium text-[#1D1D1F]">{{ $latestPayment->reconciliation_status }}</span>
                                </div>
                            @endif
                        @endif
                    </div>

                    <div class="bs-fd-notice bs-fd-notice-info text-xs">
                        Trạng thái giao vận và trạng thái thanh toán hoàn toàn độc lập. Xác nhận <strong>Đã giao</strong> không tự động chuyển đơn hàng sang <strong>Đã thanh toán</strong>; vui lòng xác nhận thu COD tại trang chi tiết đơn hàng.
                    </div>
                </div>
            </x-admin.content-card>

            {{-- 2. Thao tác vận hành theo trạng thái hiện tại --}}
            @if ($isPreparing)
                <x-admin.content-card title="Xác nhận xuất giao vận đơn" heading-id="shipment-dispatch-heading">
                    <div class="bs-ad-card-body">
                        <form
                            method="POST"
                            action="{{ route('admin.shipments.dispatch', $shipment) }}"
                            data-confirm-state
                            data-confirm-title="Xác nhận bàn giao vận đơn"
                            data-confirm-message="Xác nhận bàn giao vận đơn {{ $shipment->shipment_code }} cho đơn vị vận chuyển? Vận đơn sẽ chuyển sang Đã bàn giao vận chuyển và đơn hàng chuyển sang Đang giao hàng."
                            data-confirm-action="Xác nhận xuất giao"
                            data-confirm-variant="primary"
                            class="bs-fd-stack"
                        >
                            @csrf
                            <div class="bs-fd-field">
                                <label for="dispatch-carrier-name" class="bs-fd-label">Đơn vị vận chuyển (tùy chọn)</label>
                                <input
                                    id="dispatch-carrier-name"
                                    type="text"
                                    name="carrier_name"
                                    maxlength="120"
                                    value="{{ old('carrier_name', $shipment->carrier_name) }}"
                                    placeholder="Ví dụ: Giao Hàng Nhanh, Viettel Post..."
                                    class="bs-fd-input"
                                >
                            </div>

                            <div class="bs-fd-field">
                                <label for="dispatch-tracking-number" class="bs-fd-label">Mã theo dõi đối tác (tùy chọn)</label>
                                <input
                                    id="dispatch-tracking-number"
                                    type="text"
                                    name="tracking_number"
                                    maxlength="120"
                                    value="{{ old('tracking_number', $shipment->tracking_number) }}"
                                    placeholder="Ví dụ: GHN-88291029"
                                    class="bs-fd-input"
                                >
                            </div>

                            <div>
                                <x-admin.button type="submit" variant="primary" size="md">
                                    Xác nhận xuất giao
                                </x-admin.button>
                            </div>
                        </form>
                    </div>
                </x-admin.content-card>
            @elseif ($isInTransit)
                <x-admin.content-card title="Cập nhật kết quả giao hàng" heading-id="shipment-delivery-heading">
                    <div class="bs-ad-card-body bs-fd-stack">
                        <form
                            method="POST"
                            action="{{ route('admin.shipments.deliver', $shipment) }}"
                            data-confirm-state
                            data-confirm-title="Xác nhận đã giao thành công"
                            data-confirm-message="Xác nhận vận đơn {{ $shipment->shipment_code }} đã giao thành công đến người nhận? Trạng thái thanh toán COD sẽ không tự động thay đổi."
                            data-confirm-action="Xác nhận đã giao"
                            data-confirm-variant="primary"
                        >
                            @csrf
                            <x-admin.button type="submit" variant="primary" size="md">
                                Xác nhận đã giao hàng thành công
                            </x-admin.button>
                        </form>

                        <hr class="border-[#E5E5EA]">

                        <form
                            method="POST"
                            action="{{ route('admin.shipments.fail', $shipment) }}"
                            data-confirm-state
                            data-confirm-title="Ghi nhận giao hàng thất bại"
                            data-confirm-message="Xác nhận ghi nhận giao hàng thất bại cho vận đơn {{ $shipment->shipment_code }}? Tồn kho sẽ KHÔNG tự động hoàn lại cho đến khi kho tiếp nhận hàng hoàn."
                            data-confirm-action="Ghi nhận thất bại"
                            data-confirm-variant="danger"
                            class="bs-fd-stack"
                        >
                            @csrf
                            <div class="bs-fd-field">
                                <label for="fail-reason" class="bs-fd-label">Lý do giao hàng thất bại (bắt buộc)</label>
                                <textarea
                                    id="fail-reason"
                                    name="reason"
                                    required
                                    maxlength="500"
                                    placeholder="Ví dụ: Không liên lạc được người nhận sau 3 lần gọi, khách từ chối nhận kiện..."
                                    class="bs-fd-textarea"
                                >{{ old('reason') }}</textarea>
                            </div>

                            <div>
                                <x-admin.button type="submit" variant="danger-soft" size="md">
                                    Ghi nhận giao thất bại
                                </x-admin.button>
                            </div>
                        </form>
                    </div>
                </x-admin.content-card>
            @elseif ($isFailedOrReturning && $canReceiveReturn)
                <x-admin.content-card title="Tiếp nhận hàng hoàn về kho" heading-id="shipment-return-receipt-heading">
                    <div class="bs-ad-card-body bs-fd-stack">
                        <div class="bs-fd-notice bs-fd-notice-warning text-xs">
                            Chỉ số lượng <strong>còn bán lại được</strong> mới được cộng lại vào tồn kho khả dụng (theo lô FIFO gốc). Số lượng <strong>hư hỏng</strong> được ghi nhận tách biệt để đối soát, không cộng lại vào tồn bán.
                        </div>

                        <form
                            method="POST"
                            action="{{ route('admin.shipments.receive-return', $order) }}"
                            data-confirm-state
                            data-confirm-title="Xác nhận tiếp nhận hàng hoàn"
                            data-confirm-message="Xác nhận lập phiếu tiếp nhận hàng hoàn cho vận đơn {{ $shipment->shipment_code }}? Chỉ số lượng bán lại được sẽ hoàn về tồn kho FIFO."
                            data-confirm-action="Xác nhận tiếp nhận hoàn kho"
                            data-confirm-variant="primary"
                            data-return-receipt-form
                            data-max-returnable-qty="{{ $remainingReturnableQty }}"
                            class="bs-fd-stack"
                        >
                            @csrf
                            <input type="hidden" name="shipment_id" value="{{ $shipment->id }}">
                            <input type="hidden" name="return_to_shipment" value="1">

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="bs-fd-field">
                                    <label for="return-sellable-qty" class="bs-fd-label">SL bán lại được</label>
                                    <input
                                        id="return-sellable-qty"
                                        type="number"
                                        name="sellable_quantity"
                                        min="0"
                                        max="{{ $remainingReturnableQty }}"
                                        required
                                        value="{{ old('sellable_quantity', $remainingReturnableQty) }}"
                                        data-return-sellable
                                        class="bs-fd-input bs-fd-tabular"
                                    >
                                </div>

                                <div class="bs-fd-field">
                                    <label for="return-damaged-qty" class="bs-fd-label">SL hư hỏng (không cộng tồn)</label>
                                    <input
                                        id="return-damaged-qty"
                                        type="number"
                                        name="damaged_quantity"
                                        min="0"
                                        max="{{ $remainingReturnableQty }}"
                                        required
                                        value="{{ old('damaged_quantity', 0) }}"
                                        data-return-damaged
                                        class="bs-fd-input bs-fd-tabular"
                                    >
                                </div>
                            </div>

                            <div class="bs-fd-return-counter" data-return-counter aria-live="polite">
                                Hạn mức sách in còn có thể tiếp nhận hoàn: {{ $remainingReturnableQty }} / {{ $totalOrderedPrintedQty }} cuốn.
                            </div>

                            @if ($receivingBranches->isNotEmpty())
                                <div class="bs-fd-field">
                                    <label for="return-receiving-branch" class="bs-fd-label">Kho / Chi nhánh tiếp nhận hàng hoàn</label>
                                    <select id="return-receiving-branch" name="receiving_branch_id" class="bs-fd-select">
                                        @foreach ($receivingBranches as $branch)
                                            <option value="{{ $branch->id }}" @selected((string) $defaultReceivingBranchId === (string) $branch->id)>
                                                {{ $branch->name }} ({{ $branch->code }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif

                            <div class="bs-fd-field">
                                <label for="return-reason" class="bs-fd-label">Lý do và biên bản kiểm đếm hoàn hàng (bắt buộc)</label>
                                <textarea
                                    id="return-reason"
                                    name="reason"
                                    required
                                    maxlength="500"
                                    placeholder="Ví dụ: Đã kiểm đếm kiện hàng hoàn từ ĐVVC, sách còn nguyên màng co..."
                                    class="bs-fd-textarea"
                                >{{ old('reason') }}</textarea>
                            </div>

                            <div>
                                <x-admin.button type="submit" variant="primary" size="md">
                                    Lập phiếu tiếp nhận hàng hoàn
                                </x-admin.button>
                            </div>
                        </form>
                    </div>
                </x-admin.content-card>
            @else
                <x-admin.content-card title="Trạng thái xử lý vận đơn" heading-id="shipment-terminal-heading">
                    <div class="bs-ad-card-body">
                        <p class="text-sm text-[#6E6E73] leading-relaxed">
                            Vận đơn hiện đang ở trạng thái <strong class="text-[#1D1D1F]">{{ $shipment->status->label() }}</strong>.
                            Không còn thao tác chuyển trạng thái vận đơn nào khả dụng ở bước này.
                        </p>
                    </div>
                </x-admin.content-card>
            @endif
        </div>
    </div>
</div>
@endsection
