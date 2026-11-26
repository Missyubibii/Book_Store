{{--
    Tạo mới Bộ sưu tập sách thông minh (Liquid White)
    - Entry point: GET /quan-tri/bo-suu-tap/tao-moi (`admin.collections.create`)
    - Action: POST /quan-tri/bo-suu-tap (`admin.collections.store`)
--}}
@extends('layouts.admin')

@section('title', 'Tạo bộ sưu tập mới — Book_Store')
@section('header_title', 'Tạo bộ sưu tập mới')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Tạo bộ sưu tập mới"
        subtitle="Thiết lập tên, vị trí hiển thị và hình thức tuyển chọn (thủ công, theo quy tắc hoặc đề xuất AI)."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.collections.index') }}">Bộ sưu tập sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Tạo mới</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.collections.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <form method="POST" action="{{ route('admin.collections.store') }}" data-admin-form novalidate>
        @csrf

        <x-admin.form-section title="Thông tin chung" subtitle="Tên hiển thị, đường dẫn tĩnh và vị trí xuất hiện trên cửa hàng.">
            <div class="bs-ad-form-grid">
                <x-admin.form-field label="Tên bộ sưu tập" for="collection-title" :required="true" :error="$errors->first('title')">
                    <input
                        id="collection-title"
                        name="title"
                        type="text"
                        class="bs-ad-input"
                        value="{{ old('title') }}"
                        maxlength="200"
                        required
                        placeholder="Ví dụ: Sách mới nổi bật tháng này"
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Đường dẫn tĩnh (Slug)"
                    for="collection-slug"
                    help="Bỏ trống để hệ thống tự sinh theo tên bộ sưu tập."
                    :error="$errors->first('slug')"
                >
                    <input
                        id="collection-slug"
                        name="slug"
                        type="text"
                        class="bs-ad-input"
                        value="{{ old('slug') }}"
                        maxlength="220"
                        placeholder="sach-moi-noi-bat"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Loại bộ sưu tập" for="collection-type" :required="true" :error="$errors->first('type')">
                    <select id="collection-type" name="type" class="bs-ad-input" required>
                        @foreach ($typeOptions as $typeOption)
                            <option value="{{ $typeOption->value }}" @selected(old('type', 'manual') === $typeOption->value)>
                                {{ $typeOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Vị trí hiển thị" for="collection-placement" :required="true" :error="$errors->first('placement')">
                    <select id="collection-placement" name="placement" class="bs-ad-input" required>
                        @foreach ($placementOptions as $placementOption)
                            <option value="{{ $placementOption->value }}" @selected(old('placement', 'homepage') === $placementOption->value)>
                                {{ $placementOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Độ ưu tiên hiển thị" for="collection-priority" help="Số nhỏ hơn sẽ hiển thị trước." :error="$errors->first('display_priority')">
                    <input
                        id="collection-priority"
                        name="display_priority"
                        type="number"
                        class="bs-ad-input"
                        min="1"
                        max="9999"
                        value="{{ old('display_priority', 100) }}"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Số sách tối đa" for="collection-max-items" help="Từ 1 đến 50 cuốn hiển thị công khai." :error="$errors->first('max_items')">
                    <input
                        id="collection-max-items"
                        name="max_items"
                        type="number"
                        class="bs-ad-input"
                        min="1"
                        max="50"
                        value="{{ old('max_items', 8) }}"
                    >
                </x-admin.form-field>

                <x-admin.form-field label="Chính sách làm mới" for="collection-refresh-policy" :error="$errors->first('refresh_policy')">
                    <select id="collection-refresh-policy" name="refresh_policy" class="bs-ad-input">
                        <option value="manual_review" selected>
                            Luôn tạo đề xuất chờ duyệt trước khi áp dụng (Bắt buộc)
                        </option>
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Trạng thái khởi tạo" for="collection-status" :error="$errors->first('status')">
                    <select id="collection-status" name="status" class="bs-ad-input">
                        @foreach ($statusOptions as $statusOption)
                            <option value="{{ $statusOption->value }}" @selected(old('status', 'draft') === $statusOption->value)>
                                {{ $statusOption->label() }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Mô tả ngắn hiển thị cho độc giả" for="collection-description" :full="true" :error="$errors->first('description')">
                    <textarea
                        id="collection-description"
                        name="description"
                        rows="3"
                        class="bs-ad-input"
                        maxlength="2000"
                        placeholder="Giới thiệu chủ đề hoặc tiêu chí tuyển chọn của bộ sưu tập..."
                    >{{ old('description') }}</textarea>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        <x-admin.form-section
            title="Cấu hình quy tắc tuyển chọn (áp dụng khi chọn loại Theo quy tắc)"
            subtitle="Hệ thống chỉ lọc trên các tác phẩm đã phát hành có phiên bản đang mở bán và luôn tôn trọng sách ghim/loại trừ."
        >
            <div class="bs-ad-form-grid">
                <x-admin.form-field label="Quy tắc chính" for="rule-preset" :error="$errors->first('rule_config.preset')">
                    <select id="rule-preset" name="rule_config[preset]" class="bs-ad-input">
                        @foreach ($rulePresetLabels as $presetKey => $presetLabel)
                            <option value="{{ $presetKey }}" @selected(old('rule_config.preset', 'new_arrivals') === $presetKey)>
                                {{ $presetLabel }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo ngôn ngữ" for="rule-language" :error="$errors->first('rule_config.language')">
                    <select id="rule-language" name="rule_config[language]" class="bs-ad-input">
                        <option value="">Tất cả ngôn ngữ</option>
                        <option value="vi" @selected(old('rule_config.language') === 'vi')>Tiếng Việt (vi)</option>
                        <option value="en" @selected(old('rule_config.language') === 'en')>Tiếng Anh (en)</option>
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo thể loại" for="rule-categories" :error="$errors->first('rule_config.category_ids')">
                    <select id="rule-categories" name="rule_config[category_ids][]" class="bs-ad-input" multiple size="4">
                        @php $oldCatIds = array_map('intval', (array) old('rule_config.category_ids', [])); @endphp
                        @foreach ($categoryOptions as $category)
                            <option value="{{ $category->id }}" @selected(in_array((int) $category->id, $oldCatIds, true))>
                                {{ $category->name }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <x-admin.form-field label="Lọc theo thẻ mô tả" for="rule-tags" :error="$errors->first('rule_config.tag_ids')">
                    <select id="rule-tags" name="rule_config[tag_ids][]" class="bs-ad-input" multiple size="4">
                        @php $oldTagIds = array_map('intval', (array) old('rule_config.tag_ids', [])); @endphp
                        @foreach ($tagOptions as $tag)
                            <option value="{{ $tag->id }}" @selected(in_array((int) $tag->id, $oldTagIds, true))>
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
                            @checked((bool) old('rule_config.featured_only', false))
                        >
                        <span>Chỉ lấy các tác phẩm được đánh dấu nổi bật (`is_featured`)</span>
                    </label>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        <x-admin.form-actions>
            <x-admin.button variant="secondary" :href="route('admin.collections.index')">Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary">Lưu bộ sưu tập</x-admin.button>
        </x-admin.form-actions>
    </form>
</div>
@endsection
