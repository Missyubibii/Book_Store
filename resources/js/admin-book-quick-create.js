/**
 * Tương tác Thêm nhanh dữ liệu liên quan (Tác giả, Thể loại, Nhà xuất bản, Thẻ mô tả)
 * ngay trên biểu mẫu Tạo mới và Chỉnh sửa Sách (thuần Vanilla JS, không dùng Alpine.js).
 *
 * Luồng xử lý:
 * Click "+ Thêm nhanh" (`[data-quick-create-open]`) -> Mở modal `#book-quick-create-modal`
 * -> Submit AJAX POST JSON (kèm CSRF token) tới route quản trị chuẩn (`CatalogTaxonomyController`)
 * -> 201 Created: Chèn và tự động chọn ngay vào select/checkbox của biểu mẫu sách, đóng modal, hiện thông báo
 * -> 409 Conflict (trùng lặp): Giữ modal mở và cung cấp nút "Chọn mục đã có" để chọn ngay bản ghi hiện có
 * -> 422 Validation Error: Giữ modal mở, hiển thị lỗi ngay cạnh trường nhập và bảo toàn toàn bộ dữ liệu biểu mẫu sách.
 */

const ENTITY_CONFIG = {
    author: {
        title: 'Thêm nhanh tác giả',
        subtitle: 'Tạo hồ sơ tác giả mới và tự động chọn vào tác phẩm hiện tại.',
        nameLabel: 'Tên tác giả',
        placeholder: 'Ví dụ: Nguyễn Nhật Ánh',
        inputName: 'author_ids[]',
        prefix: '',
    },
    category: {
        title: 'Thêm nhanh thể loại',
        subtitle: 'Tạo thể loại sách mới (có thể chọn thể loại cha) và tự động chọn ngay.',
        nameLabel: 'Tên thể loại',
        placeholder: 'Ví dụ: Tiểu thuyết hiện đại',
        inputName: 'category_ids[]',
        prefix: '',
    },
    publisher: {
        title: 'Thêm nhanh nhà xuất bản',
        subtitle: 'Tạo hồ sơ nhà xuất bản mới và tự động chọn ngay cho sách.',
        nameLabel: 'Tên nhà xuất bản',
        placeholder: 'Ví dụ: Nhà xuất bản Trẻ',
        inputName: null,
        prefix: '',
    },
    tag: {
        title: 'Thêm nhanh thẻ mô tả',
        subtitle: 'Tạo thẻ chủ đề dùng chung mới và tự động gắn cho tác phẩm.',
        nameLabel: 'Tên thẻ mô tả',
        placeholder: 'Ví dụ: Kinh điển, Kỹ năng sống',
        inputName: 'tag_ids[]',
        prefix: '#',
    },
};

