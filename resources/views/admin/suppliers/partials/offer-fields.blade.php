{{--
    Thành phần trường nhập báo giá nhà cung cấp dùng chung cho:
    1. Trang chi tiết nhà cung cấp (`admin.suppliers.show`)
    2. Hộp thoại so sánh giá nhà cung cấp trên màn hình tạo đơn đặt mua (`admin.procurement.create`)
    Đảm bảo thống nhất tuyệt đối tên trường (`quoted_unit_cost_vnd`, `declared_available_qty`, `lead_time_days`)
    và quy tắc kiểm tra dữ liệu với `SupplierService::upsertOffer()`.
--}}
@php
    $idPrefix = $idPrefix ?? 'offer';
    $useOldValues = (bool) ($useOldValues ?? false);
    $showErrors = (bool) ($showErrors ?? false);
@endphp

<div class="bs-ad-form-grid-3">
    <x-admin.form-field
        label="Đơn giá nhập báo giá (VNĐ)"
        :for="$idPrefix . '-cost'"
        :required="true"
        :error="$showErrors ? $errors->first('quoted_unit_cost_vnd') : null"
    >
        <input
            id="{{ $idPrefix }}-cost"
            name="quoted_unit_cost_vnd"
            type="number"
            min="0"
            max="1000000000"
            step="1"
            required
            value="{{ $useOldValues ? old('quoted_unit_cost_vnd') : '' }}"
            placeholder="VD: 85000"
            class="bs-ad-input {{ $showErrors && $errors->has('quoted_unit_cost_vnd') ? 'bs-ad-input-error' : '' }}"
        >
    </x-admin.form-field>

    <x-admin.form-field
        label="SL khai báo tại NCC"
        :for="$idPrefix . '-qty'"
        :required="true"
        :error="$showErrors ? $errors->first('declared_available_qty') : null"
    >
        <input
            id="{{ $idPrefix }}-qty"
            name="declared_available_qty"
            type="number"
            min="0"
            max="1000000"
            step="1"
            value="{{ $useOldValues ? old('declared_available_qty', 0) : 0 }}"
            required
            class="bs-ad-input {{ $showErrors && $errors->has('declared_available_qty') ? 'bs-ad-input-error' : '' }}"
        >
    </x-admin.form-field>

    <x-admin.form-field
        label="Thời gian giao (ngày)"
        :for="$idPrefix . '-lead-time'"
        :error="$showErrors ? $errors->first('lead_time_days') : null"
    >
        <input
            id="{{ $idPrefix }}-lead-time"
            name="lead_time_days"
            type="number"
            min="0"
            max="365"
            step="1"
            value="{{ $useOldValues ? old('lead_time_days') : '' }}"
            placeholder="VD: 3"
            class="bs-ad-input {{ $showErrors && $errors->has('lead_time_days') ? 'bs-ad-input-error' : '' }}"
        >
    </x-admin.form-field>
</div>
