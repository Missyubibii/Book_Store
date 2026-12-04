/**
 * Tương tác Vanilla JS thuần cho Cổng Nhà cung cấp (Supplier Portal — Book_Store Liquid White).
 *
 * Luồng tương tác:
 * - Menu tài khoản & ngăn điều hướng di động (`[data-sp-dropdown]`, `[data-sp-mobile-toggle]`).
 * - Chuyển đổi ngữ cảnh nhà cung cấp (`[data-sp-context-select]` -> POST `supplier.portal.switch-supplier`).
 * - Hộp thoại xác nhận dùng chung `#supplier-state-confirm-modal` gắn với `form[data-confirm-state]`.
 * - Hộp thoại Thêm / Chỉnh sửa báo giá `#supplier-offer-modal` + bộ lọc nhanh phiên bản sách in.
 */

/**
 * Khởi tạo toàn bộ tương tác cho Cổng Nhà cung cấp trong phạm vi DOM chỉ định.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export const initSupplierPortalUi = (root = document) => {
    const portalRoot = root.querySelector('[data-supplier-portal-root]');
    if (!portalRoot) {
        return;
    }

    initPortalDropdowns(portalRoot);
    initPortalMobileDrawer(portalRoot);
    initSupplierContextSwitcher(portalRoot);
    initSupplierStateConfirmModal();
    initSupplierOfferModal(root);
};

/**
 * Điều khiển menu tài khoản trên thanh đầu trang Cổng Nhà cung cấp.
 *
 * @param {HTMLElement} portalRoot
 * @returns {void}
 */
const initPortalDropdowns = (portalRoot) => {
    const wraps = portalRoot.querySelectorAll('[data-sp-dropdown]');
    wraps.forEach((wrap) => {
        if (wrap.dataset.spBound === '1') {
            return;
        }
        wrap.dataset.spBound = '1';

        const toggle = wrap.querySelector('[data-sp-dropdown-toggle]');
        const panel = wrap.querySelector('[data-sp-dropdown-panel]');
        if (!toggle || !panel) {
            return;
        }

        const close = () => {
            panel.classList.add('bs-hidden');
            toggle.setAttribute('aria-expanded', 'false');
        };

        const open = () => {
            panel.classList.remove('bs-hidden');
            toggle.setAttribute('aria-expanded', 'true');
        };

        toggle.addEventListener('click', (event) => {
            event.stopPropagation();
            if (panel.classList.contains('bs-hidden')) {
                open();
            } else {
                close();
            }
        });

        document.addEventListener('click', (event) => {
            if (!wrap.contains(event.target)) {
                close();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.classList.contains('bs-hidden')) {
                close();
                toggle.focus();
            }
        });
    });
};

/**
 * Điều khiển ngăn điều hướng di động trên màn hình hẹp.
 *
 * @param {HTMLElement} portalRoot
 * @returns {void}
 */
const initPortalMobileDrawer = (portalRoot) => {
    const toggle = portalRoot.querySelector('[data-sp-mobile-toggle]');
    const drawer = portalRoot.querySelector('[data-sp-mobile-drawer]');
    if (!toggle || !drawer || toggle.dataset.spBound === '1') {
        return;
    }
    toggle.dataset.spBound = '1';

    const close = () => {
        drawer.classList.add('bs-hidden');
        toggle.setAttribute('aria-expanded', 'false');
    };

    toggle.addEventListener('click', () => {
        const isClosed = drawer.classList.contains('bs-hidden');
        drawer.classList.toggle('bs-hidden', !isClosed);
        toggle.setAttribute('aria-expanded', isClosed ? 'true' : 'false');
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !drawer.classList.contains('bs-hidden')) {
            close();
            toggle.focus();
        }
    });
};

/**
 * Tự động gửi biểu mẫu chuyển đổi ngữ cảnh nhà cung cấp khi người dùng chọn đối tác khác.
 *
 * @param {HTMLElement} portalRoot
 * @returns {void}
 */