export const initAdminBookQuickCreate = (root = document) => {
    const modal = root.querySelector('#book-quick-create-modal');
    const form = modal?.querySelector('[data-quick-create-form]');
    if (!modal || !form || form.dataset.bsQuickCreateBound === '1') {
        return;
    }
    form.dataset.bsQuickCreateBound = '1';

    const titleEl = modal.querySelector('#book-quick-create-modal-title');
    const subtitleEl = form.querySelector('[data-quick-create-subtitle]');
    const nameLabelEl = form.querySelector('[data-quick-create-name-label]');
    const nameInput = form.querySelector('[data-quick-create-name]');
    const parentWrap = form.querySelector('[data-quick-create-parent-wrap]');
    const parentSelect = form.querySelector('[data-quick-create-parent]');
    const tagHint = form.querySelector('[data-quick-create-tag-hint]');
    const duplicateBox = form.querySelector('[data-quick-create-duplicate]');
    const duplicateMsg = form.querySelector('[data-quick-create-duplicate-msg]');
    const useExistingBtn = form.querySelector('[data-quick-create-use-existing]');
    const submitBtn = form.querySelector('[data-quick-create-submit]');
    const cancelBtn = form.querySelector('[data-quick-create-cancel]');
    const toastEl = root.querySelector('[data-quick-create-toast]');

    const errorEls = {
        name: form.querySelector('[data-quick-create-error="name"]'),
        parent_id: form.querySelector('[data-quick-create-error="parent_id"]'),
        general: form.querySelector('[data-quick-create-error="general"]'),
    };

    let activeType = null;
    let activeTrigger = null;
    let pendingExistingItem = null;
    let isSubmitting = false;
    let toastTimer = null;

    const getCsrfToken = () =>
        document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ||
        form.querySelector('input[name="_token"]')?.value ||
        '';

    const showToast = (message) => {
        if (!toastEl || !message) {
            return;
        }
        toastEl.textContent = message;
        toastEl.classList.remove('bs-hidden');
        if (toastTimer) {
            window.clearTimeout(toastTimer);
        }
        toastTimer = window.setTimeout(() => {
            toastEl.classList.add('bs-hidden');
        }, 4500);
    };

    const clearFeedback = () => {
        Object.values(errorEls).forEach((el) => {
            if (!el) return;
            el.textContent = '';
            el.classList.add('bs-hidden');
        });
        nameInput?.classList.remove('bs-ad-input-error');
        parentSelect?.classList.remove('bs-ad-input-error');
        duplicateBox?.classList.add('bs-hidden');
        pendingExistingItem = null;
    };

    const showFieldError = (field, message) => {
        const el = errorEls[field] || errorEls.general;
        if (el) {
            el.textContent = message;
            el.classList.remove('bs-hidden');
        }
        if (field === 'name') {
            nameInput?.classList.add('bs-ad-input-error');
        }
        if (field === 'parent_id') {
            parentSelect?.classList.add('bs-ad-input-error');
        }
    };

    const closeModal = () => {
        modal.classList.add('bs-hidden');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        isSubmitting = false;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.removeAttribute('aria-busy');
        }
        if (activeTrigger && typeof activeTrigger.focus === 'function') {
            activeTrigger.focus();
        }
    };

    const openModal = (type, triggerEl) => {
        const cfg = ENTITY_CONFIG[type];
        if (!cfg) {
            return;
        }
        activeType = type;
        activeTrigger = triggerEl;
        clearFeedback();
        form.reset();

        if (titleEl) titleEl.textContent = cfg.title;
        if (subtitleEl) subtitleEl.textContent = cfg.subtitle;
        if (nameLabelEl) nameLabelEl.textContent = cfg.nameLabel;
        if (nameInput) nameInput.placeholder = cfg.placeholder;

        parentWrap?.classList.toggle('bs-hidden', type !== 'category');
        tagHint?.classList.toggle('bs-hidden', type !== 'tag');

        modal.classList.remove('bs-hidden');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        window.requestAnimationFrame(() => {
            nameInput?.focus();
        });
    };

    const selectItemInBookForm = (type, item) => {
        if (!item || !item.id) {
            return;
        }
        const idStr = String(item.id);
        const cfg = ENTITY_CONFIG[type];

        if (type === 'publisher') {
            const select = root.querySelector('[data-quick-create-select="publisher"]');
            if (!select) return;
            let opt = Array.from(select.options).find((o) => o.value === idStr);
            if (!opt) {
                opt = document.createElement('option');
                opt.value = idStr;
                opt.textContent = item.name;
                select.appendChild(opt);
            }
            select.value = idStr;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }

        const list = root.querySelector(`[data-quick-create-list="${type}"]`);
        const box = root.querySelector(`[data-quick-create-box="${type}"]`);
        const empty = root.querySelector(`[data-quick-create-empty="${type}"]`);
        if (!list) return;

        empty?.classList.add('bs-hidden');
        box?.classList.remove('bs-hidden');

        let existingCheckbox = list.querySelector(`input[type="checkbox"][value="${CSS.escape(idStr)}"]`);
        if (existingCheckbox) {
            existingCheckbox.checked = true;
            existingCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
            existingCheckbox.closest('.bs-ad-checklist-item')?.scrollIntoView({ block: 'nearest' });
        } else {
            const label = document.createElement('label');
            label.className = 'bs-ad-checklist-item';

            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.name = cfg.inputName;
            checkbox.value = idStr;
            checkbox.checked = true;

            const span = document.createElement('span');
            span.textContent = `${cfg.prefix}${item.name}`;

            label.appendChild(checkbox);
            label.appendChild(span);
            list.prepend(label);
            label.scrollIntoView({ block: 'nearest' });
        }

        // Cập nhật luôn danh sách chọn "Thể loại cha" trong modal khi vừa thêm thể loại mới
        if (type === 'category' && parentSelect) {
            const hasOpt = Array.from(parentSelect.options).some((o) => o.value === idStr);
            if (!hasOpt) {
                const opt = document.createElement('option');
                opt.value = idStr;
                opt.textContent = item.name;
                parentSelect.appendChild(opt);
            }
        }
    };

    root.querySelectorAll('[data-quick-create-open]').forEach((btn) => {
        btn.addEventListener('click', () => {
            openModal(btn.getAttribute('data-quick-create-open'), btn);
        });
    });

    cancelBtn?.addEventListener('click', closeModal);

    useExistingBtn?.addEventListener('click', () => {
        if (!activeType || !pendingExistingItem) {
            return;
        }
        const chosen = pendingExistingItem;
        selectItemInBookForm(activeType, chosen);
        closeModal();
        showToast(`Đã chọn mục hiện có "${chosen.name}".`);
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (isSubmitting || !activeType) {
            return;
        }

        clearFeedback();

        const trimmedName = (nameInput?.value || '').trim();
        if (trimmedName === '') {
            showFieldError('name', 'Vui lòng nhập tên trước khi lưu.');
            nameInput?.focus();
            return;
        }

        const endpoint = form.getAttribute(`data-endpoint-${activeType}`);
        if (!endpoint) {
            showFieldError('general', 'Không tìm thấy điểm cuối xử lý cho mục này.');
            return;
        }

        const payload = { name: trimmedName };
        if (activeType === 'category' && parentSelect && parentSelect.value !== '') {
            payload.parent_id = Number(parentSelect.value);
        }
        if (activeType === 'tag') {
            const selectedCatIds = Array.from(
                root.querySelectorAll('[data-quick-create-list="category"] input[type="checkbox"]:checked')
            )
                .map((cb) => Number(cb.value))
                .filter((id) => Number.isInteger(id) && id > 0);
            if (selectedCatIds.length > 0) {
                payload.category_ids = selectedCatIds;
            }
        }

        isSubmitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
        }

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            const data = await response.json().catch(() => ({}));

            if (response.status === 201 && data.item) {
                selectItemInBookForm(activeType, data.item);
                closeModal();
                showToast(data.message || `Đã thêm và chọn "${data.item.name}".`);
                return;
            }

            if (response.status === 409 && data.existing) {
                pendingExistingItem = data.existing;
                if (duplicateMsg) {
                    duplicateMsg.textContent = data.message || `Mục "${data.existing.name}" đã tồn tại.`;
                }
                duplicateBox?.classList.remove('bs-hidden');
                useExistingBtn?.focus();
                return;
            }

            if (response.status === 422 && data.errors) {
                Object.entries(data.errors).forEach(([field, messages]) => {
                    const firstMsg = Array.isArray(messages) ? messages[0] : String(messages);
                    showFieldError(field, firstMsg);
                });
                nameInput?.focus();
                return;
            }

            showFieldError('general', data.message || 'Không thể lưu lúc này. Vui lòng thử lại.');
        } catch {
            showFieldError('general', 'Lỗi kết nối mạng. Vui lòng kiểm tra và thử lại.');
        } finally {
            isSubmitting = false;
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.removeAttribute('aria-busy');
            }
        }
    });
};
