{{--
    Báo cáo Kinh doanh, Tồn kho theo chi nhánh, Mua hàng & Giá vốn FIFO — Book_Store Liquid White
    Entry point: GET /quan-tri/bao-cao-kinh-doanh (`admin.reports.commerce`)
    Data source: CommercialReportController::index (100% số liệu thực từ CSDL, không tạo số liệu giả)
--}}
@extends('layouts.admin')

@section('title', 'Báo cáo kinh doanh & Giá vốn FIFO — Book_Store')
@section('header_title', 'Báo cáo kinh doanh')

@section('content')
<div class="bs-ad-dashboard-canvas space-y-6">
    <x-admin.page-header
        title="Báo cáo kinh doanh &amp; Giá vốn FIFO"
        subtitle="Tổng hợp trung thực từ dữ liệu thực tế đã ghi nhận trong hệ thống. Điều chuyển nội bộ không bao giờ được tính là doanh thu; đơn hàng có lô tồn đầu kỳ chưa xác định giá vốn được tách riêng khỏi lợi nhuận gộp."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Báo cáo kinh doanh</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <a href="{{ route('admin.inventory.index') }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">
                Kho hàng &amp; Lô FIFO
            </a>
            <a href="{{ route('admin.orders.index') }}" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                Danh sách đơn hàng
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- 1. Tóm tắt Đơn hàng, Hóa đơn & Doanh thu COD --}}
    <section aria-labelledby="commerce-kpi-heading" class="space-y-3">
        <h2 id="commerce-kpi-heading" class="text-base font-semibold text-[#1C1C1E]">
            1. Tổng quan Đơn hàng, Hóa đơn &amp; Thu hộ COD
        </h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
            <div class="rounded-2xl border border-[#E5E5EA] bg-white p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Tổng số đơn hàng</div>
                <div class="mt-1 text-2xl font-bold text-[#1C1C1E]">
                    {{ number_format($commerceSummary['total_orders'], 0, ',', '.') }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    Hóa đơn đã phát hành: {{ number_format($commerceSummary['issued_invoices_count'], 0, ',', '.') }} · Đã hủy: {{ number_format($commerceSummary['cancelled_orders_count'], 0, ',', '.') }}
                </div>
            </div>

            <div class="rounded-2xl border border-[#E5E5EA] bg-white p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Tổng giá trị đơn (trừ đơn hủy)</div>
                <div class="mt-1 text-2xl font-bold text-[#1C1C1E]">
                    {{ \App\Support\Formatters::formatVnd($commerceSummary['gross_order_value_vnd']) }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    COD chưa thu: {{ \App\Support\Formatters::formatVnd($commerceSummary['unpaid_cod_value_vnd']) }}
                </div>
            </div>

            <div class="rounded-2xl border border-[#E5E5EA] bg-white p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Doanh thu đã xác nhận thu tiền</div>
                <div class="mt-1 text-2xl font-bold text-[#15803D]">
                    {{ \App\Support\Formatters::formatVnd($commerceSummary['collected_revenue_vnd']) }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    COD đã đối soát: {{ \App\Support\Formatters::formatVnd($commerceSummary['reconciled_cod_vnd']) }} ({{ $commerceSummary['reconciled_cod_count'] }} giao dịch)
                </div>
            </div>

            <div class="rounded-2xl border border-[#E5E5EA] bg-white p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Phiếu tiếp nhận hàng hoàn</div>
                <div class="mt-1 text-2xl font-bold text-[#1C1C1E]">
                    {{ number_format($commerceSummary['returns_count'], 0, ',', '.') }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    Bán lại được: {{ number_format($commerceSummary['return_sellable_units'], 0, ',', '.') }} cuốn · Hư hỏng: {{ number_format($commerceSummary['return_damaged_units'], 0, ',', '.') }} cuốn
                </div>
            </div>
        </div>
    </section>

    {{-- 2. Giá vốn FIFO & Lợi nhuận gộp trung thực --}}
    <x-admin.content-card title="2. Giá vốn hàng bán (FIFO COGS) &amp; Lợi nhuận gộp" heading-id="fifo-cogs-heading">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Doanh thu hàng hóa (đơn xác định giá vốn)</div>
                <div class="mt-1 text-xl font-bold text-[#1C1C1E]">
                    {{ \App\Support\Formatters::formatVnd($commerceSummary['known_cost_subtotal_vnd']) }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    Trên {{ number_format($commerceSummary['known_cost_orders_count'], 0, ',', '.') }} đơn đã thanh toán / hoàn tất có đủ giá vốn FIFO (tổng đơn gồm phí vận chuyển: {{ \App\Support\Formatters::formatVnd($commerceSummary['known_cost_revenue_vnd']) }})
                </div>
            </div>

            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Tổng giá vốn FIFO đã ghi nhận</div>
                <div class="mt-1 text-xl font-bold text-[#1C1C1E]">
                    {{ \App\Support\Formatters::formatVnd($commerceSummary['known_cost_cogs_vnd']) }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    Tính chính xác theo từng phân bổ lô nhập FIFO (`order_item_lot_allocations`).
                </div>
            </div>

            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-4">
                <div class="text-xs font-medium text-[#6E6E73]">Lợi nhuận gộp (chỉ tính đơn xác định giá vốn)</div>
                <div class="mt-1 text-xl font-bold {{ $commerceSummary['gross_profit_vnd'] >= 0 ? 'text-[#15803D]' : 'text-[#DC2626]' }}">
                    {{ \App\Support\Formatters::formatVnd($commerceSummary['gross_profit_vnd']) }}
                </div>
                <div class="mt-1 text-xs text-[#6E6E73]">
                    Không bao gồm phí vận chuyển và không bao gồm điều chuyển nội bộ.
                </div>
            </div>
        </div>

        @if ($commerceSummary['unknown_cost_orders_count'] > 0)
            <div class="mt-4 rounded-xl border border-[#F59E0B]/40 bg-[#FFFBEB] p-4 text-sm text-[#92400E]" role="status">
                <strong>Cảnh báo minh bạch giá vốn:</strong>
                Có <strong>{{ number_format($commerceSummary['unknown_cost_orders_count'], 0, ',', '.') }}</strong> đơn hàng đã thanh toán/hoàn tất
                (tổng giá trị {{ \App\Support\Formatters::formatVnd($commerceSummary['unknown_cost_revenue_vnd']) }})
                có sử dụng lô tồn đầu kỳ chưa xác định giá vốn (`has_unknown_cost = true`).
                Các đơn này được <strong>loại trừ khỏi lợi nhuận gộp</strong> ở trên để không biến hàng chưa rõ giá vốn thành lợi nhuận 0 đồng vốn.
            </div>
        @else
            <p class="mt-4 text-xs text-[#6E6E73]">
                Hiện không có đơn hàng đã thanh toán/hoàn tất nào thiếu giá vốn FIFO (`has_unknown_cost = true`).
            </p>
        @endif
    </x-admin.content-card>

    {{-- 3. Tồn kho theo Kho trung tâm & Chi nhánh --}}
    <x-admin.content-card title="3. Tồn kho theo Kho trung tâm &amp; Chi nhánh" heading-id="stock-by-branch-heading">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-5">
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Kho trung tâm (khả dụng)</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ number_format($stockReport['central_units'], 0, ',', '.') }} cuốn</div>
            </div>
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Các chi nhánh bán lẻ (khả dụng)</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ number_format($stockReport['retail_units_total'], 0, ',', '.') }} cuốn</div>
            </div>
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Hàng đang điều chuyển nội bộ</div>
                <div class="mt-1 text-lg font-bold text-[#B45309]">{{ number_format($stockReport['in_transit_units'], 0, ',', '.') }} cuốn</div>
                <div class="text-[11px] text-[#6E6E73]">Đã hoàn tất {{ number_format($stockReport['completed_transfer_count'], 0, ',', '.') }} phiếu (0₫ doanh thu)</div>
            </div>
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Tồn đầu kỳ chưa phân bổ</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ number_format($stockReport['unallocated_opening_units'], 0, ',', '.') }} cuốn</div>
                <div class="text-[11px] text-[#6E6E73]">Giá trị tồn xác định giá vốn: {{ \App\Support\Formatters::formatVnd($stockReport['known_inventory_value_vnd']) }}</div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left border-collapse">
                <thead>
                    <tr class="border-b border-[#E5E5EA] text-xs uppercase text-[#6E6E73]">
                        <th class="py-2.5 pr-4">Địa điểm</th>
                        <th class="py-2.5 pr-4">Loại hình</th>
                        <th class="py-2.5 pr-4 text-right">Khả dụng</th>
                        <th class="py-2.5 pr-4 text-right">Tổng tồn lô</th>
                        <th class="py-2.5 pr-4 text-right">Giá trị tồn xác định vốn</th>
                        <th class="py-2.5 text-right">Số lượng chưa rõ giá vốn</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#E5E5EA]">
                    @forelse ($stockReport['branch_rows'] as $row)
                        <tr>
                            <td class="py-3 pr-4 font-medium text-[#1C1C1E]">
                                {{ $row['branch']->name }}
                                <span class="text-xs text-[#6E6E73]">({{ $row['branch']->code }})</span>
                            </td>
                            <td class="py-3 pr-4 text-[#6E6E73]">{{ $row['branch']->type->label() }}</td>
                            <td class="py-3 pr-4 text-right font-semibold text-[#1C1C1E]">{{ number_format($row['available_units'], 0, ',', '.') }}</td>
                            <td class="py-3 pr-4 text-right text-[#1C1C1E]">{{ number_format($row['on_hand_units'], 0, ',', '.') }}</td>
                            <td class="py-3 pr-4 text-right text-[#1C1C1E]">{{ \App\Support\Formatters::formatVnd($row['known_value_vnd']) }}</td>
                            <td class="py-3 text-right text-[#6E6E73]">{{ number_format($row['unknown_cost_units'], 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-6 text-center text-[#6E6E73]">Chưa có dữ liệu chi nhánh đang hoạt động.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-admin.content-card>

    {{-- 4. Tổng hợp Mua hàng & Nhà cung cấp --}}
    <x-admin.content-card title="4. Tổng hợp Nhập hàng &amp; Nhà cung cấp" heading-id="procurement-report-heading">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-5">
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Tổng số đơn đặt mua (PO)</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ number_format($procurementReport['total_po_count'], 0, ',', '.') }}</div>
            </div>
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Đơn PO đã nhập kho (một phần / đủ)</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ number_format($procurementReport['received_po_count'], 0, ',', '.') }}</div>
            </div>
            <div class="rounded-xl border border-[#E5E5EA] bg-[#FBFBFD] p-3.5">
                <div class="text-xs text-[#6E6E73]">Tổng giá trị hàng thực nhập</div>
                <div class="mt-1 text-lg font-bold text-[#1C1C1E]">{{ \App\Support\Formatters::formatVnd($procurementReport['received_po_value_vnd']) }}</div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm text-left border-collapse">
                <thead>
                    <tr class="border-b border-[#E5E5EA] text-xs uppercase text-[#6E6E73]">
                        <th class="py-2.5 pr-4">Nhà cung cấp</th>
                        <th class="py-2.5 pr-4 text-right">Số đơn PO</th>
                        <th class="py-2.5 pr-4 text-right">Số cuốn thực nhập</th>
                        <th class="py-2.5 text-right">Tổng giá trị thực nhập</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#E5E5EA]">
                    @forelse ($procurementReport['supplier_rows'] as $row)
                        <tr>
                            <td class="py-3 pr-4 font-medium text-[#1C1C1E]">
                                {{ $row->name }} <span class="text-xs text-[#6E6E73]">({{ $row->code }})</span>
                            </td>
                            <td class="py-3 pr-4 text-right text-[#1C1C1E]">{{ number_format((int) $row->po_count, 0, ',', '.') }}</td>
                            <td class="py-3 pr-4 text-right text-[#1C1C1E]">{{ number_format((int) $row->received_units, 0, ',', '.') }}</td>
                            <td class="py-3 text-right font-semibold text-[#1C1C1E]">{{ \App\Support\Formatters::formatVnd((int) $row->received_value_vnd) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="py-6 text-center text-[#6E6E73]">Chưa có dữ liệu nhà cung cấp hoặc đơn đặt mua.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-admin.content-card>
</div>
@endsection