const initSupplierContextSwitcher = (portalRoot) => {
    const selects = portalRoot.querySelectorAll('[data-sp-context-select]');
    selects.forEach((select) => {
        if (select.dataset.spBound === '1') {
            return;
        }
        select.dataset.spBound = '1';

        select.addEventListener('change', () => {
            const form = select.closest('form');
            if (form) {
                form.submit();
            }
        });
    });
};

/**
 * Khởi tạo hộp thoại xác nhận chuẩn hóa `#supplier-state-confirm-modal` cho `form[data-confirm-state]`.
 *
 * @returns {void}
 */
const initSupplierStateConfirmModal = () => {
    if (document.documentElement.dataset.bsSpConfirmBound === '1') {
        return;
    }

    const modal = document.getElementById('supplier-state-confirm-modal');
    if (!modal) {
        return;
    }

    document.documentElement.dataset.bsSpConfirmBound = '1';

    const titleEl = modal.querySelector('#supplier-state-confirm-modal-title');
    const messageEl = modal.querySelector('[data-sp-confirm-message]');
    const confirmBtn = modal.querySelector('[data-sp-confirm-submit]');
    const cancelBtn = modal.querySelector('[data-sp-confirm-cancel]');

    let pendingForm = null;
    let pendingTriggerEl = null;

    const closeModal = () => {
        modal.classList.add('bs-hidden');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        const focusTarget = pendingTriggerEl;
        pendingForm = null;
        pendingTriggerEl = null;
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.removeAttribute('aria-busy');
        }
        if (focusTarget && typeof focusTarget.focus === 'function' && document.contains(focusTarget)) {
            focusTarget.focus();
        }
    };

    const openModal = (form, submitter) => {
        pendingForm = form;
        pendingTriggerEl = submitter || document.activeElement;

        const title = form.getAttribute('data-confirm-title') || 'Xác nhận đơn đặt mua';
        const message = form.getAttribute('data-confirm-message') || 'Bạn có chắc chắn muốn thực hiện thao tác này?';
        const actionLabel = form.getAttribute('data-confirm-action') || 'Xác nhận';
        const variant = form.getAttribute('data-confirm-variant') === 'danger' ? 'danger' : 'primary';

        if (titleEl) {
            titleEl.textContent = title;
        }
        if (messageEl) {
            messageEl.textContent = message;
        }
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.removeAttribute('aria-busy');
            confirmBtn.textContent = actionLabel;
            confirmBtn.classList.remove('bs-ui-btn-primary', 'bs-ui-btn-danger');
            confirmBtn.classList.add(variant === 'danger' ? 'bs-ui-btn-danger' : 'bs-ui-btn-primary');
        }

        modal.classList.remove('bs-hidden');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        window.requestAnimationFrame(() => {
            if (cancelBtn && typeof cancelBtn.focus === 'function') {
                cancelBtn.focus();
            } else {
                confirmBtn?.focus();
            }
        });
    };

    confirmBtn?.addEventListener('click', () => {
        if (!pendingForm) {
            closeModal();
            return;
        }
        const formToSubmit = pendingForm;
        pendingForm = null;
        pendingTriggerEl = null;

        confirmBtn.disabled = true;
        confirmBtn.setAttribute('aria-busy', 'true');
        confirmBtn.textContent = 'Đang xử lý...';

        formToSubmit.dataset.bsConfirmBypass = '1';
        modal.classList.add('bs-hidden');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        formToSubmit.submit();
    });

    modal.querySelectorAll('[data-ui-modal-close]').forEach((btn) => {
        btn.addEventListener('click', closeModal);
    });

    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            closeModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.classList.contains('bs-hidden')) {
            closeModal();
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm-state')) {
            return;
        }

        if (form.dataset.bsConfirmBypass === '1') {
            return;
        }

        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            event.preventDefault();
            return;
        }

        event.preventDefault();
        openModal(form, event.submitter || null);
    }, true);
};

