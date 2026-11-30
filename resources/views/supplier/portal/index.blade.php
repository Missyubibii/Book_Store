{{--
    Cổng Nhà cung cấp (Supplier Portal) — Book_Store Liquid White
    Entry point: GET /cong-nha-cung-cap (`supplier.portal.index`)
    Bảo đảm cách ly dữ liệu: chỉ hiển thị báo giá & đơn đặt mua của nhà cung cấp đang đăng nhập.
--}}
@extends('layouts.storefront')

@section('title', 'Cổng Nhà cung cấp — '.$supplier->name.' — Book_Store')

@section('content')
<div class="mx-auto max-w-6xl px-4 py-8 sm:px-6 lg:px-8 space-y-8">
    <div class="rounded-3xl border border-[#E5E5EA] bg-white p-6 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm font-medium text-[#007AFF]">Cổng đối tác nhà cung cấp Book_Store</p>
                <h1 class="mt-1 text-2xl font-bold text-[#1C1C1E] break-words">{{ $supplier->name }}</h1>
                <p class="mt-1 text-sm text-[#6E6E73]">
                    Mã đối tác: <strong>{{ $supplier->code }}</strong> · Dữ liệu được cách ly riêng cho nhà cung cấp của bạn.
                </p>
            </div>
            <span class="inline-flex items-center rounded-full bg-emerald-50 px-3 py-1 text-sm font-medium text-emerald-700">
                {{ $supplier->status->label() }}
            </span>
        </div>
    </div>

    @if (session('success'))
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">
            {{ session('success') }}
        </div>
    @endif
    @if (session('error'))
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            {{ session('error') }}
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
        {{-- Cập nhật báo giá & số lượng khai báo --}}
        <section class="lg:col-span-5 rounded-3xl border border-[#E5E5EA] bg-white p-6 shadow-sm space-y-4">
            <div>
                <h2 class="text-lg font-semibold text-[#1C1C1E]">Cập nhật báo giá & Tồn khai báo</h2>
                <p class="mt-1 text-sm text-[#6E6E73]">
                    Số lượng khai báo giúp Book_Store lập kế hoạch đặt hàng và không tự động cộng vào kho bán lẻ.
                </p>
            </div>

            <form method="POST" action="{{ route('supplier.portal.offers.update') }}" class="space-y-4">
                @csrf
                <div>
                    <label for="portal-edition" class="block text-sm font-medium text-[#1C1C1E] mb-1">Phiên bản sách in</label>
                    <select id="portal-edition" name="book_edition_id" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                        <option value="">-- Chọn sách --</option>
                        @foreach ($printedEditions as $edition)
                            <option value="{{ $edition->id }}">
                                {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="portal-cost" class="block text-sm font-medium text-[#1C1C1E] mb-1">Đơn giá cung ứng (VNĐ)</label>
                        <input id="portal-cost" name="quoted_unit_cost_vnd" type="number" min="0" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                    <div>
                        <label for="portal-qty" class="block text-sm font-medium text-[#1C1C1E] mb-1">Số lượng sẵn có</label>
                        <input id="portal-qty" name="declared_available_qty" type="number" min="0" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                </div>

                <div>
                    <label for="portal-lead" class="block text-sm font-medium text-[#1C1C1E] mb-1">Thời gian giao hàng dự kiến (ngày)</label>
                    <input id="portal-lead" name="lead_time_days" type="number" min="0" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                </div>

                <button type="submit" class="w-full min-h-[44px] rounded-xl bg-[#007AFF] px-4 py-2.5 text-base font-medium text-white hover:bg-[#0066D6]">
                    Gửi báo giá cập nhật
                </button>
            </form>

            <div class="pt-4 border-t border-[#E5E5EA]">
                <h3 class="text-sm font-semibold text-[#1C1C1E] mb-2">Báo giá hiện tại của bạn ({{ $offers->count() }})</h3>
                @if ($offers->isEmpty())
                    <p class="text-sm text-[#6E6E73]">Bạn chưa gửi báo giá nào.</p>
                @else
                    <ul class="divide-y divide-[#E5E5EA]">
                        @foreach ($offers as $offer)
                            <li class="py-2.5 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm font-medium text-[#1C1C1E] break-words">{{ $offer->bookEdition?->book?->title ?? '—' }}</div>
                                    <div class="text-xs text-[#6E6E73]">{{ $offer->bookEdition?->edition_label }} · SL khai báo: {{ number_format($offer->declared_available_qty, 0, ',', '.') }}</div>
                                </div>
                                <span class="text-sm font-semibold text-[#1C1C1E] whitespace-nowrap">{{ $offer->formattedQuotedCost() }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        {{-- Đơn đặt mua từ Book_Store --}}
        <section class="lg:col-span-7 rounded-3xl border border-[#E5E5EA] bg-white p-6 shadow-sm space-y-4">
            <div>
                <h2 class="text-lg font-semibold text-[#1C1C1E]">Đơn đặt mua hàng từ Book_Store</h2>
                <p class="mt-1 text-sm text-[#6E6E73]">
                    Xác nhận các đơn đặt mua đang chờ phản hồi để Kho trung tâm chuẩn bị lịch nhập kho.
                </p>
            </div>

            @if ($purchaseOrders->isEmpty())
                <p class="text-sm text-[#6E6E73]">Hiện chưa có đơn đặt mua nào được gửi tới nhà cung cấp của bạn.</p>
            @else
                <div class="space-y-4">
                    @foreach ($purchaseOrders as $po)
                        <article class="rounded-2xl border border-[#E5E5EA] p-4 space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <div class="font-semibold text-[#1C1C1E]">{{ $po->po_code }}</div>
                                    <div class="text-xs text-[#6E6E73]">
                                        Kho nhận: {{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }} · Tổng: {{ $po->formattedTotal() }}
                                    </div>
                                </div>
                                <span class="rounded-full bg-[#F5F5F7] px-3 py-1 text-xs font-medium text-[#1C1C1E]">
                                    {{ $po->status->label() }}
                                </span>
                            </div>

                            <ul class="text-sm text-[#3A3A3C] space-y-1">
                                @foreach ($po->items as $item)
                                    <li class="flex justify-between gap-2">
                                        <span class="break-words">{{ $item->book_title_snapshot }} ({{ $item->edition_label_snapshot }})</span>
                                        <span class="whitespace-nowrap font-medium">SL: {{ $item->ordered_quantity }} × {{ $item->formattedUnitCost() }}</span>
                                    </li>
                                @endforeach
                            </ul>

                            @if ($po->status === \App\Enums\PurchaseOrderStatus::Submitted)
                                <form method="POST" action="{{ route('supplier.portal.purchase-orders.confirm', $po) }}" class="pt-2 border-t border-[#E5E5EA] flex flex-col sm:flex-row gap-2">
                                    @csrf
                                    <input
                                        type="text"
                                        name="supplier_note"
                                        placeholder="Ghi chú lịch giao hàng (tùy chọn)..."
                                        class="flex-1 min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                                    >
                                    <button type="submit" class="min-h-[44px] rounded-xl bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700 whitespace-nowrap">
                                        Xác nhận đơn đặt mua
                                    </button>
                                </form>
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    </div>
</div>
@endsection
