/**
 * Tương tác Vanilla JS (progressive enhancement, không phụ thuộc Alpine.js)
 * cho trang Chi tiết Sách Quản trị (`/quan-tri/sach/{book}`).
 *
 * Luồng xử lý:
 * Server-rendered Blade HTML (`[data-bd-gallery]`, `[data-bd-collapsible]`)
 * -> `initAdminBookDetail(document)` đọc JSON dữ liệu ảnh ban đầu (`[data-bd-gallery-data]`)
 * -> Xử lý chọn thumbnail, Trước/Tiếp, Lightbox (Escape/ArrowLeft/ArrowRight), kéo-thả/chọn nhiều ảnh,
 *    đặt làm ảnh bìa (`PATCH`), xóa nhanh (`DELETE`) kèm X-CSRF-TOKEN -> cập nhật DOM tức thì + Toast tiếng Việt.
 */

const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const ALLOWED_IMAGE_EXT_RE = /\.(jpe?g|png|webp)$/i;
const MAX_IMAGE_BYTES = 3 * 1024 * 1024;

const isAcceptedImageFile = (file) => {
    if (!file) {
        return false;
    }
    if (file.type && ALLOWED_IMAGE_TYPES.includes(file.type.toLowerCase())) {
        return true;
    }
    // Windows Explorer đôi khi trả về file.type rỗng cho tệp .webp/.jpg kéo-thả
    return (!file.type || file.type === 'application/octet-stream') && ALLOWED_IMAGE_EXT_RE.test(file.name || '');
};