/**
 * Điều khiển hộp thoại Thêm / Chỉnh sửa báo giá `#supplier-offer-modal` và bộ lọc phiên bản sách in.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initSupplierOfferModal = (root) => {
    const modal = document.getElementById('supplier-offer-modal');
    if (!modal || modal.dataset.spOfferModalBound === '1') {
        return;
    }
    modal.dataset.spOfferModalBound = '1';

    const form = modal.querySelector('[data-sp-offer-form]');
    const titleEl = modal.querySelector('#supplier-offer-modal-title');
    const submitBtn = modal.querySelector('[data-sp-offer-submit]');
    const searchInput = modal.querySelector('[data-sp-edition-search]');
    const editionSelect = modal.querySelector('[data-sp-edition-select]');
    const costInput = modal.querySelector('#sp-offer-cost');
    const qtyInput = modal.querySelector('#sp-offer-qty');
    const leadTimeInput = modal.querySelector('#sp-offer-lead-time');
    const supplierSkuInput = modal.querySelector('#sp-offer-supplier-sku');
    const activeSelect = modal.querySelector('#sp-offer-active');
    const notesInput = modal.querySelector('#sp-offer-notes');

    let returnFocusEl = null;

    const filterEditions = (keyword) => {
        if (!editionSelect) {
            return;
        }
        const normalized = String(keyword || '').trim().toLowerCase();
        const selectedVal = editionSelect.value;

        Array.from(editionSelect.options).forEach((option, index) => {
            if (index === 0 || option.value === selectedVal) {
                option.hidden = false;
                return;
            }
            const haystack = (option.dataset.search || option.textContent || '').toLowerCase();
            option.hidden = normalized !== '' && !haystack.includes(normalized);
        });
    };

    const openOfferModal = (triggerEl) => {
        returnFocusEl = triggerEl || document.activeElement;
        modal.classList.remove('bs-hidden');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        window.requestAnimationFrame(() => {
            const firstTarget = searchInput || editionSelect;
            if (firstTarget && typeof firstTarget.focus === 'function') {
                firstTarget.focus();
            }
        });
    };

    const closeOfferModal = () => {
        modal.classList.add('bs-hidden');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        if (returnFocusEl && typeof returnFocusEl.focus === 'function' && document.contains(returnFocusEl)) {
            returnFocusEl.focus();
        }
        returnFocusEl = null;
    };

    searchInput?.addEventListener('input', () => {
        filterEditions(searchInput.value);
    });

    root.querySelectorAll('[data-sp-offer-add]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (titleEl) {
                titleEl.textContent = 'Thêm báo giá cung ứng';
            }
            if (submitBtn) {
                submitBtn.textContent = 'Lưu báo giá';
            }
            if (form) {
                form.reset();
            }
            if (searchInput) {
                searchInput.value = '';
                filterEditions('');
            }
            if (editionSelect) {
                editionSelect.value = '';
            }
            if (activeSelect) {
                activeSelect.value = '1';
            }
            openOfferModal(btn);
        });
    });

    root.querySelectorAll('[data-sp-offer-edit]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (titleEl) {
                titleEl.textContent = 'Chỉnh sửa báo giá cung ứng';
            }
            if (submitBtn) {
                submitBtn.textContent = 'Cập nhật báo giá';
            }
            if (searchInput) {
                searchInput.value = '';
                filterEditions('');
            }
            if (editionSelect) {
                editionSelect.value = btn.dataset.editionId || '';
            }
            if (costInput) {
                costInput.value = btn.dataset.quotedCost ?? '';
            }
            if (qtyInput) {
                qtyInput.value = btn.dataset.declaredQty ?? '';
            }
            if (leadTimeInput) {
                leadTimeInput.value = btn.dataset.leadTime ?? '';
            }
            if (supplierSkuInput) {
                supplierSkuInput.value = btn.dataset.supplierSku ?? '';
            }
            if (activeSelect) {
                activeSelect.value = btn.dataset.isActive === '0' ? '0' : '1';
            }
            if (notesInput) {
                notesInput.value = btn.dataset.notes ?? '';
            }
            openOfferModal(btn);
        });
    });

    modal.querySelectorAll('[data-ui-modal-close]').forEach((btn) => {
        btn.addEventListener('click', closeOfferModal);
    });

    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            closeOfferModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.classList.contains('bs-hidden')) {
            closeOfferModal();
        }
    });
};
