{{--
    Hộp thoại Thêm nhanh dữ liệu liên quan ngay trên biểu mẫu Tạo/Sửa Sách (Tác giả, Thể loại, Nhà xuất bản, Thẻ mô tả).
    - Đặt NGOÀI thẻ `<form>` chính của sách để không vi phạm cấu trúc HTML lồng form và bảo toàn 100% trạng thái biểu mẫu sách.
    - Tương tác: `resources/js/admin-book-quick-create.js` -> POST JSON tới các route quản trị chuẩn kèm CSRF token.
--}}
<x-admin.modal
    id="book-quick-create-modal"
    title="Thêm nhanh dữ liệu"
    :open="false"
>
    <form
        id="book-quick-create-form"
        class="bs-ad-form-stack"
        data-quick-create-form
        data-endpoint-author="{{ route('admin.catalog.authors.store', [], false) }}"
        data-endpoint-category="{{ route('admin.catalog.categories.store', [], false) }}"
        data-endpoint-publisher="{{ route('admin.catalog.publishers.store', [], false) }}"
        data-endpoint-tag="{{ route('admin.catalog.tags.store', [], false) }}"
        novalidate
    >
        @csrf

        <p class="bs-ad-muted-meta bs-m-0" data-quick-create-subtitle>
            Thêm mới trực tiếp mà không rời khỏi biểu mẫu biên mục sách.
        </p>

        <div class="bs-ad-field">
            <label for="quick-create-name" class="bs-ad-label">
                <span data-quick-create-name-label>Tên mục</span>
                <span class="bs-ad-required-mark" aria-hidden="true">*</span>
            </label>
            <input
                type="text"
                id="quick-create-name"
                name="name"
                class="bs-ad-input"
                maxlength="150"
                autocomplete="off"
                required
                data-quick-create-name
            >
            <p class="bs-ad-field-error bs-hidden" role="alert" data-quick-create-error="name"></p>
        </div>

        <div class="bs-ad-field bs-hidden" data-quick-create-parent-wrap>
            <label for="quick-create-parent" class="bs-ad-label">Thể loại cha (tùy chọn)</label>
            <select
                id="quick-create-parent"
                name="parent_id"
                class="bs-ad-select"
                data-quick-create-parent
            >
                <option value="">Cấp gốc (không có thể loại cha)</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </select>
            <p class="bs-ad-field-error bs-hidden" role="alert" data-quick-create-error="parent_id"></p>
        </div>

        <p class="bs-ad-help bs-hidden" data-quick-create-tag-hint>
            Thẻ mới sẽ tự động liên kết với các thể loại bạn đang chọn trên biểu mẫu sách (nếu có).
        </p>

        <div class="bs-ad-quick-duplicate-box bs-hidden" role="alert" data-quick-create-duplicate>
            <p class="bs-ad-quick-duplicate-msg" data-quick-create-duplicate-msg></p>
            <button
                type="button"
                class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm"
                data-quick-create-use-existing
            >
                Chọn mục đã có
            </button>
        </div>

        <p class="bs-ad-field-error bs-hidden" role="alert" data-quick-create-error="general"></p>

        <div class="bs-ad-quick-modal-actions">
            <button
                type="button"
                class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm"
                data-quick-create-cancel
            >
                Hủy
            </button>
            <button
                type="submit"
                class="bs-ui-btn bs-ui-btn-primary bs-ui-btn-sm"
                data-quick-create-submit
            >
                Lưu và chọn ngay
            </button>
        </div>
    </form>
</x-admin.modal>
