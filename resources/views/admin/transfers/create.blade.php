{{--
    Màn hình Tạo Phiếu Điều chuyển Nội bộ (1 chặng qua Kho trung tâm hoặc 2 chặng liên chi nhánh)
    - Entry point: GET /quan-tri/dieu-chuyen-kho/tao-moi (`admin.transfers.create`)
--}}
@extends('layouts.admin')

@section('title', 'Tạo phiếu điều chuyển nội bộ — Book_Store')
@section('header_title', 'Tạo phiếu điều chuyển nội bộ')

@section('content')
<div class="bs-ad-dashboard-canvas" data-transfer-create-page>
    <x-admin.page-header
        title="Tạo phiếu điều chuyển nội bộ"
        subtitle="Bắt buộc tuân thủ quy tắc Kho trung tâm: mọi luồng liên chi nhánh đều đi qua Kho trung tâm thành 2 chặng liên kết"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.transfers.index') }}">Điều chuyển nội bộ</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Tạo mới</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Card 1: Điều chuyển 1 chặng (Kho trung tâm <-> Chi nhánh) --}}
        <x-admin.content-card title="Phiếu 1 chặng (Kho trung tâm ↔ Chi nhánh)" heading-id="single-leg-heading">
            <form method="POST" action="{{ route('admin.transfers.store') }}" class="flex flex-col gap-4">
                @csrf

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="flex flex-col gap-1.5 min-w-0">
                        <label for="single-source-branch" class="text-sm font-medium text-[#1C1C1E]">
                            Kho / Chi nhánh xuất <span class="text-[#D70015]">*</span>
                        </label>
                        <select
                            id="single-source-branch"
                            name="source_branch_id"
                            required
                            class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                        >
                            <option value="">-- Chọn kho xuất --</option>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" @selected((int) old('source_branch_id') === (int) $branch->id)>
                                    {{ $branch->name }} ({{ $branch->isCentralWarehouse() ? 'Kho trung tâm' : 'Chi nhánh' }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="flex flex-col gap-1.5 min-w-0">
                        <label for="single-dest-branch" class="text-sm font-medium text-[#1C1C1E]">
                            Kho / Chi nhánh nhận <span class="text-[#D70015]">*</span>
                        </label>
                        <select
                            id="single-dest-branch"
                            name="destination_branch_id"
                            required
                            class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                        >
                            <option value="">-- Chọn kho nhận --</option>
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}" @selected((int) old('destination_branch_id') === (int) $branch->id)>
                                    {{ $branch->name }} ({{ $branch->isCentralWarehouse() ? 'Kho trung tâm' : 'Chi nhánh' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="single-edition-0" class="text-sm font-medium text-[#1C1C1E]">
                        Phiên bản sách in &amp; Số lượng <span class="text-[#D70015]">*</span>
                    </label>
                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-2">
                        <div class="sm:col-span-8 min-w-0">
                            <select
                                id="single-edition-0"
                                name="items[0][book_edition_id]"
                                required
                                class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                                <option value="">-- Chọn phiên bản sách in --</option>
                                @foreach ($editions as $ed)
                                    <option value="{{ $ed->id }}">
                                        {{ $ed->book?->title ?? 'Tác phẩm #'.$ed->book_id }} — {{ $ed->edition_label }} (SKU: {{ $ed->sku }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="sm:col-span-4 min-w-0">
                            <input
                                type="number"
                                name="items[0][quantity]"
                                min="1"
                                max="100000"
                                value="1"
                                required
                                placeholder="Số lượng"
                                class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                        </div>
                    </div>
                </div>

                @if ($defaultLinkedOrderId)
                    <input type="hidden" name="linked_order_id" value="{{ (int) $defaultLinkedOrderId }}">
                @endif

                <div class="flex flex-col gap-1.5">
                    <label for="single-notes" class="text-sm font-medium text-[#1C1C1E]">Ghi chú điều chuyển</label>
                    <textarea
                        id="single-notes"
                        name="notes"
                        rows="2"
                        maxlength="1000"
                        placeholder="Lý do điều chuyển hoặc ghi chú đóng gói..."
                        class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                    >{{ old('notes') }}</textarea>
                </div>

                <div class="flex justify-end">
                    <x-admin.button type="submit" variant="primary" size="sm">Tạo phiếu 1 chặng</x-admin.button>
                </div>
            </form>
        </x-admin.content-card>

        {{-- Card 2: Điều chuyển 2 chặng liên chi nhánh qua Kho trung tâm --}}
        <x-admin.content-card title="Điều chuyển liên chi nhánh (2 chặng qua Kho trung tâm)" heading-id="two-leg-heading">
            <div class="mb-4 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm text-[#1C1C1E]">
                Hệ thống sẽ tự động tạo 2 phiếu liên kết:
                <strong>Chặng 1</strong> (Chi nhánh xuất → {{ $centralWarehouse?->name ?? 'Kho trung tâm' }})
                và <strong>Chặng 2</strong> ({{ $centralWarehouse?->name ?? 'Kho trung tâm' }} → Chi nhánh nhận).
            </div>

            <form method="POST" action="{{ route('admin.transfers.store-branch-to-branch') }}" class="flex flex-col gap-4">
                @csrf

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="flex flex-col gap-1.5 min-w-0">
                        <label for="b2b-source-branch" class="text-sm font-medium text-[#1C1C1E]">
                            Chi nhánh bán lẻ xuất <span class="text-[#D70015]">*</span>
                        </label>
                        <select
                            id="b2b-source-branch"
                            name="source_branch_id"
                            required
                            class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                        >
                            <option value="">-- Chọn chi nhánh xuất --</option>
                            @foreach ($retailBranches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="flex flex-col gap-1.5 min-w-0">
                        <label for="b2b-dest-branch" class="text-sm font-medium text-[#1C1C1E]">
                            Chi nhánh bán lẻ nhận <span class="text-[#D70015]">*</span>
                        </label>
                        <select
                            id="b2b-dest-branch"
                            name="destination_branch_id"
                            required
                            class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                        >
                            <option value="">-- Chọn chi nhánh nhận --</option>
                            @foreach ($retailBranches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label for="b2b-edition-0" class="text-sm font-medium text-[#1C1C1E]">
                        Phiên bản sách in &amp; Số lượng <span class="text-[#D70015]">*</span>
                    </label>
                    <div class="grid grid-cols-1 sm:grid-cols-12 gap-2">
                        <div class="sm:col-span-8 min-w-0">
                            <select
                                id="b2b-edition-0"
                                name="items[0][book_edition_id]"
                                required
                                class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                                <option value="">-- Chọn phiên bản sách in --</option>
                                @foreach ($editions as $ed)
                                    <option value="{{ $ed->id }}">
                                        {{ $ed->book?->title ?? 'Tác phẩm #'.$ed->book_id }} — {{ $ed->edition_label }} (SKU: {{ $ed->sku }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="sm:col-span-4 min-w-0">
                            <input
                                type="number"
                                name="items[0][quantity]"
                                min="1"
                                max="100000"
                                value="1"
                                required
                                placeholder="Số lượng"
                                class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                            >
                        </div>
                    </div>
                </div>

                @if ($defaultLinkedOrderId)
                    <input type="hidden" name="linked_order_id" value="{{ (int) $defaultLinkedOrderId }}">
                @endif

                <div class="flex flex-col gap-1.5">
                    <label for="b2b-notes" class="text-sm font-medium text-[#1C1C1E]">Ghi chú điều chuyển 2 chặng</label>
                    <textarea
                        id="b2b-notes"
                        name="notes"
                        rows="2"
                        maxlength="1000"
                        placeholder="Ví dụ: Cân đối tồn kho hoặc gom hàng cho đơn khách..."
                        class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                    ></textarea>
                </div>

                <div class="flex justify-end">
                    <x-admin.button type="submit" variant="primary" size="sm" :disabled="$retailBranches->count() < 2 || $centralWarehouse === null">
                        Tạo chuỗi 2 chặng qua Kho trung tâm
                    </x-admin.button>
                </div>
            </form>
        </x-admin.content-card>
    </div>
</div>
@endsection
