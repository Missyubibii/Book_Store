{{--
    Chi tiết Quản trị Đơn hàng, Thanh toán COD, Lịch sử trạng thái & Nhật ký kiểm toán
    - Entry point: GET /quan-tri/don-hang/{order} (`admin.orders.show`)
    - Chỉ hiển thị các nút chuyển trạng thái hợp lệ với trạng thái hiện tại của đơn hàng.
--}}
@extends('layouts.admin')

@section('title', 'Đơn hàng '.$order->order_code.' — Book_Store')
@section('header_title', 'Chi tiết đơn hàng')

@section('content')
@php
    $canConfirm = $order->status->canTransitionTo(\App\Enums\OrderStatus::Confirmed);
    $canProcess = $order->status->canTransitionTo(\App\Enums\OrderStatus::Processing);
    $canShip = $order->status->canTransitionTo(\App\Enums\OrderStatus::Shipping);
    $canDeliver = $order->status->canTransitionTo(\App\Enums\OrderStatus::Delivered);
    $canDeliveryFailed = $order->status->canTransitionTo(\App\Enums\OrderStatus::DeliveryFailed);
    $canComplete = $order->status->canTransitionTo(\App\Enums\OrderStatus::Completed);
    $canCancel = $order->status->canTransitionTo(\App\Enums\OrderStatus::Cancelled);
    $isPaid = $order->payment_status === \App\Enums\PaymentStatus::Paid;
    $canConfirmCod = $order->payment_status === \App\Enums\PaymentStatus::Unpaid
        && ! in_array($order->status, [\App\Enums\OrderStatus::Cancelled, \App\Enums\OrderStatus::DeliveryFailed], true);
    $latestPayment = $order->latestPayment;
    $canReconcileCod = $isPaid
        && $latestPayment !== null
        && (string) ($latestPayment->reconciliation_status ?? 'pending') !== 'reconciled'
        && \Illuminate\Support\Facades\Route::has('admin.orders.reconcile-cod');
    $isPendingConsolidation = (string) ($order->consolidation_status ?? '') === 'pending_consolidation';
    $orderInvoices = $order->relationLoaded('invoices') ? $order->invoices : collect();
    $activeInvoice = $orderInvoices->firstWhere('status', \App\Enums\InvoiceStatus::Issued);
    $orderShipments = $order->relationLoaded('shipments') ? $order->shipments : collect();
    $orderReturns = $order->relationLoaded('returns') ? $order->returns : collect();
    $branchOptions = $activeBranches ?? collect();
    $linkedTransfers = $linkedTransfers ?? collect();
    $allocationReason = $allocationReason ?? null;
    $responsibleBranch = $order->fulfillmentBranch ?? $order->pickupBranch;
    $fulfillmentWarehouseBranch = $orderShipments->first()?->branch ?? $order->fulfillmentBranch ?? $order->pickupBranch;
    $consolidationLabel = match ((string) ($order->consolidation_status ?? '')) {
        'pending_consolidation' => 'Đang chờ gom hàng qua Kho trung tâm',
        'consolidated' => 'Đã hoàn tất gom hàng',
        default => 'Không cần gom hàng (xuất trực tiếp)',
    };
    $consolidationVariant = match ((string) ($order->consolidation_status ?? '')) {
        'pending_consolidation' => 'warning',
        'consolidated' => 'success',
        default => 'neutral',
    };
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        :title="'Đơn hàng '.$order->order_code"
        :subtitle="'Đặt lúc '.\App\Support\Formatters::formatDateTime($order->placed_at ?? $order->created_at).' · '.$order->fulfillment_method->label()"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.orders.index') }}">Quản lý đơn hàng</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $order->order_code }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.status-badge :variant="$order->status->badgeVariant()" :dot="$order->status === \App\Enums\OrderStatus::Completed">
                {{ $order->status->label() }}
            </x-admin.status-badge>
            <span class="bs-ad-status-badge {{ $order->payment_status->badgeClass() }}">
                {{ $order->payment_status->label() }}
            </span>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. MAIN 2-COLUMN RESPONSIVE GRID ==================== --}}
    <div class="grid grid-cols-1 xl:grid-cols-12 gap-5 min-w-0">
        {{-- CỘT TRÁI: SẢN PHẨM, THANH TOÁN, LỊCH SỬ & NHẬT KÝ --}}
        <div class="xl:col-span-8 flex flex-col gap-5 min-w-0">
            {{-- Danh sách sản phẩm đã chụp bất biến --}}
            <x-admin.content-card title="Sản phẩm trong đơn hàng" heading-id="order-items-heading">
                <x-slot:headerActions>
                    <span class="bs-ad-muted-meta">{{ $order->items->count() }} dòng sản phẩm</span>
                </x-slot:headerActions>

                <x-admin.data-table>
                    <thead>
                        <tr>
                            <th>SẢN PHẨM &amp; PHIÊN BẢN</th>
                            <th>ĐỊNH DẠNG</th>
                            <th>ĐƠN GIÁ</th>
                            <th>SL</th>
                            <th class="text-right">THÀNH TIỀN</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($order->items as $item)
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell min-w-0">
                                        <span class="bs-ad-user-name break-words">{{ $item->book_title_snapshot }}</span>
                                        <span class="bs-ad-muted-meta break-words">
                                            {{ $item->edition_label_snapshot }}
                                            @if ($item->sku_snapshot)
                                                · SKU: {{ $item->sku_snapshot }}
                                            @endif
                                            @if ($item->isbn_snapshot)
                                                · ISBN: {{ $item->isbn_snapshot }}
                                            @endif
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$item->isEbook() ? 'success' : 'info'">
                                        {{ $item->formatLabel() }}
                                    </x-admin.status-badge>
                                </td>
                                <td>{{ $item->formattedUnitPrice() }}</td>
                                <td>{{ $item->quantity }}</td>
                                <td class="text-right font-semibold text-[#1C1C1E]">{{ $item->formattedLineTotal() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-admin.data-table>

                {{-- Bảng tổng kết tài chính nguyên VNĐ --}}
                <div class="mt-4 pt-4 border-t border-[#E5E5EA] flex flex-col items-end gap-1.5 text-sm">
                    <div class="flex justify-between w-full sm:w-80 text-[#636366]">
                        <span>Tạm tính sản phẩm</span>
                        <span>{{ $order->formattedSubtotal() }}</span>
                    </div>
                    <div class="flex justify-between w-full sm:w-80 text-[#636366]">
                        <span>Phí vận chuyển</span>
                        <span>{{ $order->shipping_fee_vnd > 0 ? $order->formattedShippingFee() : 'Miễn phí (0 ₫)' }}</span>
                    </div>
                    @if ($order->discount_vnd > 0)
                        <div class="flex justify-between w-full sm:w-80 text-[#15803D]">
                            <span>Giảm giá</span>
                            <span>-{{ $order->formattedDiscount() }}</span>
                        </div>
                    @endif
                    <div class="flex justify-between w-full sm:w-80 pt-2 mt-1 border-t border-[#E5E5EA] text-base font-semibold text-[#1C1C1E]">
                        <span>Tổng thanh toán</span>
                        <span>{{ $order->formattedGrandTotal() }}</span>
                    </div>
                    @if ($order->cogs_vnd !== null || $order->has_unknown_cost)
                        <div class="flex justify-between w-full sm:w-80 pt-1 text-xs text-[#636366]">
                            <span>Giá vốn FIFO ước tính</span>
                            <span>
                                @if ($order->has_unknown_cost)
                                    Chưa xác định đủ giá vốn lô đầu kỳ
                                @else
                                    {{ \App\Support\Formatters::formatVnd((int) $order->cogs_vnd) }}
                                @endif
                            </span>
                        </div>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- Giao dịch thanh toán & Xác nhận COD --}}
            <x-admin.content-card title="Thanh toán & Thu hộ COD" heading-id="order-payments-heading">
                <x-slot:headerActions>
                    <span class="bs-ad-status-badge {{ $order->payment_status->badgeClass() }}">
                        {{ $order->payment_status->label() }}
                    </span>
                </x-slot:headerActions>

                @if ($order->payments->isEmpty())
                    <p class="text-sm text-[#8E8E93]">Chưa có bản ghi thanh toán cho đơn hàng này.</p>
                @else
                    <x-admin.data-table>
                        <thead>
                            <tr>
                                <th>MÃ GIAO DỊCH</th>
                                <th>PHƯƠNG THỨC</th>
                                <th>PHẢI THU / ĐÃ THU</th>
                                <th>TRẠNG THÁI</th>
                                <th>XÁC NHẬN</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($order->payments as $payment)
                                <tr>
                                    <td>
                                        <div class="bs-ad-branch-cell">
                                            <span class="bs-ad-user-name">{{ $payment->payment_code }}</span>
                                            @if ($payment->collection_reference)
                                                <span class="bs-ad-muted-meta">Biên nhận: {{ $payment->collection_reference }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td>{{ $payment->method->label() }}</td>
                                    <td>
                                        <div class="bs-ad-branch-cell">
                                            <span class="bs-ad-user-name">{{ \App\Support\Formatters::formatVnd((int) $payment->expected_amount_vnd) }}</span>
                                            <span class="bs-ad-muted-meta">Đã thu: {{ \App\Support\Formatters::formatVnd((int) $payment->paid_amount_vnd) }}</span>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="bs-ad-status-badge {{ $payment->status->badgeClass() }}">
                                            {{ $payment->status->label() }}
                                        </span>
                                    </td>
                                    <td>
                                        @if ($payment->confirmed_at)
                                            <div class="bs-ad-branch-cell">
                                                <span class="text-xs text-[#1C1C1E]">{{ $payment->confirmedBy?->name ?? 'Quản trị viên' }}</span>
                                                <span class="bs-ad-muted-meta">{{ \App\Support\Formatters::formatDateTime($payment->confirmed_at) }}</span>
                                            </div>
                                        @else
                                            <span class="bs-ad-muted-meta">Chưa xác nhận</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </x-admin.data-table>
                @endif

                @if ($canConfirmCod)
                    <form
                        method="POST"
                        action="{{ route('admin.orders.confirm-cod', $order) }}"
                        data-confirm-state
                        data-confirm-title="Xác nhận đã thu tiền COD"
                        data-confirm-message="Xác nhận đã thu đủ tiền mặt COD cho đơn hàng {{ $order->order_code }}? Trạng thái thanh toán sẽ chuyển sang Đã thanh toán và được ghi nhận vào nhật ký kiểm toán."
                        data-confirm-action="Xác nhận đã thu COD"
                        data-confirm-variant="primary"
                        class="mt-4 pt-4 border-t border-[#E5E5EA] flex flex-col gap-3"
                    >
                        @csrf
                        <h3 class="text-sm font-semibold text-[#1C1C1E]">Xác nhận đã thu tiền mặt COD</h3>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div class="min-w-0">
                                <label for="cod-collected-amount" class="block text-xs font-medium text-[#636366] mb-1">
                                    Số tiền thực thu (VNĐ)
                                </label>
                                <input
                                    id="cod-collected-amount"
                                    type="number"
                                    name="collected_amount_vnd"
                                    min="0"
                                    step="1"
                                    value="{{ old('collected_amount_vnd', $order->grand_total_vnd) }}"
                                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                                >
                            </div>
                            <div class="min-w-0">
                                <label for="cod-collection-ref" class="block text-xs font-medium text-[#636366] mb-1">
                                    Mã biên nhận / phiếu thu hộ (tùy chọn)
                                </label>
                                <input
                                    id="cod-collection-ref"
                                    type="text"
                                    name="collection_reference"
                                    maxlength="120"
                                    value="{{ old('collection_reference') }}"
                                    placeholder="Ví dụ: COD-2026-001"
                                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                                >
                            </div>
                        </div>
                        <div class="min-w-0">
                            <label for="cod-note" class="block text-xs font-medium text-[#636366] mb-1">
                                Ghi chú thu tiền (tùy chọn)
                            </label>
                            <input
                                id="cod-note"
                                type="text"
                                name="note"
                                maxlength="500"
                                value="{{ old('note') }}"
                                placeholder="Ví dụ: Đã đối soát tiền mặt từ bưu tá."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                        </div>
                        <div>
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Xác nhận đã thu tiền COD ({{ $order->formattedGrandTotal() }})
                            </x-admin.button>
                        </div>
                    </form>
                @endif

                @if ($latestPayment && $latestPayment->status === \App\Enums\PaymentStatus::Paid)
                    <div class="mt-4 pt-4 border-t border-[#E5E5EA] flex flex-col gap-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm font-semibold text-[#1C1C1E]">Đối soát COD</span>
                            @if ((string) ($latestPayment->reconciliation_status ?? 'pending') === 'reconciled')
                                <x-admin.status-badge variant="success">
                                    Đã đối soát ({{ \App\Support\Formatters::formatDateTime($latestPayment->reconciled_at) }})
                                </x-admin.status-badge>
                            @else
                                <x-admin.status-badge variant="warning">Chờ đối soát COD</x-admin.status-badge>
                            @endif
                        </div>

                        @if ($canReconcileCod)
                            <form
                                method="POST"
                                action="{{ route('admin.orders.reconcile-cod', $order) }}"
                                data-confirm-state
                                data-confirm-title="Xác nhận đối soát COD"
                                data-confirm-message="Xác nhận đã đối soát xong khoản thu hộ COD của đơn hàng {{ $order->order_code }} với đơn vị vận chuyển? Trạng thái đối soát sẽ chuyển sang Đã đối soát."
                                data-confirm-action="Xác nhận đối soát"
                                data-confirm-variant="primary"
                                class="flex flex-col sm:flex-row gap-2 items-stretch sm:items-end"
                            >
                                @csrf
                                <div class="flex-1 min-w-0">
                                    <label for="reconcile-cod-note" class="block text-xs font-medium text-[#636366] mb-1">
                                        Ghi chú đối soát COD (tùy chọn)
                                    </label>
                                    <input
                                        id="reconcile-cod-note"
                                        type="text"
                                        name="note"
                                        maxlength="500"
                                        placeholder="Ví dụ: Đã khớp sao kê chuyển khoản từ đơn vị vận chuyển."
                                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                                    >
                                </div>
                                <x-admin.button type="submit" variant="primary" size="sm">
                                    Xác nhận đối soát COD
                                </x-admin.button>
                            </form>
                        @endif
                    </div>
                @endif
            </x-admin.content-card>

            {{-- Hóa đơn thương mại nội bộ --}}
            @if (\Illuminate\Support\Facades\Route::has('admin.invoices.issue'))
                <x-admin.content-card title="Hóa đơn thương mại nội bộ" heading-id="order-invoices-heading">
                    <x-slot:headerActions>
                        @if ($activeInvoice && \Illuminate\Support\Facades\Route::has('admin.invoices.show'))
                            <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.show', $activeInvoice)">
                                Xem / In {{ $activeInvoice->invoice_number }}
                            </x-admin.button>
                        @elseif ($order->status !== \App\Enums\OrderStatus::Cancelled)
                            <form method="POST" action="{{ route('admin.invoices.issue', $order) }}">
                                @csrf
                                <x-admin.button type="submit" variant="primary" size="sm">
                                    Phát hành hóa đơn nội bộ
                                </x-admin.button>
                            </form>
                        @endif
                    </x-slot:headerActions>

                    @if ($orderInvoices->isEmpty())
                        <p class="text-sm text-[#8E8E93]">
                            Chưa có hóa đơn thương mại nội bộ. Hóa đơn sẽ tự động phát hành khi xác nhận đơn hoặc bạn có thể phát hành thủ công.
                        </p>
                    @else
                        <ul class="flex flex-col gap-2.5 text-sm">
                            @foreach ($orderInvoices as $inv)
                                <li class="p-3 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] flex flex-wrap items-center justify-between gap-2">
                                    <div class="min-w-0">
                                        <span class="font-semibold text-[#1C1C1E]">{{ $inv->invoice_number }}</span>
                                        <span class="block text-xs text-[#636366]">
                                            Phát hành: {{ \App\Support\Formatters::formatDateTime($inv->issued_at) }} · {{ $inv->formattedGrandTotal() }}
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <x-admin.status-badge :variant="$inv->status->badgeVariant()">
                                            {{ $inv->status->label() }}
                                        </x-admin.status-badge>
                                        @if (\Illuminate\Support\Facades\Route::has('admin.invoices.show'))
                                            <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.show', $inv)">
                                                Chi tiết
                                            </x-admin.button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-admin.content-card>
            @endif

            {{-- Vận đơn giao hàng & Tiếp nhận hoàn kho --}}
            @if (\Illuminate\Support\Facades\Route::has('admin.shipments.store'))
                <x-admin.content-card title="Vận đơn & Hoàn trả hàng" heading-id="order-shipments-heading">
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">{{ $orderShipments->count() }} vận đơn · {{ $orderReturns->count() }} phiếu hoàn</span>
                    </x-slot:headerActions>

                    @if ($isPendingConsolidation)
                        <div class="p-3.5 rounded-xl border border-[#F59E0B]/40 bg-[#FFFBEB] text-xs text-[#92400E] leading-relaxed mb-4">
                            <strong>Đang chờ gom hàng (pending_consolidation):</strong>
                            Chưa có chi nhánh đơn lẻ nào đủ tồn kho toàn bộ đơn. Vui lòng hoàn tất gom hàng ở khung bên phải trước khi tạo vận đơn hoặc giao hàng.
                        </div>
                    @endif

                    @if ($orderShipments->isNotEmpty())
                        <div class="flex flex-col gap-3 mb-4">
                            @foreach ($orderShipments as $shipment)
                                <div class="p-3.5 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] flex flex-col gap-2">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <span class="font-semibold text-[#1C1C1E]">{{ $shipment->shipment_code }}</span>
                                            <span class="text-xs text-[#636366]">
                                                · Kho xuất: {{ $shipment->branch?->name ?? 'Chưa gắn' }}
                                                @if ($shipment->carrier_name) · {{ $shipment->carrier_name }} @endif
                                                @if ($shipment->tracking_number) · Mã theo dõi: {{ $shipment->tracking_number }} @endif
                                            </span>
                                        </div>
                                        <x-admin.status-badge :variant="$shipment->status->badgeVariant()">
                                            {{ $shipment->status->label() }}
                                        </x-admin.status-badge>
                                    </div>

                                    @if ($shipment->failure_reason)
                                        <p class="text-xs text-[#DC2626] break-words">Lý do giao thất bại: {{ $shipment->failure_reason }}</p>
                                    @endif

                                    <div class="flex flex-wrap gap-2">
                                        @if ($shipment->status === \App\Enums\ShipmentStatus::Preparing && \Illuminate\Support\Facades\Route::has('admin.shipments.dispatch'))
                                            <form
                                                method="POST"
                                                action="{{ route('admin.shipments.dispatch', $shipment) }}"
                                                data-confirm-state
                                                data-confirm-title="Bàn giao vận đơn cho đơn vị vận chuyển"
                                                data-confirm-message="Xác nhận bàn giao vận đơn {{ $shipment->shipment_code }} cho đơn vị vận chuyển? Trạng thái vận đơn sẽ chuyển sang Đã bàn giao vận chuyển."
                                                data-confirm-action="Bàn giao vận chuyển"
                                                data-confirm-variant="primary"
                                                class="flex flex-wrap gap-2 items-center"
                                            >
                                                @csrf
                                                <input
                                                    type="text"
                                                    name="carrier_name"
                                                    value="{{ $shipment->carrier_name }}"
                                                    placeholder="Đơn vị vận chuyển..."
                                                    class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-1.5 text-base text-[#1C1C1E]"
                                                >
                                                <input
                                                    type="text"
                                                    name="tracking_number"
                                                    value="{{ $shipment->tracking_number }}"
                                                    placeholder="Mã vận đơn..."
                                                    class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-1.5 text-base text-[#1C1C1E]"
                                                >
                                                <x-admin.button type="submit" variant="primary" size="sm">Bàn giao vận chuyển</x-admin.button>
                                            </form>
                                        @elseif (in_array($shipment->status, [\App\Enums\ShipmentStatus::Dispatched, \App\Enums\ShipmentStatus::InTransit], true))
                                            @if (\Illuminate\Support\Facades\Route::has('admin.shipments.deliver'))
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
                                                    <x-admin.button type="submit" variant="primary" size="sm">Xác nhận đã giao</x-admin.button>
                                                </form>
                                            @endif
                                            @if (\Illuminate\Support\Facades\Route::has('admin.shipments.fail'))
                                                <form
                                                    method="POST"
                                                    action="{{ route('admin.shipments.fail', $shipment) }}"
                                                    data-confirm-state
                                                    data-confirm-title="Ghi nhận vận đơn giao thất bại"
                                                    data-confirm-message="Xác nhận đánh dấu vận đơn {{ $shipment->shipment_code }} giao hàng thất bại? Kiện hàng sẽ cần tiếp nhận hoàn kho nếu không giao lại."
                                                    data-confirm-action="Xác nhận giao thất bại"
                                                    data-confirm-variant="danger"
                                                    class="flex flex-wrap gap-2 items-center"
                                                >
                                                    @csrf
                                                    <input
                                                        type="text"
                                                        name="reason"
                                                        required
                                                        maxlength="500"
                                                        placeholder="Lý do giao thất bại..."
                                                        class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-1.5 text-base text-[#1C1C1E]"
                                                    >
                                                    <x-admin.button type="submit" variant="danger-soft" size="sm">Giao thất bại</x-admin.button>
                                                </form>
                                            @endif
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if ($order->fulfillment_method === \App\Enums\FulfillmentMethod::BranchPickup)
                        <div class="pt-3 border-t border-[#E5E5EA] text-xs text-[#636366]">
                            Đơn nhận trực tiếp tại chi nhánh không sử dụng vận đơn giao hàng qua đơn vị vận chuyển.
                        </div>
                    @elseif (! $isPendingConsolidation && ! in_array($order->status, [\App\Enums\OrderStatus::Cancelled, \App\Enums\OrderStatus::Completed, \App\Enums\OrderStatus::Delivered], true))
                        <form method="POST" action="{{ route('admin.shipments.store', $order) }}" class="pt-3 border-t border-[#E5E5EA] flex flex-col gap-3">
                            @csrf
                            <h3 class="text-sm font-semibold text-[#1C1C1E]">Tạo vận đơn mới</h3>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <input
                                    type="text"
                                    name="carrier_name"
                                    maxlength="120"
                                    placeholder="Đơn vị vận chuyển (VD: Giao Hàng Nhanh)"
                                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                                >
                                <input
                                    type="text"
                                    name="tracking_number"
                                    maxlength="120"
                                    placeholder="Mã theo dõi vận đơn (tùy chọn)"
                                    class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                                >
                            </div>
                            <div>
                                <x-admin.button type="submit" variant="secondary" size="sm">Khởi tạo vận đơn</x-admin.button>
                            </div>
                        </form>
                    @endif

                    {{-- Danh sách phiếu hoàn kho & biểu mẫu tiếp nhận hàng hoàn --}}
                    @if ($orderReturns->isNotEmpty())
                        <div class="mt-4 pt-4 border-t border-[#E5E5EA] flex flex-col gap-2">
                            <h3 class="text-sm font-semibold text-[#1C1C1E]">Phiếu hoàn hàng đã tiếp nhận</h3>
                            @foreach ($orderReturns as $ret)
                                <div class="p-3 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] text-xs flex flex-col gap-1">
                                    <div class="flex flex-wrap justify-between gap-2">
                                        <strong class="text-[#1C1C1E]">{{ $ret->return_code }}</strong>
                                        <span class="text-[#8E8E93]">{{ \App\Support\Formatters::formatDateTime($ret->received_at) }}</span>
                                    </div>
                                    <div class="text-[#1C1C1E]">
                                        Bán lại được (đã hoàn kho): <strong class="text-[#15803D]">{{ $ret->sellable_quantity }}</strong> ·
                                        Hư hỏng (không cộng tồn bán): <strong class="text-[#DC2626]">{{ $ret->damaged_quantity }}</strong>
                                    </div>
                                    <div class="text-[#636366] break-words">
                                        Kho nhận: {{ $ret->receivingBranch?->name ?? '—' }} · Lý do: {{ $ret->reason }}
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if (\Illuminate\Support\Facades\Route::has('admin.shipments.receive-return') && in_array($order->status, [\App\Enums\OrderStatus::DeliveryFailed, \App\Enums\OrderStatus::Delivered, \App\Enums\OrderStatus::Completed], true))
                        <form
                            method="POST"
                            action="{{ route('admin.shipments.receive-return', $order) }}"
                            data-confirm-state
                            data-confirm-title="Lập phiếu tiếp nhận hàng hoàn về kho"
                            data-confirm-message="Xác nhận tiếp nhận hàng hoàn của đơn hàng {{ $order->order_code }}? Chỉ số lượng bán lại được mới được cộng lại vào tồn kho lô FIFO gốc; hàng hư hỏng được ghi nhận tách biệt."
                            data-confirm-action="Lập phiếu hoàn kho"
                            data-confirm-variant="primary"
                            class="mt-4 pt-4 border-t border-[#E5E5EA] flex flex-col gap-3"
                        >
                            @csrf
                            <h3 class="text-sm font-semibold text-[#1C1C1E]">Tiếp nhận hàng hoàn về kho</h3>
                            <p class="text-xs text-[#636366]">
                                Chỉ số lượng <strong>bán lại được</strong> mới được cộng lại vào tồn kho lô FIFO gốc; hàng hư hỏng được ghi nhận tách biệt.
                            </p>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div class="min-w-0">
                                    <label for="return-sellable-qty" class="block text-xs font-medium text-[#636366] mb-1">SL bán lại được</label>
                                    <input
                                        id="return-sellable-qty"
                                        type="number"
                                        name="sellable_quantity"
                                        min="0"
                                        value="0"
                                        required
                                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                                    >
                                </div>
                                <div class="min-w-0">
                                    <label for="return-damaged-qty" class="block text-xs font-medium text-[#636366] mb-1">SL hư hỏng</label>
                                    <input
                                        id="return-damaged-qty"
                                        type="number"
                                        name="damaged_quantity"
                                        min="0"
                                        value="0"
                                        required
                                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                                    >
                                </div>
                                <div class="min-w-0">
                                    <label for="return-branch" class="block text-xs font-medium text-[#636366] mb-1">Kho tiếp nhận</label>
                                    <select
                                        id="return-branch"
                                        name="receiving_branch_id"
                                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                                    >
                                        @foreach ($branchOptions as $br)
                                            <option value="{{ $br->id }}" @selected($br->id === ($order->fulfillment_branch_id ?? $order->pickup_branch_id))>
                                                {{ $br->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <input
                                type="text"
                                name="reason"
                                required
                                maxlength="500"
                                placeholder="Lý do hoàn hàng / tình trạng kiểm đếm thực tế..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                            >
                            <div>
                                <x-admin.button type="submit" variant="primary" size="sm">Lập phiếu tiếp nhận hoàn kho</x-admin.button>
                            </div>
                        </form>
                    @endif
                </x-admin.content-card>
            @endif

            {{-- Lịch sử trạng thái đơn hàng --}}
            <x-admin.content-card title="Lịch sử trạng thái đơn hàng" heading-id="order-history-heading">
                @if ($order->statusHistories->isEmpty())
                    <p class="text-sm text-[#8E8E93]">Chưa có lịch sử chuyển đổi trạng thái.</p>
                @else
                    <ol class="flex flex-col gap-3">
                        @foreach ($order->statusHistories as $history)
                            <li class="p-3 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] flex flex-col gap-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($history->from_status)
                                            <x-admin.status-badge variant="neutral">{{ $history->from_status->label() }}</x-admin.status-badge>
                                            <span class="text-xs text-[#8E8E93]" aria-hidden="true">→</span>
                                        @endif
                                        <x-admin.status-badge :variant="$history->to_status->badgeVariant()">
                                            {{ $history->to_status->label() }}
                                        </x-admin.status-badge>
                                    </div>
                                    <span class="bs-ad-muted-meta">
                                        {{ \App\Support\Formatters::formatDateTime($history->occurred_at) }}
                                    </span>
                                </div>
                                <div class="text-xs text-[#636366]">
                                    Tác nhân: <strong class="font-medium text-[#1C1C1E]">{{ $history->actor?->name ?? $history->actorTypeLabel() }}</strong>
                                    ({{ $history->actorTypeLabel() }})
                                </div>
                                @if ($history->note)
                                    <p class="text-sm text-[#1C1C1E] break-words">{{ $history->note }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </x-admin.content-card>

            {{-- Biến động tồn kho & Nhật ký kiểm toán gần nhất --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 min-w-0">
                <x-admin.content-card title="Biến động tồn kho" heading-id="order-inventory-heading">
                    @if ($order->inventoryMovements->isEmpty())
                        <p class="text-sm text-[#8E8E93]">Không phát sinh biến động tồn kho vật lý (đơn chỉ gồm eBook).</p>
                    @else
                        <ul class="flex flex-col gap-2.5 text-sm">
                            @foreach ($order->inventoryMovements as $movement)
                                <li class="p-2.5 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] flex flex-col gap-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-medium text-[#1C1C1E] break-words">
                                            {{ $movement->bookEdition?->edition_label ?? 'Phiên bản #'.$movement->book_edition_id }}
                                        </span>
                                        <span class="font-semibold {{ $movement->quantity_delta < 0 ? 'text-[#DC2626]' : 'text-[#15803D]' }}">
                                            {{ $movement->quantity_delta > 0 ? '+'.$movement->quantity_delta : $movement->quantity_delta }}
                                        </span>
                                    </div>
                                    <div class="text-xs text-[#636366]">
                                        {{ $movement->movement_type->label() }} · Tồn kho: {{ $movement->stock_before }} → {{ $movement->stock_after }}
                                    </div>
                                    <div class="text-xs text-[#8E8E93]">
                                        {{ \App\Support\Formatters::formatDateTime($movement->occurred_at) }}
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-admin.content-card>

                <x-admin.content-card title="Nhật ký kiểm toán gần nhất" heading-id="order-audit-heading">
                    @if ($auditLogs->isEmpty())
                        <p class="text-sm text-[#8E8E93]">Chưa có bản ghi kiểm toán nào cho đơn hàng này.</p>
                    @else
                        <ul class="flex flex-col gap-2.5 text-sm">
                            @foreach ($auditLogs as $log)
                                <li class="p-2.5 rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] flex flex-col gap-1">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-medium text-[#1C1C1E]">{{ $log->action->label() }}</span>
                                        <span class="text-xs text-[#8E8E93]">{{ \App\Support\Formatters::formatDateTime($log->occurred_at) }}</span>
                                    </div>
                                    <div class="text-xs text-[#636366]">
                                        Thực hiện bởi: {{ $log->actor?->name ?? 'Hệ thống' }}
                                    </div>
                                    @if ($log->reason)
                                        <p class="text-xs text-[#1C1C1E] break-words">{{ $log->reason }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-admin.content-card>
            </div>
        </div>

        {{-- CỘT PHẢI: THAO TÁC XỬ LÝ & THÔNG TIN NHẬN HÀNG --}}
        <div class="xl:col-span-4 flex flex-col gap-5 min-w-0">
            {{-- Thao tác chuyển trạng thái hợp lệ --}}
            <x-admin.content-card title="Xử lý đơn hàng" heading-id="order-actions-heading">
                <div class="flex flex-col gap-3">
                    @if ($canConfirm)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.confirm', $order) }}"
                            data-confirm-state
                            data-confirm-title="Xác nhận đơn hàng"
                            data-confirm-message="Chuyển đơn hàng {{ $order->order_code }} sang trạng thái Đã xác nhận và ghi nhận vào lịch sử xử lý?"
                            data-confirm-action="Xác nhận đơn hàng"
                            data-confirm-variant="primary"
                            class="flex flex-col gap-2"
                        >
                            @csrf
                            <label for="confirm-note" class="text-xs font-medium text-[#636366]">Ghi chú xác nhận (tùy chọn)</label>
                            <input
                                id="confirm-note"
                                type="text"
                                name="note"
                                maxlength="500"
                                placeholder="Ví dụ: Đã gọi điện xác nhận với khách hàng."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Xác nhận đơn hàng
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canProcess)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.process', $order) }}"
                            data-confirm-state
                            data-confirm-title="Chuyển sang Đang chuẩn bị hàng"
                            data-confirm-message="Chuyển đơn hàng {{ $order->order_code }} sang trạng thái Đang chuẩn bị hàng để đóng gói xuất kho?"
                            data-confirm-action="Bắt đầu chuẩn bị hàng"
                            data-confirm-variant="primary"
                            class="flex flex-col gap-2"
                        >
                            @csrf
                            <input
                                type="text"
                                name="note"
                                maxlength="500"
                                aria-label="Ghi chú chuẩn bị hàng"
                                placeholder="Ghi chú đóng gói (tùy chọn)..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Chuyển sang Đang chuẩn bị hàng
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($isPendingConsolidation && \Illuminate\Support\Facades\Route::has('admin.orders.mark-consolidated'))
                        <form
                            method="POST"
                            action="{{ route('admin.orders.mark-consolidated', $order) }}"
                            data-confirm-state
                            data-confirm-title="Xác nhận đã gom đủ hàng"
                            data-confirm-message="Xác nhận đã gom đủ tồn kho cho đơn hàng {{ $order->order_code }} tại kho xuất đã chọn? Đơn hàng sẽ được mở khóa để tạo vận đơn và giao hàng."
                            data-confirm-action="Xác nhận đã gom đủ"
                            data-confirm-variant="primary"
                            class="p-3 rounded-xl border border-[#F59E0B]/40 bg-[#FFFBEB] flex flex-col gap-2"
                        >
                            @csrf
                            <p class="text-xs font-semibold text-[#92400E]">
                                Đơn đang chờ gom hàng (chặn giao hàng)
                            </p>
                            <label for="consolidation-branch" class="text-xs text-[#92400E]">Chọn kho/chi nhánh xuất hàng sau khi gom đủ:</label>
                            <select
                                id="consolidation-branch"
                                name="fulfillment_branch_id"
                                required
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                            >
                                @foreach ($branchOptions as $br)
                                    <option value="{{ $br->id }}">{{ $br->name }}</option>
                                @endforeach
                            </select>
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Xác nhận đã gom đủ hàng
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canShip)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.ship', $order) }}"
                            data-confirm-state
                            data-confirm-title="Chuyển sang Đang giao hàng"
                            data-confirm-message="Xác nhận chuyển đơn hàng {{ $order->order_code }} sang trạng thái Đang giao hàng?"
                            data-confirm-action="Chuyển Đang giao hàng"
                            data-confirm-variant="primary"
                            class="flex flex-col gap-2"
                        >
                            @csrf
                            <input
                                type="text"
                                name="note"
                                maxlength="500"
                                aria-label="Ghi chú vận chuyển"
                                placeholder="Mã vận đơn / ghi chú giao hàng (tùy chọn)..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Chuyển sang Đang giao hàng
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canDeliver)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.deliver', $order) }}"
                            data-confirm-state
                            data-confirm-title="Đánh dấu đơn hàng Đã giao hàng"
                            data-confirm-message="Xác nhận đơn hàng {{ $order->order_code }} đã được giao thành công tới người nhận?"
                            data-confirm-action="Xác nhận đã giao"
                            data-confirm-variant="primary"
                            class="flex flex-col gap-2"
                        >
                            @csrf
                            <input
                                type="text"
                                name="note"
                                maxlength="500"
                                aria-label="Ghi chú đã giao hàng"
                                placeholder="Ghi chú bàn giao (tùy chọn)..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Đánh dấu Đã giao hàng
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canDeliveryFailed)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.delivery-failed', $order) }}"
                            data-confirm-state
                            data-confirm-title="Ghi nhận giao hàng thất bại"
                            data-confirm-message="Xác nhận chuyển đơn hàng {{ $order->order_code }} sang trạng thái Giao hàng thất bại? Đơn hàng sẽ chuyển sang quy trình xử lý hoàn hàng về kho."
                            data-confirm-action="Xác nhận giao thất bại"
                            data-confirm-variant="danger"
                            class="pt-3 border-t border-[#E5E5EA] flex flex-col gap-2"
                        >
                            @csrf
                            <label for="delivery-failed-reason" class="text-xs font-medium text-[#636366]">Lý do giao thất bại</label>
                            <input
                                id="delivery-failed-reason"
                                type="text"
                                name="reason"
                                maxlength="500"
                                placeholder="Ví dụ: Không liên lạc được người nhận sau 3 lần gọi."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="danger-soft" size="sm">
                                Ghi nhận Giao hàng thất bại
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canComplete)
                        @if ($isPaid)
                            <form
                                method="POST"
                                action="{{ route('admin.orders.complete', $order) }}"
                                data-confirm-state
                                data-confirm-title="Hoàn tất đơn hàng"
                                data-confirm-message="Xác nhận hoàn tất đơn hàng {{ $order->order_code }}? Sau khi hoàn tất, đơn hàng sẽ ở trạng thái kết thúc và không thể chuyển tiếp thêm."
                                data-confirm-action="Hoàn tất đơn hàng"
                                data-confirm-variant="primary"
                                class="flex flex-col gap-2"
                            >
                                @csrf
                                <x-admin.button type="submit" variant="primary" size="sm">
                                    Hoàn tất đơn hàng
                                </x-admin.button>
                            </form>
                        @else
                            <div class="p-3 rounded-xl border border-[#F59E0B]/40 bg-[#FFFBEB] text-xs text-[#92400E] leading-relaxed">
                                Cần xác nhận <strong>Đã thu tiền COD</strong> trước khi chuyển đơn hàng sang trạng thái <strong>Hoàn tất</strong>.
                            </div>
                        @endif
                    @endif

                    @if ($canCancel)
                        <form
                            method="POST"
                            action="{{ route('admin.orders.cancel', $order) }}"
                            data-confirm-state
                            data-confirm-title="Hủy đơn hàng &amp; hoàn kho"
                            data-confirm-message="Xác nhận hủy đơn hàng {{ $order->order_code }}? Tồn kho sách in (nếu đã trừ) sẽ được tự động hoàn trả và trạng thái đơn sẽ chuyển sang Đã hủy."
                            data-confirm-action="Xác nhận hủy đơn"
                            data-confirm-variant="danger"
                            class="pt-3 border-t border-[#E5E5EA] flex flex-col gap-2"
                        >
                            @csrf
                            <label for="cancel-reason" class="text-xs font-medium text-[#636366]">Lý do hủy đơn hàng</label>
                            <input
                                id="cancel-reason"
                                type="text"
                                name="reason"
                                maxlength="500"
                                placeholder="Nhập lý do hủy đơn..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                            <x-admin.button type="submit" variant="danger-soft" size="sm">
                                Hủy đơn hàng &amp; hoàn kho
                            </x-admin.button>
                        </form>
                    @endif

                    @if (! $canConfirm && ! $canProcess && ! $canShip && ! $canDeliver && ! $canDeliveryFailed && ! $canComplete && ! $canCancel)
                        <p class="text-sm text-[#8E8E93]">
                            Đơn hàng đang ở trạng thái kết thúc (<strong>{{ $order->status->label() }}</strong>), không còn bước chuyển tiếp.
                        </p>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- Thông tin phân bổ chi nhánh & gom hàng --}}
            <x-admin.content-card title="Phân bổ chi nhánh và thực hiện đơn" heading-id="order-fulfillment-allocation-heading">
                <div class="bs-ad-card-body">
                    <dl class="flex flex-col gap-2.5 text-sm">
                        <div>
                            <dt class="text-xs text-[#6E6E73]">Hình thức nhận hàng</dt>
                            <dd class="font-medium text-[#1D1D1F]">{{ $order->fulfillment_method->label() }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-[#6E6E73]">Chi nhánh phụ trách đơn</dt>
                            <dd class="font-medium text-[#1D1D1F] break-words">
                                @if ($responsibleBranch)
                                    {{ $responsibleBranch->name }} ({{ $responsibleBranch->code }})
                                @else
                                    <span class="text-[#6E6E73]">Chưa gán (đang chờ gom hàng)</span>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-[#6E6E73]">Kho xuất hàng</dt>
                            <dd class="font-medium text-[#1D1D1F] break-words">
                                @if ($fulfillmentWarehouseBranch)
                                    {{ $fulfillmentWarehouseBranch->name }} ({{ $fulfillmentWarehouseBranch->code }})
                                @else
                                    <span class="text-[#6E6E73]">Chưa xác định kho xuất</span>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-[#6E6E73]">Trạng thái gom hàng</dt>
                            <dd class="mt-1">
                                <x-admin.status-badge :variant="$consolidationVariant">
                                    {{ $consolidationLabel }}
                                </x-admin.status-badge>
                            </dd>
                        </div>
                        @if ($allocationReason)
                            <div>
                                <dt class="text-xs text-[#6E6E73]">Lý do phân bổ</dt>
                                <dd class="text-xs text-[#1D1D1F] leading-relaxed break-words">{{ $allocationReason }}</dd>
                            </div>
                        @endif
                    </dl>

                    @if ($linkedTransfers->isNotEmpty())
                        <div class="mt-4 pt-3 border-t border-[#E5E5EA] flex flex-col gap-2">
                            <div class="text-xs font-semibold text-[#1D1D1F]">
                                Phiếu điều chuyển liên quan ({{ $linkedTransfers->count() }})
                            </div>
                            <ul class="flex flex-col gap-2 text-xs">
                                @foreach ($linkedTransfers as $transfer)
                                    <li class="p-2.5 rounded-xl border border-[#E5E5EA] bg-[#F5F5F7] flex flex-col gap-1">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            @if (\Illuminate\Support\Facades\Route::has('admin.transfers.show'))
                                                <a href="{{ route('admin.transfers.show', $transfer) }}" class="font-semibold text-[#1E4D3B] hover:underline">
                                                    {{ $transfer->transfer_code }}
                                                </a>
                                            @else
                                                <span class="font-semibold text-[#1D1D1F]">{{ $transfer->transfer_code }}</span>
                                            @endif
                                            <x-admin.status-badge :variant="$transfer->status->badgeVariant()">
                                                {{ $transfer->status->label() }}
                                            </x-admin.status-badge>
                                        </div>
                                        <span class="text-[#6E6E73] break-words">
                                            {{ $transfer->sourceBranch?->name ?? '—' }} → {{ $transfer->destinationBranch?->name ?? '—' }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- Thông tin người nhận & giao hàng --}}
            <x-admin.content-card title="Thông tin người nhận" heading-id="order-recipient-heading">
                <dl class="flex flex-col gap-2.5 text-sm">
                    <div>
                        <dt class="text-xs text-[#8E8E93]">Tài khoản đặt hàng</dt>
                        <dd class="font-medium text-[#1C1C1E] break-words">
                            {{ $order->user?->name ?? 'Khách hàng' }}
                            @if ($order->user?->email)
                                <span class="block text-xs text-[#636366] font-normal">{{ $order->user->email }}</span>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[#8E8E93]">Người nhận</dt>
                        <dd class="font-medium text-[#1C1C1E] break-words">{{ $order->recipient_name }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[#8E8E93]">Số điện thoại</dt>
                        <dd class="font-medium text-[#1C1C1E]">{{ $order->recipient_phone }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[#8E8E93]">Hình thức nhận hàng</dt>
                        <dd class="font-medium text-[#1C1C1E]">{{ $order->fulfillment_method->label() }}</dd>
                    </div>
                    @if ($order->fulfillment_method === \App\Enums\FulfillmentMethod::BranchPickup)
                        <div>
                            <dt class="text-xs text-[#8E8E93]">Chi nhánh nhận hàng</dt>
                            <dd class="text-[#1C1C1E] break-words">
                                {{ $order->pickup_branch_name_snapshot ?? $order->pickupBranch?->name ?? '—' }}
                            </dd>
                        </div>
                    @else
                        <div>
                            <dt class="text-xs text-[#8E8E93]">Địa chỉ giao hàng</dt>
                            <dd class="text-[#1C1C1E] break-words">{{ $order->shipping_address ?? '—' }}</dd>
                        </div>
                    @endif
                    @if ($order->delivery_note)
                        <div>
                            <dt class="text-xs text-[#8E8E93]">Ghi chú giao hàng</dt>
                            <dd class="text-[#1C1C1E] break-words">{{ $order->delivery_note }}</dd>
                        </div>
                    @endif
                    @if ($order->cancel_reason)
                        <div>
                            <dt class="text-xs text-[#DC2626]">Lý do hủy / giao thất bại</dt>
                            <dd class="text-[#DC2626] break-words">{{ $order->cancel_reason }}</dd>
                        </div>
                    @endif
                </dl>
            </x-admin.content-card>
        </div>
    </div>
</div>
@endsection