const escapeHtml = (str) => String(str ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');

const initBookGallery = (galleryEl) => {
    if (!galleryEl || galleryEl.dataset.bdGalleryBound === 'true') {
        return;
    }
    galleryEl.dataset.bdGalleryBound = 'true';

    const dataScript = galleryEl.querySelector('[data-bd-gallery-data]');
    let config = {};
    try {
        config = JSON.parse(dataScript?.textContent || '{}');
    } catch {
        config = {};
    }

    const state = {
        images: Array.isArray(config.images) ? config.images : [],
        uploadUrl: config.uploadUrl || '',
        csrfToken: config.csrfToken || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
        bookTitle: config.bookTitle || 'Tác phẩm sách',
        canManage: Boolean(config.canManage),
        activeIndex: 0,
        showAllThumbs: false,
        uploading: false,
        busyImageId: null,
        lightboxOpen: false,
        toastTimer: null,
    };

    const initialCoverIdx = state.images.findIndex((img) => img.is_cover);
    state.activeIndex = initialCoverIdx >= 0 ? initialCoverIdx : 0;

    const stageEl = galleryEl.querySelector('[data-bd-stage]');
    const stageBarEl = galleryEl.querySelector('[data-bd-stage-bar]');
    const thumbsEl = galleryEl.querySelector('[data-bd-thumbs]');
    const toastEl = galleryEl.querySelector('[data-bd-toast]');
    const fileInput = galleryEl.querySelector('[data-bd-file-input]');
    const lightboxEl = galleryEl.querySelector('[data-bd-lightbox]');
    const lightboxImgEl = galleryEl.querySelector('[data-bd-lightbox-img]');
    const lightboxCounterEl = galleryEl.querySelector('[data-bd-lightbox-counter]');
    const lightboxPrevBtn = galleryEl.querySelector('[data-bd-lightbox-prev]');
    const lightboxNextBtn = galleryEl.querySelector('[data-bd-lightbox-next]');
    const lightboxPrimaryBtn = galleryEl.querySelector('[data-bd-lightbox-primary]');
    const lightboxCloseBtn = galleryEl.querySelector('[data-bd-lightbox-close]');

    const getActiveImage = () => {
        if (state.images.length === 0) {
            return null;
        }
        const safeIdx = Math.min(Math.max(0, state.activeIndex), state.images.length - 1);
        state.activeIndex = safeIdx;
        return state.images[safeIdx] || null;
    };

    const showToast = (type, message) => {
        if (!toastEl) {
            return;
        }
        if (state.toastTimer) {
            clearTimeout(state.toastTimer);
        }
        toastEl.textContent = message;
        toastEl.className = `bs-bd-toast ${type === 'error' ? 'bs-bd-toast-error' : 'bs-bd-toast-success'}`;
        toastEl.classList.remove('bs-hidden');
        state.toastTimer = setTimeout(() => {
            toastEl.classList.add('bs-hidden');
        }, 4200);
    };

    const closeLightbox = () => {
        state.lightboxOpen = false;
        if (lightboxEl) {
            lightboxEl.classList.add('bs-hidden');
            lightboxEl.setAttribute('aria-hidden', 'true');
        }
        document.body.style.overflow = '';
    };

    const syncLightbox = () => {
        if (!lightboxEl) {
            return;
        }
        const active = getActiveImage();
        if (!active || !state.lightboxOpen) {
            lightboxEl.classList.add('bs-hidden');
            lightboxEl.setAttribute('aria-hidden', 'true');
            return;
        }
        if (lightboxImgEl) {
            lightboxImgEl.src = active.url;
            lightboxImgEl.alt = active.alt || state.bookTitle;
        }
        if (lightboxCounterEl) {
            lightboxCounterEl.textContent = `Ảnh ${state.activeIndex + 1} / ${state.images.length}`;
        }
        const hasMultiple = state.images.length > 1;
        lightboxPrevBtn?.classList.toggle('bs-hidden', !hasMultiple);
        lightboxNextBtn?.classList.toggle('bs-hidden', !hasMultiple);
        if (lightboxPrimaryBtn) {
            const showPrimary = state.canManage && !active.is_cover && Boolean(active.primary_url);
            lightboxPrimaryBtn.classList.toggle('bs-hidden', !showPrimary);
        }
        lightboxEl.classList.remove('bs-hidden');
        lightboxEl.setAttribute('aria-hidden', 'false');
    };

    const openLightbox = () => {
        if (!getActiveImage()) {
            return;
        }
        state.lightboxOpen = true;
        document.body.style.overflow = 'hidden';
        syncLightbox();
    };

    const render = () => {
        const active = getActiveImage();

        // 1. Render khung ảnh chính (tỉ lệ 3:4, không cắt chữ)
        if (stageEl) {
            if (active) {
                const navHtml = state.images.length > 1
                    ? `
                        <button type="button" class="bs-bd-nav-btn bs-bd-nav-prev" data-bd-prev aria-label="Ảnh trước">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                        </button>
                        <button type="button" class="bs-bd-nav-btn bs-bd-nav-next" data-bd-next aria-label="Ảnh tiếp theo">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
                        </button>
                    `
                    : '';
                const coverPill = active.is_cover ? '<span class="bs-bd-cover-pill">Ảnh bìa</span>' : '';
                stageEl.innerHTML = `
                    <button type="button" class="bs-bd-stage-btn" data-bd-open-lightbox aria-label="Phóng to hình ảnh sản phẩm">
                        <img src="${escapeHtml(active.url)}" alt="${escapeHtml(active.alt || state.bookTitle)}" class="bs-bd-stage-img" data-bd-main-img>
                    </button>
                    ${coverPill}
                    ${navHtml}
                    <div class="bs-bd-drop-overlay bs-hidden" data-bd-drop-overlay><span>Thả hình ảnh vào đây để tải lên</span></div>
                `;
            } else {
                const addBtn = state.canManage
                    ? `<label for="bd-gallery-file-input" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm" role="button" tabindex="0" data-bd-upload-label>${state.uploading ? 'Đang tải ảnh...' : '+ Thêm ảnh bìa'}</label>`
                    : '';
                stageEl.innerHTML = `
                    <div class="bs-bd-stage-empty">
                        <span class="bs-bd-stage-empty-icon" aria-hidden="true">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>
                            </svg>
                        </span>
                        <p class="bs-bd-stage-empty-title">Chưa có hình ảnh sản phẩm</p>
                        <p class="bs-bd-stage-empty-hint">Kéo thả ảnh từ máy tính vào đây hoặc bấm "+ Thêm ảnh" bên dưới (JPG, PNG, WebP).</p>
                        ${addBtn}
                    </div>
                    <div class="bs-bd-drop-overlay bs-hidden" data-bd-drop-overlay><span>Thả hình ảnh vào đây để tải lên</span></div>
                `;
            }
        }

        // 2. Render thanh thông tin nhanh dưới ảnh chính
        if (stageBarEl) {
            if (active) {
                stageBarEl.classList.remove('bs-hidden');
                const setPrimaryBtn = state.canManage && !active.is_cover && active.primary_url
                    ? `<button type="button" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm" data-bd-set-primary="${active.id}" ${state.busyImageId === active.id ? 'disabled' : ''}>Đặt làm ảnh bìa</button>`
                    : '';
                stageBarEl.innerHTML = `
                    <span class="bs-bd-stage-counter">Ảnh ${state.activeIndex + 1} / ${state.images.length}</span>
                    <div class="bs-bd-stage-actions">
                        ${setPrimaryBtn}
                        <button type="button" class="bs-ad-link" data-bd-open-lightbox>Phóng to</button>
                    </div>
                `;
            } else {
                stageBarEl.classList.add('bs-hidden');
                stageBarEl.innerHTML = '';
            }
        }

        // 3. Render dải thumbnail + nút xóa nhanh + nút "+ Thêm ảnh"
        if (thumbsEl) {
            const visibleCount = state.showAllThumbs || state.images.length <= 5 ? state.images.length : 4;
            const overflow = state.images.length - visibleCount;
            const parts = [];

            for (let i = 0; i < visibleCount; i++) {
                const img = state.images[i];
                const isActive = i === state.activeIndex;
                const delBtn = state.canManage && img.delete_url
                    ? `
                        <button type="button" class="bs-bd-thumb-del" data-bd-delete-id="${img.id}" ${state.busyImageId === img.id ? 'disabled' : ''} aria-label="Xóa hình ảnh này" title="Xóa hình ảnh">
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    `
                    : '';
                parts.push(`
                    <div class="bs-bd-thumb-wrap" role="listitem">
                        <button type="button" class="bs-bd-thumb-btn${isActive ? ' is-active' : ''}" data-bd-select-index="${i}" aria-label="Xem ảnh ${i + 1}" aria-pressed="${isActive ? 'true' : 'false'}">
                            <img src="${escapeHtml(img.url)}" alt="${escapeHtml(img.alt || state.bookTitle)}" class="bs-bd-thumb-img" loading="lazy">
                        </button>
                        ${delBtn}
                    </div>
                `);
            }

            if (overflow > 0) {
                parts.push(`
                    <button type="button" class="bs-bd-thumb-more" data-bd-show-all aria-label="Hiển thị thêm ${overflow} hình ảnh">
                        <span>+${overflow}</span>
                        <span>ảnh nữa</span>
                    </button>
                `);
            }

            if (state.canManage) {
                parts.push(`
                    <label for="bd-gallery-file-input" class="bs-bd-thumb-add${state.uploading ? ' is-busy' : ''}" role="button" tabindex="0" data-bd-upload-label aria-label="Thêm ảnh mới vào thư viện sản phẩm">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        <span>${state.uploading ? 'Đang tải...' : '+ Thêm ảnh'}</span>
                    </label>
                `);
            }

            thumbsEl.innerHTML = parts.join('');
        }

        syncLightbox();
    };

    const uploadFiles = async (fileList) => {
        if (!state.canManage || !state.uploadUrl || state.uploading || fileList.length === 0) {
            return;
        }

        const validFiles = [];
        const rejectedReasons = [];
        for (const file of fileList.slice(0, 10)) {
            if (!isAcceptedImageFile(file)) {
                rejectedReasons.push(`"${file.name}" không đúng định dạng JPG/PNG/WebP.`);
                continue;
            }
            if (file.size > MAX_IMAGE_BYTES) {
                rejectedReasons.push(`"${file.name}" vượt quá giới hạn 3 MB.`);
                continue;
            }
            validFiles.push(file);
        }

        if (validFiles.length === 0) {
            showToast('error', rejectedReasons[0] || 'Vui lòng chọn ảnh hợp lệ (JPG, PNG hoặc WebP, tối đa 3 MB).');
            return;
        }

        const formData = new FormData();
        validFiles.forEach((file) => formData.append('images[]', file));

        state.uploading = true;
        render();

        try {
            const response = await fetch(state.uploadUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': state.csrfToken,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: formData,
            });
            const contentType = response.headers.get('content-type') || '';
            const payload = contentType.includes('application/json')
                ? await response.json().catch(() => ({}))
                : {};

            if (Array.isArray(payload.images)) {
                const prevCount = state.images.length;
                state.images = payload.images;
                // Giữ nguyên ảnh đang xem nếu đã có ảnh; chỉ tự chọn ảnh đầu tiên khi trước đó chưa có ảnh
                if (prevCount === 0 && state.images.length > 0) {
                    state.activeIndex = 0;
                } else if (state.activeIndex >= state.images.length) {
                    state.activeIndex = Math.max(0, state.images.length - 1);
                }
            }

            const firstValidationError = payload.errors
                ? Object.values(payload.errors).flat().find((m) => typeof m === 'string')
                : null;
            const serverMsg = payload.message || firstValidationError || (response.ok ? 'Đã tải ảnh lên thành công.' : `Không thể tải ảnh lên (HTTP ${response.status}).`);
            const fullMsg = rejectedReasons.length > 0 ? `${serverMsg} ${rejectedReasons[0]}` : serverMsg;
            showToast(response.ok && payload.ok !== false ? 'success' : 'error', fullMsg);
        } catch {
            showToast('error', 'Mất kết nối khi tải ảnh lên. Vui lòng thử lại.');
        } finally {
            state.uploading = false;
            render();
        }
    };

    const setPrimaryById = async (imageId) => {
        const target = state.images.find((i) => String(i.id) === String(imageId));
        if (!state.canManage || !target?.primary_url || target.is_cover || state.busyImageId !== null) {
            return;
        }
        state.busyImageId = target.id;
        render();

        try {
            const response = await fetch(target.primary_url, {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': state.csrfToken,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const payload = await response.json().catch(() => ({}));
            if (response.ok && Array.isArray(payload.images)) {
                state.images = payload.images;
                state.activeIndex = 0;
                showToast('success', payload.message || 'Đã đặt làm ảnh bìa chính.');
            } else {
                showToast('error', payload.message || 'Không thể cập nhật ảnh bìa.');
            }
        } catch {
            showToast('error', 'Không thể kết nối máy chủ để đặt ảnh bìa.');
        } finally {
            state.busyImageId = null;
            render();
        }
    };

    const deleteById = async (imageId) => {
        const target = state.images.find((i) => String(i.id) === String(imageId));
        if (!state.canManage || !target?.delete_url || state.busyImageId !== null) {
            return;
        }
        if (!window.confirm('Bạn có chắc chắn muốn xóa hình ảnh này khỏi thư viện sản phẩm?')) {
            return;
        }

        state.busyImageId = target.id;
        render();

        try {
            const response = await fetch(target.delete_url, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': state.csrfToken,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const payload = await response.json().catch(() => ({}));
            if (response.ok && Array.isArray(payload.images)) {
                state.images = payload.images;
                if (state.images.length === 0) {
                    state.activeIndex = 0;
                    closeLightbox();
                } else if (state.activeIndex >= state.images.length) {
                    state.activeIndex = state.images.length - 1;
                }
                showToast('success', payload.message || 'Đã xóa hình ảnh.');
            } else {
                showToast('error', payload.message || 'Không thể xóa hình ảnh.');
            }
        } catch {
            showToast('error', 'Không thể kết nối máy chủ để xóa hình ảnh.');
        } finally {
            state.busyImageId = null;
            render();
        }
    };

    // Ủy quyền sự kiện click trong toàn bộ gallery
    galleryEl.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const delBtn = target.closest('[data-bd-delete-id]');
        if (delBtn) {
            event.stopPropagation();
            deleteById(delBtn.getAttribute('data-bd-delete-id'));
            return;
        }

        const selectBtn = target.closest('[data-bd-select-index]');
        if (selectBtn) {
            const idx = Number(selectBtn.getAttribute('data-bd-select-index'));
            if (!Number.isNaN(idx)) {
                state.activeIndex = idx;
                render();
            }
            return;
        }

        if (target.closest('[data-bd-prev]')) {
            if (state.images.length > 1) {
                state.activeIndex = (state.activeIndex - 1 + state.images.length) % state.images.length;
                render();
            }
            return;
        }

        if (target.closest('[data-bd-next]')) {
            if (state.images.length > 1) {
                state.activeIndex = (state.activeIndex + 1) % state.images.length;
                render();
            }
            return;
        }

        if (target.closest('[data-bd-open-lightbox]')) {
            openLightbox();
            return;
        }

        if (target.closest('[data-bd-show-all]')) {
            state.showAllThumbs = true;
            render();
            return;
        }

        if (target.closest('[data-bd-trigger-upload]')) {
            if (state.canManage && !state.uploading) {
                fileInput?.click();
            }
            return;
        }

        const primaryBtn = target.closest('[data-bd-set-primary]');
        if (primaryBtn) {
            setPrimaryById(primaryBtn.getAttribute('data-bd-set-primary'));
        }
    });

    fileInput?.addEventListener('change', (event) => {
        const files = event.target?.files;
        if (files && files.length > 0) {
            uploadFiles(Array.from(files));
        }
        if (event.target) {
            event.target.value = '';
        }
    });

    // Hỗ trợ bàn phím (Enter/Space) cho label `+ Thêm ảnh`
    galleryEl.addEventListener('keydown', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.matches('[data-bd-upload-label]') && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            if (state.canManage && !state.uploading) {
                fileInput?.click();
            }
        }
    });

    // Kéo-thả trực tiếp từ Windows Explorer vào gallery với bộ đếm dragCounter chống nhấp nháy
    let dragDepth = 0;
    const hasDraggedFiles = (event) => {
        const types = event.dataTransfer?.types;
        return Boolean(types && Array.from(types).includes('Files'));
    };

    const setDragging = (dragging) => {
        stageEl?.classList.toggle('is-dragging', dragging);
        stageEl?.querySelector('[data-bd-drop-overlay]')?.classList.toggle('bs-hidden', !dragging);
    };

    galleryEl.addEventListener('dragenter', (event) => {
        if (!state.canManage || !hasDraggedFiles(event)) {
            return;
        }
        event.preventDefault();
        dragDepth++;
        setDragging(true);
    });

    galleryEl.addEventListener('dragover', (event) => {
        if (!state.canManage || !hasDraggedFiles(event)) {
            return;
        }
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'copy';
        }
        setDragging(true);
    });

    galleryEl.addEventListener('dragleave', (event) => {
        if (!state.canManage) {
            return;
        }
        dragDepth = Math.max(0, dragDepth - 1);
        if (dragDepth === 0) {
            setDragging(false);
        }
    });

    galleryEl.addEventListener('drop', (event) => {
        if (!hasDraggedFiles(event)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        dragDepth = 0;
        setDragging(false);
        if (!state.canManage || state.uploading) {
            return;
        }
        const files = event.dataTransfer?.files;
        if (files && files.length > 0) {
            uploadFiles(Array.from(files));
        }
    });

    const preventWindowFileDrop = (event) => {
        if (event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files')) {
            event.preventDefault();
        }
    };
    window.addEventListener('dragover', preventWindowFileDrop);
    window.addEventListener('drop', preventWindowFileDrop);

    // Lightbox controls & keyboard shortcuts
    lightboxEl?.addEventListener('click', (event) => {
        if (event.target === lightboxEl) {
            closeLightbox();
        }
    });
    lightboxCloseBtn?.addEventListener('click', closeLightbox);
    lightboxPrevBtn?.addEventListener('click', () => {
        if (state.images.length > 1) {
            state.activeIndex = (state.activeIndex - 1 + state.images.length) % state.images.length;
            render();
        }
    });
    lightboxNextBtn?.addEventListener('click', () => {
        if (state.images.length > 1) {
            state.activeIndex = (state.activeIndex + 1) % state.images.length;
            render();
        }
    });
    lightboxPrimaryBtn?.addEventListener('click', () => {
        const active = getActiveImage();
        if (active) {
            setPrimaryById(active.id);
        }
    });

    window.addEventListener('keydown', (event) => {
        if (!state.lightboxOpen) {
            return;
        }
        if (event.key === 'Escape') {
            closeLightbox();
        } else if (event.key === 'ArrowLeft' && state.images.length > 1) {
            state.activeIndex = (state.activeIndex - 1 + state.images.length) % state.images.length;
            render();
        } else if (event.key === 'ArrowRight' && state.images.length > 1) {
            state.activeIndex = (state.activeIndex + 1) % state.images.length;
            render();
        }
    });

    // Đồng bộ trạng thái ban đầu (đảm bảo hoạt động cho cả 0, 1, 2 và >= 5 ảnh)
    render();
};

