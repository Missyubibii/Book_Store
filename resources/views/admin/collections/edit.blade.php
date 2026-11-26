{{--
    Chỉnh sửa cấu hình Bộ sưu tập sách (Liquid White)
    - Entry point: GET /quan-tri/bo-suu-tap/{collection}/chinh-sua (`admin.collections.edit`)
    - Action: PUT /quan-tri/bo-suu-tap/{collection} (`admin.collections.update`)
--}}
@extends('layouts.admin')

@section('title', 'Chỉnh sửa ' . $collection->title . ' — Book_Store')
@section('header_title', 'Chỉnh sửa bộ sưu tập')

@php
    $ruleConfig = is_array($collection->rule_config) ? $collection->rule_config : [];
    $selectedCategoryIds = array_map('intval', (array) old('rule_config.category_ids', $ruleConfig['category_ids'] ?? []));
    $selectedTagIds = array_map('intval', (array) old('rule_config.tag_ids', $ruleConfig['tag_ids'] ?? []));
@endphp

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="'Chỉnh sửa: ' . $collection->title"
        subtitle="Cập nhật tên, đường dẫn, vị trí hiển thị và cấu hình quy tắc tuyển chọn."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.collections.index') }}">Bộ sưu tập sách</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.collections.show', $collection) }}">{{ $collection->title }}</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Chỉnh sửa</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.collections.show', $collection)">
                Quay lại chi tiết
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <form method="POST" action="{{ route('admin.collections.update', $collection) }}" data-admin-form novalidate>
        @csrf
        @method('PUT')

        <x-admin.form-section title="Thông tin chung" subtitle="Mọi thay đổi cấu hình đều được ghi nhận vào Nhật ký Kiểm toán.">
            <div class="bs-ad-form-grid">
                <x-admin.form-field label="Tên bộ sưu tập" for="collection-title" :required="true" :error="$errors->first('title')">
                    <input
                        id="collection-title"
                        name="title"
                        type="text"
                        class="bs-ad-input"
                        value="{{ old('title', $collection->title) }}"
                        maxlength="200"
                        required
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Đường dẫn tĩnh (Slug)" for="collection-slug" :error="$errors->first('slug')">
                    <input
                        id="collection-slug"
                        name="slug"
                        type="text"
                        class="bs-ad-input"
                        value="{{ old('slug', $collection->slug) }}"
                        maxlength="220"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Loại bộ sưu tập" for="collection-type" :required="true" :error="$errors->first('type')">
                    <select id="collection-type" name="type" class="bs-ad-input" required>
                        @foreach ($typeOptions as $typeOption)
                            <option value="{{ $typeOption->value }}" @selected(old('type', $collection->type->value) === $typeOption->value)>
                                {{ $typeOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Vị trí hiển thị" for="collection-placement" :required="true" :error="$errors->first('placement')">
                    <select id="collection-placement" name="placement" class="bs-ad-input" required>
                        @foreach ($placementOptions as $placementOption)
                            <option value="{{ $placementOption->value }}" @selected(old('placement', $collection->placement->value) === $placementOption->value)>
                                {{ $placementOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Độ ưu tiên hiển thị" for="collection-priority" :error="$errors->first('display_priority')">
                    <input
                        id="collection-priority"
                        name="display_priority"
                        type="number"
                        class="bs-ad-input"
                        min="1"
                        max="9999"
                        value="{{ old('display_priority', $collection->display_priority) }}"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Số sách tối đa" for="collection-max-items" :error="$errors->first('max_items')">
                    <input
                        id="collection-max-items"
                        name="max_items"
                        type="number"
                        class="bs-ad-input"
                        min="1"
                        max="50"
                        value="{{ old('max_items', $collection->max_items) }}"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Chính sách làm mới" for="collection-refresh-policy" :error="$errors->first('refresh_policy')">
                    <select id="collection-refresh-policy" name="refresh_policy" class="bs-ad-input">
                        <option value="manual_review" selected>
                            Luôn tạo đề xuất chờ duyệt trước khi áp dụng (Bắt buộc)
                        </option>
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Mô tả ngắn hiển thị cho độc giả" for="collection-description" :full="true" :error="$errors->first('description')">
                    <textarea
                        id="collection-description"
                        name="description"
                        rows="3"
                        class="bs-ad-input"
                        maxlength="2000"
                    >{{ old('description', $collection->description) }}</textarea>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        <x-admin.form-section title="Cấu hình quy tắc tuyển chọn" subtitle="Áp dụng cho bộ sưu tập loại Theo quy tắc tự động.">
            <div class="bs-ad-form-grid">
                <x-admin.form-field label="Quy tắc chính" for="rule-preset" :error="$errors->first('rule_config.preset')">
                    <select id="rule-preset" name="rule_config[preset]" class="bs-ad-input">
                        @foreach ($rulePresetLabels as $presetKey => $presetLabel)
                            <option value="{{ $presetKey }}" @selected(old('rule_config.preset', $ruleConfig['preset'] ?? 'new_arrivals') === $presetKey)>
                                {{ $presetLabel }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo ngôn ngữ" for="rule-language" :error="$errors->first('rule_config.language')">
                    <select id="rule-language" name="rule_config[language]" class="bs-ad-input">
                        <option value="">Tất cả ngôn ngữ</option>
                        <option value="vi" @selected(old('rule_config.language', $ruleConfig['language'] ?? '') === 'vi')>Tiếng Việt (vi)</option>
                        <option value="en" @selected(old('rule_config.language', $ruleConfig['language'] ?? '') === 'en')>Tiếng Anh (en)</option>
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo thể loại" for="rule-categories" :error="$errors->first('rule_config.category_ids')">
                    <select id="rule-categories" name="rule_config[category_ids][]" class="bs-ad-input" multiple size="4">
                        @foreach ($categoryOptions as $category)
                            <option value="{{ $category->id }}" @selected(in_array((int) $category->id, $selectedCategoryIds, true))>
                                {{ $category->name }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo thẻ mô tả" for="rule-tags" :error="$errors->first('rule_config.tag_ids')">
                    <select id="rule-tags" name="rule_config[tag_ids][]" class="bs-ad-input" multiple size="4">
                        @foreach ($tagOptions as $tag)
                            <option value="{{ $tag->id }}" @selected(in_array((int) $tag->id, $selectedTagIds, true))>
                                {{ $tag->name }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Tùy chọn bổ sung" for="rule-featured" :full="true">
                    <label class="bs-ad-check-row">
                        <input
                            id="rule-featured"
                            type="checkbox"
                            name="rule_config[featured_only]"
                            value="1"
                            @checked((bool) old('rule_config.featured_only', $ruleConfig['featured_only'] ?? false))
                        >
                        <span>Chỉ lấy các tác phẩm được đánh dấu nổi bật (`is_featured`)</span>
                    </label>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        <x-admin.form-actions>
            <x-admin.button variant="secondary" :href="route('admin.collections.show', $collection)">Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary">Lưu thay đổi</x-admin.button>
        </x-admin.form-actions>
    </form>
</div>
@endsection