const initCollapsibleBlocks = (root) => {
    const blocks = root.querySelectorAll('[data-bd-collapsible]');
    blocks.forEach((block) => {
        if (block.dataset.bdCollapsibleBound === 'true') {
            return;
        }
        block.dataset.bdCollapsibleBound = 'true';

        const mode = block.getAttribute('data-bd-collapsible') || 'specs';
        const toggleBtn = block.querySelector('[data-bd-collapsible-toggle]');
        const labelEl = block.querySelector('[data-bd-collapsible-label]');
        const chevronEl = block.querySelector('[data-bd-collapsible-chevron]');
        const bodyEl = block.querySelector('[data-bd-collapsible-body]');
        const clampedEl = block.querySelector('[data-bd-collapsible-clamped]');
        if (!toggleBtn) {
            return;
        }

        const labelOpen = toggleBtn.getAttribute('data-label-open') || 'Xem thêm';
        const labelClose = toggleBtn.getAttribute('data-label-close') || 'Thu gọn';
        let isOpen = toggleBtn.getAttribute('aria-expanded') === 'true';

        const applyState = () => {
            toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            if (labelEl) {
                labelEl.textContent = isOpen ? labelClose : labelOpen;
            }
            chevronEl?.classList.toggle('is-open', isOpen);
            bodyEl?.classList.toggle('bs-hidden', !isOpen);
            clampedEl?.classList.toggle('bs-bd-prose-clamped', !isOpen);
        };

        // Với khối văn bản: chỉ hiển thị nút "Xem thêm" / "Thu gọn" khi nội dung thực sự tràn quá 3 dòng trên khung nhìn hiện tại
        let rafId = null;
        const measureTextOverflow = () => {
            if (mode !== 'text' || !clampedEl) {
                return;
            }
            const wasOpen = isOpen;
            if (wasOpen) {
                clampedEl.classList.add('bs-bd-prose-clamped');
            }
            const hasOverflow = clampedEl.scrollHeight > clampedEl.clientHeight + 2;
            if (wasOpen) {
                clampedEl.classList.remove('bs-bd-prose-clamped');
            }

            if (!hasOverflow) {
                isOpen = false;
                toggleBtn.classList.add('bs-hidden');
                clampedEl.classList.remove('bs-bd-prose-clamped');
            } else {
                toggleBtn.classList.remove('bs-hidden');
                applyState();
            }
        };

        const scheduleMeasure = () => {
            if (rafId !== null) {
                cancelAnimationFrame(rafId);
            }
            rafId = requestAnimationFrame(() => {
                rafId = null;
                measureTextOverflow();
            });
        };

        toggleBtn.addEventListener('click', () => {
            isOpen = !isOpen;
            applyState();
        });

        applyState();

        if (mode === 'text' && clampedEl) {
            scheduleMeasure();
            if (typeof ResizeObserver === 'function') {
                const ro = new ResizeObserver(scheduleMeasure);
                ro.observe(clampedEl);
            } else {
                window.addEventListener('resize', scheduleMeasure);
            }
            if (document.fonts && typeof document.fonts.ready?.then === 'function') {
                document.fonts.ready.then(scheduleMeasure);
            }
        }
    });
};

export const initAdminBookDetail = (root = document) => {
    const galleries = root.querySelectorAll('[data-bd-gallery]');
    galleries.forEach((galleryEl) => initBookGallery(galleryEl));
    initCollapsibleBlocks(root);
};

export const registerAdminBookDetailAlpine = () => {
    // Giữ export tương thích ngược; toàn bộ tương tác chạy thuần Vanilla JS qua `initAdminBookDetail`.
};
