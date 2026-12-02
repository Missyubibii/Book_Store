import { initSmartScroll } from './smart-scroll.js';

/**
 * Tương tác khu vực Quản trị Book_Store (Stage 01B.4 -> 01B.5.1).
 *
 * Flow:
 * User Interaction (Click nút kích hoạt hành động nhạy cảm / Checkbox xác nhận / Nút Hủy / Escape)
 * -> Alpine Component (`adminBranchForm`, `branchStatusConfirm` khi có Alpine)
 *    HOẶC Progressive Handler `initAdminUi` (`[data-confirm-disclosure]`, `[data-admin-form]`)
 * -> Client-side State Change: Mở/đóng panel bằng `.bs-hidden` + `aria-expanded` + reset checkbox/trạng thái tạm khi đóng.
 */

export const registerAdminAlpine = (Alpine) => {
    if (!Alpine || typeof Alpine.data !== 'function' || window.__bsAdminAlpineRegistered) {
        return;
    }

    window.__bsAdminAlpineRegistered = true;

    Alpine.data('adminBranchForm', () => ({
        submitting: false,

        handleSubmit() {
            if (this.submitting) {
                return false;
            }

            this.submitting = true;
            return true;
        },

        normalizeCodeInput(event) {
            const input = event?.target;
            if (!input || typeof input.value !== 'string') {
                return;
            }

            const cursorStart = input.selectionStart;
            const upperValue = input.value.toUpperCase();

            if (upperValue !== input.value) {
                input.value = upperValue;
                if (typeof cursorStart === 'number') {
                    input.setSelectionRange(cursorStart, cursorStart);
                }
            }
        },
    }));

    Alpine.data('branchStatusConfirm', (initiallyOpen = false) => ({
        confirmOpen: Boolean(initiallyOpen),
        confirmedChecked: false,
        reasonText: '',
        submitting: false,

        openConfirm() {
            this.confirmedChecked = false;
            this.submitting = false;
            this.confirmOpen = true;
        },

        closeConfirm() {
            this.confirmOpen = false;
            this.confirmedChecked = false;
            this.reasonText = '';
            this.submitting = false;
        },

        handleSubmit(event) {
            if (!this.confirmedChecked) {
                event?.preventDefault();
                return false;
            }

            if (this.submitting) {
                event?.preventDefault();
                return false;
            }

            this.submitting = true;
            return true;
        },
    }));

    /**
     * Điều khiển biểu mẫu Lập Đơn đặt mua hàng đa dòng (`admin.procurement.create`).
     */
    Alpine.data('adminPurchaseOrderForm', (config = {}) => ({
        rows: Array.isArray(config.initialRows) && config.initialRows.length > 0
            ? config.initialRows.map((row) => ({
                book_edition_id: String(row?.book_edition_id ?? ''),
                ordered_quantity: Number(row?.ordered_quantity ?? 10) || 1,
                unit_cost_vnd: row?.unit_cost_vnd === '' || row?.unit_cost_vnd === null || row?.unit_cost_vnd === undefined
                    ? 50000
                    : Number(row.unit_cost_vnd),
            }))
            : [{ book_edition_id: '', ordered_quantity: 10, unit_cost_vnd: 50000 }],
        submitting: false,

        addRow() {
            this.rows.push({ book_edition_id: '', ordered_quantity: 10, unit_cost_vnd: 50000 });
        },

        removeRow(index) {
            if (this.rows.length > 1) {
                this.rows.splice(index, 1);
            }
        },

        lineTotal(row) {
            const qty = Math.max(0, Number(row?.ordered_quantity) || 0);
            const cost = Math.max(0, Number(row?.unit_cost_vnd) || 0);
            return qty * cost;
        },

        grandTotal() {
            return this.rows.reduce((sum, row) => sum + this.lineTotal(row), 0);
        },

        totalUnits() {
            return this.rows.reduce((sum, row) => sum + Math.max(0, Number(row?.ordered_quantity) || 0), 0);
        },

        isDuplicateEdition(index) {
            const id = String(this.rows[index]?.book_edition_id ?? '');
            if (!id) {
                return false;
            }
            return this.rows.some((r, idx) => idx !== index && String(r?.book_edition_id ?? '') === id);
        },

        hasDuplicateEditions() {
            return this.rows.some((_, idx) => this.isDuplicateEdition(idx));
        },

        formatVnd(amount) {
            return `${new Intl.NumberFormat('vi-VN').format(Math.max(0, Math.round(Number(amount) || 0)))} ₫`;
        },

        handleSubmit(event) {
            if (this.submitting) {
                event?.preventDefault();
                return false;
            }
            this.submitting = true;
            return true;
        },
    }));

    /**
     * Điều khiển biểu mẫu Điều chuyển Nội bộ Hợp nhất (`admin.transfers.create`).
     *
     * Luồng tương tác:
     * Chọn chế độ (1 chặng ↔ Kho trung tâm hoặc 2 chặng liên chi nhánh) -> Tính kho xuất/nhận hiệu lực
     * -> Chọn nhiều dòng sách in -> Kiểm tra tồn khả dụng tại kho xuất (trừ giữ chỗ & đang vận chuyển)
     * -> Gửi tới route tương ứng (`admin.transfers.store` hoặc `admin.transfers.store-branch-to-branch`).
     */
    Alpine.data('adminTransferForm', (config = {}) => ({
        mode: config.initialMode === 'two_leg' ? 'two_leg' : 'single',
        direction: config.initialDirection === 'branch_to_central' ? 'branch_to_central' : 'central_to_branch',
        centralBranchId: String(config.centralBranchId ?? ''),
        centralBranchName: String(config.centralBranchName ?? 'Kho trung tâm'),
        retailBranches: Array.isArray(config.retailBranches) ? config.retailBranches : [],
        retailBranchId: String(config.initialRetailBranchId ?? ''),
        twoLegSourceId: String(config.initialTwoLegSourceId ?? ''),
        twoLegDestId: String(config.initialTwoLegDestId ?? ''),
        singleAction: String(config.singleAction ?? ''),
        twoLegAction: String(config.twoLegAction ?? ''),
        editions: Array.isArray(config.editions) ? config.editions : [],
        branchStockMap: config.branchStockMap && typeof config.branchStockMap === 'object' ? config.branchStockMap : {},
        rows: Array.isArray(config.initialRows) && config.initialRows.length > 0
            ? config.initialRows.map((row) => ({
                book_edition_id: String(row?.book_edition_id ?? ''),
                quantity: Math.max(1, Number(row?.quantity ?? 1) || 1),
            }))
            : [{ book_edition_id: '', quantity: 1 }],
        submitting: false,

        get formAction() {
            return this.mode === 'two_leg' ? this.twoLegAction : this.singleAction;
        },

        get effectiveSourceBranchId() {
            if (this.mode === 'two_leg') {
                return this.twoLegSourceId;
            }
            return this.direction === 'central_to_branch' ? this.centralBranchId : this.retailBranchId;
        },

        get effectiveDestBranchId() {
            if (this.mode === 'two_leg') {
                return this.twoLegDestId;
            }
            return this.direction === 'central_to_branch' ? this.retailBranchId : this.centralBranchId;
        },

        branchNameById(branchId) {
            const target = String(branchId ?? '');
            if (!target) {
                return 'Chưa chọn';
            }
            if (target === this.centralBranchId) {
                return this.centralBranchName;
            }
            const found = this.retailBranches.find((b) => String(b.id) === target);
            return found ? found.name : `#${target}`;
        },

        get sourceBranchName() {
            return this.branchNameById(this.effectiveSourceBranchId);
        },

        get destBranchName() {
            return this.branchNameById(this.effectiveDestBranchId);
        },

        addRow() {
            this.rows.push({ book_edition_id: '', quantity: 1 });
        },

        removeRow(index) {
            if (this.rows.length > 1) {
                this.rows.splice(index, 1);
            }
        },

        editionMeta(editionId) {
            const target = String(editionId ?? '');
            return this.editions.find((e) => String(e.id) === target) || null;
        },

        availableFor(editionId) {
            const sourceId = String(this.effectiveSourceBranchId ?? '');
            const eid = String(editionId ?? '');
            if (!sourceId || !eid) {
                return null;
            }
            const branchMap = this.branchStockMap[sourceId];
            if (!branchMap || typeof branchMap !== 'object') {
                return 0;
            }
            return Number(branchMap[eid] ?? 0);
        },

        exceedsStock(row) {
            if (!row?.book_edition_id || !this.effectiveSourceBranchId) {
                return false;
            }
            const avail = this.availableFor(row.book_edition_id);
            const qty = Number(row.quantity) || 0;
            return avail !== null && qty > avail;
        },

        isDuplicateEdition(index) {
            const eid = String(this.rows[index]?.book_edition_id ?? '');
            if (!eid) {
                return false;
            }
            return this.rows.some((r, idx) => idx !== index && String(r?.book_edition_id ?? '') === eid);
        },

        hasDuplicateEditions() {
            return this.rows.some((_, idx) => this.isDuplicateEdition(idx));
        },

        distinctCount() {
            return new Set(this.rows.map((r) => String(r?.book_edition_id ?? '')).filter(Boolean)).size;
        },

        totalRequestedUnits() {
            return this.rows.reduce((sum, r) => sum + Math.max(0, Number(r?.quantity) || 0), 0);
        },

        hasSameRetailPair() {
            return this.mode === 'two_leg'
                && Boolean(this.twoLegSourceId)
                && this.twoLegSourceId === this.twoLegDestId;
        },

        hasAnyOverStock() {
            return this.rows.some((r) => this.exceedsStock(r));
        },

        hasBlockingIssue() {
            if (!this.effectiveSourceBranchId || !this.effectiveDestBranchId) {
                return true;
            }
            if (this.effectiveSourceBranchId === this.effectiveDestBranchId) {
                return true;
            }
            if (this.hasDuplicateEditions() || this.hasAnyOverStock()) {
                return true;
            }
            return this.rows.some((r) => !r.book_edition_id || (Number(r.quantity) || 0) < 1);
        },

        handleSubmit(event) {
            if (this.submitting || this.hasBlockingIssue()) {
                event?.preventDefault();
                return false;
            }
            this.submitting = true;
            return true;
        },
    }));
};

const bindAdminFormGuards = (root) => {
    const forms = root.querySelectorAll('form[data-admin-form]');
    forms.forEach((form) => {
        if (form.dataset.bsAdminFormBound === 'true') {
            return;
        }
        form.dataset.bsAdminFormBound = 'true';

        form.addEventListener('submit', (event) => {
            if (window.Alpine && form.closest('[x-data]')) {
                return;
            }

            if (form.hasAttribute('data-confirm-state') && form.dataset.bsConfirmBypass !== '1') {
                return;
            }

            if (form.dataset.bsSubmitting === 'true') {
                event.preventDefault();
                return;
            }

            form.dataset.bsSubmitting = 'true';

            const submitButton = form.querySelector('button[type="submit"]:not([data-confirm-submit])');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
                const labelEl = submitButton.querySelector('[data-submit-label]') ?? submitButton;
                const loadingText = submitButton.getAttribute('data-loading-text');
                if (loadingText) {
                    labelEl.textContent = loadingText;
                }
            }
        });
    });
};

const bindConfirmDisclosures = (root) => {
    const containers = root.querySelectorAll('[data-confirm-disclosure]');
    containers.forEach((container) => {
        if (container.dataset.bsConfirmBound === 'true') {
            return;
        }
        container.dataset.bsConfirmBound = 'true';

        if (window.Alpine && container.hasAttribute('x-data')) {
            return;
        }

        const triggerWrap = container.querySelector('[data-confirm-trigger-wrap]');
        const openButton = container.querySelector('[data-confirm-open]');
        const panel = container.querySelector('[data-confirm-panel]');
        const cancelButton = container.querySelector('[data-confirm-cancel]');
        const checkbox = container.querySelector('[data-confirm-checkbox]');
        const submitButton = container.querySelector('[data-confirm-submit]');
        const resetInputs = container.querySelectorAll('[data-confirm-reset-input]');
        const form = panel?.tagName === 'FORM' ? panel : panel?.querySelector('form');

        if (!openButton || !panel || !submitButton) {
            return;
        }

        let isSubmitting = false;

        const syncSubmitState = () => {
            const acknowledged = checkbox ? Boolean(checkbox.checked) : true;
            submitButton.disabled = isSubmitting || !acknowledged;
        };

        const setOpenState = (open, { resetInputsOnToggle = false } = {}) => {
            isSubmitting = false;

            if (resetInputsOnToggle) {
                if (checkbox) {
                    checkbox.checked = false;
                }
                resetInputs.forEach((field) => {
                    field.value = '';
                });
            }

            panel.removeAttribute('x-cloak');
            panel.classList.toggle('bs-hidden', !open);
            panel.setAttribute('aria-hidden', open ? 'false' : 'true');

            if (triggerWrap) {
                triggerWrap.classList.toggle('bs-hidden', open);
            }
            openButton.setAttribute('aria-expanded', open ? 'true' : 'false');

            syncSubmitState();
        };

        // Luôn đồng bộ trạng thái khởi tạo đóng (trừ trường hợp mở lại sau validation error server)
        const initiallyOpen = container.getAttribute('data-initial-open') === 'true';
        setOpenState(initiallyOpen, { resetInputsOnToggle: !initiallyOpen });

        openButton.addEventListener('click', () => {
            setOpenState(true, { resetInputsOnToggle: true });
            const focusTarget = checkbox ?? panel;
            focusTarget?.focus?.();
        });

        cancelButton?.addEventListener('click', () => {
            setOpenState(false, { resetInputsOnToggle: true });
            openButton.focus();
        });

        checkbox?.addEventListener('change', () => {
            syncSubmitState();
        });

        panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.classList.contains('bs-hidden')) {
                event.preventDefault();
                setOpenState(false, { resetInputsOnToggle: true });
                openButton.focus();
            }
        });

        form?.addEventListener('submit', (event) => {
            if (checkbox && !checkbox.checked) {
                event.preventDefault();
                syncSubmitState();
                return;
            }

            if (isSubmitting) {
                event.preventDefault();
                return;
            }

            isSubmitting = true;
            syncSubmitState();
            submitButton.setAttribute('aria-busy', 'true');
        });
    });
};

const bindFormDisclosures = (root) => {
    const containers = root.querySelectorAll('[data-form-disclosure]');
    containers.forEach((container) => {
        if (container.dataset.bsFormDisclosureBound === 'true') {
            return;
        }
        container.dataset.bsFormDisclosureBound = 'true';

        const toggleButtons = container.querySelectorAll('[data-disclosure-toggle]');
        const closeButtons = container.querySelectorAll('[data-disclosure-close]');
        const panel = container.querySelector('[data-disclosure-panel]');
        const summary = container.querySelector('[data-disclosure-summary]');

        if (!panel || toggleButtons.length === 0) {
            return;
        }

        const primaryToggle = toggleButtons[0];
        const openLabel = primaryToggle.getAttribute('data-label-open') || primaryToggle.textContent.trim();
        const closeLabel = primaryToggle.getAttribute('data-label-close') || 'Đóng chỉnh sửa';
        let isOpen = container.getAttribute('data-initial-open') === 'true';

        const applyState = (open, { focusTarget = null } = {}) => {
            isOpen = Boolean(open);
            panel.classList.toggle('bs-hidden', !isOpen);
            panel.setAttribute('aria-hidden', isOpen ? 'false' : 'true');

            if (summary) {
                summary.classList.toggle('bs-hidden', isOpen);
            }

            toggleButtons.forEach((btn) => {
                btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                const labelEl = btn.querySelector('[data-disclosure-label]') ?? btn;
                labelEl.textContent = isOpen ? closeLabel : openLabel;
            });

            if (focusTarget) {
                focusTarget.focus?.();
            }
        };

        applyState(isOpen);

        toggleButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const nextOpen = !isOpen;
                const firstInput = nextOpen
                    ? panel.querySelector('input:not([type="hidden"]), select, textarea')
                    : primaryToggle;
                applyState(nextOpen, { focusTarget: firstInput });
            });
        });

        closeButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                applyState(false, { focusTarget: primaryToggle });
            });
        });

        panel.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && isOpen) {
                event.preventDefault();
                applyState(false, { focusTarget: primaryToggle });
            }
        });
    });
};

const bindAuditDetailDrawer = (root) => {
    const drawer = root.querySelector('[data-audit-drawer]');

    if (!drawer || drawer.dataset.bsAuditDrawerBound === 'true') {
        return;
    }
    drawer.dataset.bsAuditDrawerBound = 'true';

    const titleEl = drawer.querySelector('[data-audit-drawer-title]');
    const statusEl = drawer.querySelector('[data-audit-drawer-status]');
    const metaEl = drawer.querySelector('[data-audit-drawer-meta]');
    const changesEl = drawer.querySelector('[data-audit-drawer-changes]');
    const closeButtons = drawer.querySelectorAll('[data-audit-drawer-close]');
    let lastTrigger = null;

    const closeDrawer = () => {
        drawer.classList.add('bs-hidden');
        drawer.setAttribute('aria-hidden', 'true');
        lastTrigger?.focus?.();
        lastTrigger = null;
    };

    const appendMetaRow = (label, value, href = null) => {
        const row = document.createElement('div');
        row.className = 'bs-ad-meta-row';
        const dt = document.createElement('dt');
        dt.className = 'bs-ad-meta-label';
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.className = 'bs-ad-meta-value';
        if (href) {
            const link = document.createElement('a');
            link.href = href;
            link.className = 'bs-ad-audit-link';
            link.textContent = value;
            dd.appendChild(link);
        } else {
            dd.textContent = value;
        }
        row.appendChild(dt);
        row.appendChild(dd);
        metaEl.appendChild(row);
    };

    const appendKvBox = (heading, obj) => {
        const entries = Object.entries(obj || {});
        if (entries.length === 0) {
            return false;
        }
        const box = document.createElement('div');
        box.className = 'bs-ad-audit-kv-box';
        const strong = document.createElement('strong');
        strong.textContent = heading;
        box.appendChild(strong);
        const ul = document.createElement('ul');
        ul.className = 'bs-ad-audit-kv-list';
        entries.forEach(([k, v]) => {
            const li = document.createElement('li');
            const keySpan = document.createElement('span');
            keySpan.className = 'bs-ad-meta-label';
            keySpan.textContent = `${k}: `;
            li.appendChild(keySpan);
            const valText = typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v);
            li.appendChild(document.createTextNode(valText));
            ul.appendChild(li);
        });
        box.appendChild(ul);
        changesEl.appendChild(box);
        return true;
    };

    const openDrawer = async (trigger) => {
        lastTrigger = trigger;
        const url = trigger.getAttribute('data-detail-url') || trigger.getAttribute('data-audit-detail-url') || trigger.dataset.auditDetailUrl || trigger.dataset.detailUrl;
        if (!url) {
            return;
        }

        titleEl.textContent = 'Đang tải chi tiết sự kiện...';
        statusEl.textContent = 'Đang truy xuất dữ liệu kiểm toán...';
        statusEl.classList.remove('bs-hidden');
        metaEl.innerHTML = '';
        metaEl.classList.add('bs-hidden');
        changesEl.innerHTML = '';
        changesEl.classList.add('bs-hidden');

        drawer.classList.remove('bs-hidden');
        drawer.setAttribute('aria-hidden', 'false');
        closeButtons[0]?.focus?.();

        try {
            const response = await fetch(url, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Không thể tải chi tiết sự kiện.');
            }

            const payload = await response.json();
            const d = payload?.data;
            if (!d) {
                throw new Error('Dữ liệu chi tiết không hợp lệ.');
            }

            titleEl.textContent = `${d.action_label} (#${d.id})`;
            statusEl.classList.add('bs-hidden');

            appendMetaRow('Mã hành động:', d.action_value);
            appendMetaRow('Thời điểm:', d.occurred_at);
            appendMetaRow('Người thực hiện:', d.actor);
            if (d.target_user) {
                appendMetaRow('Tài khoản mục tiêu:', d.target_user.name, d.target_user.url);
            }
            if (d.branch) {
                appendMetaRow('Đơn vị / Chi nhánh:', d.branch);
            }
            if (d.reason) {
                appendMetaRow('Lý do / Diễn giải:', d.reason);
            }
            metaEl.classList.remove('bs-hidden');

            const hasOld = appendKvBox('Giá trị trước thay đổi', d.old_values);
            const hasNew = appendKvBox('Giá trị sau thay đổi', d.new_values);
            if (hasOld || hasNew) {
                changesEl.classList.remove('bs-hidden');
            }
        } catch {
            titleEl.textContent = 'Không thể hiển thị chi tiết';
            statusEl.textContent = 'Không thể tải dữ liệu sự kiện kiểm toán. Vui lòng thử lại.';
            statusEl.classList.remove('bs-hidden');
        }
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-audit-detail-trigger]');
        if (trigger) {
            event.preventDefault();
            openDrawer(trigger);
        }
    });

    closeButtons.forEach((btn) => {
        btn.addEventListener('click', closeDrawer);
    });

    drawer.addEventListener('click', (event) => {
        if (event.target === drawer) {
            closeDrawer();
        }
    });

    window.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && drawer.getAttribute('aria-hidden') === 'false') {
            event.preventDefault();
            closeDrawer();
        }
    });
};

export const initAdminUi = (root = document) => {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }

    const codeInputs = root.querySelectorAll('[data-branch-code-input]');
    codeInputs.forEach((input) => {
        if (input.dataset.bsBound === '1') {
            return;
        }
        input.dataset.bsBound = '1';

        input.addEventListener('input', () => {
            const cursorStart = input.selectionStart;
            const upperValue = input.value.toUpperCase();
            if (upperValue !== input.value) {
                input.value = upperValue;
                if (typeof cursorStart === 'number') {
                    input.setSelectionRange(cursorStart, cursorStart);
                }
            }
        });

        input.addEventListener('blur', () => {
            input.value = input.value.trim().toUpperCase();
        });
    });

    bindAdminFormGuards(root);
    bindConfirmDisclosures(root);
    bindFormDisclosures(root);
    bindAuditDetailDrawer(root);
    initSmartScroll(root);
    initAdminShell(root);
    initUiModals(root);
    initBookCoverPreview(root);
    initWarehousePartialPagination(root);
    initWarehouseModals(root);
    initTransferCreateForm(root);
    initPurchaseOrderCreateForm(root);
    initAdminStateConfirmModal(root);
};

/**
 * Khởi tạo xem trước ảnh bìa sách trực tiếp trên trình duyệt trước khi gửi biểu mẫu.
 *
 * Luồng tương tác:
 * Chọn tệp ảnh `[data-cover-input]` -> Kiểm tra định dạng ảnh -> Hiển thị bản xem trước
 * tại `[data-cover-preview]` và hiển thị nút xóa chọn `[data-cover-clear]`.
 *
 * @param {Document|HTMLElement} root Vùng DOM cần gắn trình lắng nghe.
 * @returns {void}
 */
const initBookCoverPreview = (root = document) => {
    const containers = root.querySelectorAll('[data-cover-uploader]');
    containers.forEach((container) => {
        if (container.dataset.bsCoverBound === '1') {
            return;
        }
        container.dataset.bsCoverBound = '1';

        const input = container.querySelector('[data-cover-input]');
        const previewImg = container.querySelector('[data-cover-preview]');
        const placeholder = container.querySelector('[data-cover-placeholder]');
        const filenameEl = container.querySelector('[data-cover-filename]');
        const clearBtn = container.querySelector('[data-cover-clear]');

        if (!input) {
            return;
        }

        const initialSrc = previewImg?.getAttribute('data-initial-src') || '';

        const resetPreview = () => {
            input.value = '';
            if (previewImg) {
                if (initialSrc) {
                    previewImg.src = initialSrc;
                    previewImg.classList.remove('bs-hidden');
                    placeholder?.classList.add('bs-hidden');
                } else {
                    previewImg.removeAttribute('src');
                    previewImg.classList.add('bs-hidden');
                    placeholder?.classList.remove('bs-hidden');
                }
            }
            if (filenameEl) {
                filenameEl.textContent = initialSrc ? 'Đang dùng ảnh bìa hiện tại' : 'Chưa chọn tệp ảnh bìa';
            }
            clearBtn?.classList.add('bs-hidden');
        };

        input.addEventListener('change', () => {
            const file = input.files?.[0];
            if (!file) {
                resetPreview();
                return;
            }

            if (filenameEl) {
                const sizeKb = Math.max(1, Math.round(file.size / 1024));
                filenameEl.textContent = `${file.name} (${sizeKb} KB)`;
            }

            if (file.type.startsWith('image/') && previewImg) {
                const reader = new FileReader();
                reader.onload = (event) => {
                    previewImg.src = String(event.target?.result || '');
                    previewImg.classList.remove('bs-hidden');
                    placeholder?.classList.add('bs-hidden');
                };
                reader.readAsDataURL(file);
            }

            clearBtn?.classList.remove('bs-hidden');
        });

        clearBtn?.addEventListener('click', resetPreview);
    });
};

/**
 * Khởi tạo hộp thoại xác nhận / Modal có kiểm soát tiêu điểm:
 * - Mở modal từ `[data-ui-modal-open="modal-id"]`.
 * - Đóng bằng nút `[data-ui-modal-close]`, click nền mờ hoặc phím Escape.
 * - Tự động khôi phục tiêu điểm về nút kích hoạt sau khi đóng.
 *
 * @param {Document|HTMLElement} root Vùng DOM cần gắn trình lắng nghe sự kiện.
 * @returns {void}
 */
const initUiModals = (root = document) => {
    const openers = root.querySelectorAll('[data-ui-modal-open]');
    openers.forEach((opener) => {
        if (opener.dataset.bsModalBound === '1') {
            return;
        }
        opener.dataset.bsModalBound = '1';

        opener.addEventListener('click', () => {
            const targetId = opener.getAttribute('data-ui-modal-open');
            const modal = targetId ? document.getElementById(targetId) : null;
            if (!modal) {
                return;
            }

            modal.classList.remove('bs-hidden');
            modal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            modal.__returnFocusEl = opener;

            const focusable = modal.querySelector('button:not([disabled]), input:not([disabled]), a[href]');
            if (focusable && typeof focusable.focus === 'function') {
                focusable.focus();
            }
        });
    });

    const modals = root.querySelectorAll('[data-ui-modal]');
    modals.forEach((modal) => {
        if (modal.dataset.bsModalBound === '1') {
            return;
        }
        modal.dataset.bsModalBound = '1';

        const closeModal = () => {
            modal.classList.add('bs-hidden');
            modal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
            if (modal.__returnFocusEl && typeof modal.__returnFocusEl.focus === 'function') {
                modal.__returnFocusEl.focus();
            }
        };

        // Nếu modal được server render ở trạng thái mở (vd: route /tao-moi hoặc lỗi validation), khóa cuộn và focus trường phù hợp.
        if (!modal.classList.contains('bs-hidden')) {
            document.body.style.overflow = 'hidden';
            const errorField = modal.querySelector('.bs-ad-input-error, [aria-invalid="true"]');
            const firstField = errorField || modal.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])');
            if (firstField && typeof firstField.focus === 'function') {
                window.requestAnimationFrame(() => firstField.focus());
            }
        }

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
    });
};

/**
 * Khởi tạo tương tác khung vỏ Quản trị:
 * - Thu gọn / mở rộng Sidebar desktop (lưu trạng thái qua localStorage, kích hoạt transition sau khi đồng bộ).
 * - Drawer Sidebar trên thiết bị di động (Hamburger, Backdrop, Escape, quản lý tiêu điểm).
 * - Menu tài khoản người dùng (Toggle, Outside click, Escape).
 * - Bộ chọn khoảng thời gian tùy chỉnh trên trang Tổng quan.
 *
 * @param {Document|HTMLElement} root Vùng DOM cần khởi tạo.
 * @returns {void}
 */
const initAdminShell = (root = document) => {
    const shell = root.querySelector('[data-admin-shell]');
    const sidebar = root.querySelector('[data-admin-sidebar]');
    const sidebarToggleBtn = root.querySelector('[data-sidebar-toggle]');
    const mobileCloseBtns = root.querySelectorAll('[data-mobile-sidebar-close]');
    const mobileBackdrop = root.querySelector('[data-mobile-sidebar-backdrop]');

    const STORAGE_KEY = 'bs_admin_sidebar_collapsed';
    const isDesktopViewport = () => window.innerWidth >= 1024;

    if (shell && sidebar && sidebarToggleBtn && sidebarToggleBtn.dataset.bsBound !== '1') {
        sidebarToggleBtn.dataset.bsBound = '1';

        const applyDesktopCollapsedState = (collapsed) => {
            const isCollapsed = Boolean(collapsed);
            document.documentElement.setAttribute('data-sidebar-collapsed', isCollapsed ? 'true' : 'false');
            document.documentElement.classList.toggle('is-sidebar-collapsed', isCollapsed);
            sidebar.classList.toggle('is-collapsed', isCollapsed);
            shell.classList.toggle('is-sidebar-collapsed', isCollapsed);
            if (isDesktopViewport()) {
                sidebarToggleBtn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
                sidebarToggleBtn.setAttribute(
                    'title',
                    isCollapsed ? 'Mở rộng thanh điều hướng' : 'Thu gọn thanh điều hướng'
                );
            }
        };

        const setMobileDrawerOpen = (open) => {
            sidebar.classList.toggle('is-mobile-open', open);
            if (mobileBackdrop) {
                mobileBackdrop.classList.toggle('is-visible', open);
                mobileBackdrop.setAttribute('aria-hidden', open ? 'false' : 'true');
            }
            if (!isDesktopViewport()) {
                sidebarToggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                sidebarToggleBtn.setAttribute(
                    'title',
                    open ? 'Đóng danh mục quản trị' : 'Mở danh mục quản trị'
                );
            }
            document.body.style.overflow = open ? 'hidden' : '';

            if (open) {
                const firstLink = sidebar.querySelector('a.bs-ad-sidebar-link, a.bs-ad-sidebar-brand');
                if (firstLink && typeof firstLink.focus === 'function') {
                    firstLink.focus();
                }
            } else if (typeof sidebarToggleBtn.focus === 'function') {
                sidebarToggleBtn.focus();
            }
        };

        // Khôi phục trạng thái thu gọn Desktop từ localStorage hoặc thuộc tính pre-paint trên <html>
        try {
            const savedCollapsed =
                document.documentElement.getAttribute('data-sidebar-collapsed') === 'true' ||
                window.localStorage.getItem(STORAGE_KEY) === '1';
            applyDesktopCollapsedState(savedCollapsed);
        } catch {
            // Bỏ qua nếu trình duyệt chặn localStorage
        }

        // Chỉ bật CSS transition cho chiều rộng Sidebar sau khi đã đồng bộ xong trạng thái khởi tạo
        if (typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(() => {
                document.documentElement.setAttribute('data-sidebar-ready', 'true');
            });
        } else {
            document.documentElement.setAttribute('data-sidebar-ready', 'true');
        }

        if (!isDesktopViewport()) {
            sidebarToggleBtn.setAttribute('aria-expanded', 'false');
            sidebarToggleBtn.setAttribute('title', 'Mở danh mục quản trị');
        }

        sidebarToggleBtn.addEventListener('click', () => {
            if (isDesktopViewport()) {
                const nextCollapsed = !sidebar.classList.contains('is-collapsed');
                applyDesktopCollapsedState(nextCollapsed);
                try {
                    window.localStorage.setItem(STORAGE_KEY, nextCollapsed ? '1' : '0');
                } catch {
                    // Bỏ qua nếu trình duyệt chặn localStorage
                }
            } else {
                setMobileDrawerOpen(!sidebar.classList.contains('is-mobile-open'));
            }
        });

        mobileCloseBtns.forEach((btn) => {
            btn.addEventListener('click', () => setMobileDrawerOpen(false));
        });

        if (mobileBackdrop) {
            mobileBackdrop.addEventListener('click', () => setMobileDrawerOpen(false));
        }

        sidebar.querySelectorAll('a.bs-ad-sidebar-link').forEach((link) => {
            link.addEventListener('click', () => {
                if (!isDesktopViewport() && sidebar.classList.contains('is-mobile-open')) {
                    setMobileDrawerOpen(false);
                }
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && sidebar.classList.contains('is-mobile-open')) {
                setMobileDrawerOpen(false);
            }
        });

        window.addEventListener('resize', () => {
            if (isDesktopViewport() && sidebar.classList.contains('is-mobile-open')) {
                sidebar.classList.remove('is-mobile-open');
                if (mobileBackdrop) {
                    mobileBackdrop.classList.remove('is-visible');
                    mobileBackdrop.setAttribute('aria-hidden', 'true');
                }
                document.body.style.overflow = '';
                sidebarToggleBtn.setAttribute(
                    'aria-expanded',
                    sidebar.classList.contains('is-collapsed') ? 'false' : 'true'
                );
            }
        });
    }

    // 3. Menu tài khoản người dùng (Topbar Dropdown)
    const userMenuToggle = root.querySelector('[data-user-menu-toggle]');
    const userMenuDropdown = root.querySelector('[data-user-menu-dropdown]');

    if (userMenuToggle && userMenuDropdown && userMenuToggle.dataset.bsBound !== '1') {
        userMenuToggle.dataset.bsBound = '1';

        const setUserMenuOpen = (open) => {
            userMenuDropdown.classList.toggle('is-open', open);
            userMenuDropdown.hidden = !open;
            userMenuToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };

        userMenuToggle.addEventListener('click', (event) => {
            event.stopPropagation();
            const isOpen = userMenuDropdown.classList.contains('is-open');
            setUserMenuOpen(!isOpen);
        });

        document.addEventListener('click', (event) => {
            if (
                userMenuDropdown.classList.contains('is-open') &&
                !userMenuDropdown.contains(event.target) &&
                !userMenuToggle.contains(event.target)
            ) {
                setUserMenuOpen(false);
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && userMenuDropdown.classList.contains('is-open')) {
                setUserMenuOpen(false);
                userMenuToggle.focus();
            }
        });
    }

    // 4. Bộ chọn khoảng thời gian tùy chỉnh (Custom Date Range)
    const customPeriodToggle = root.querySelector('[data-custom-period-toggle]');
    const customPeriodPanel = root.querySelector('[data-custom-period-panel]');
    const customPeriodCancel = root.querySelector('[data-custom-period-cancel]');

    if (customPeriodToggle && customPeriodPanel && customPeriodToggle.dataset.bsBound !== '1') {
        customPeriodToggle.dataset.bsBound = '1';

        const setCustomPanelOpen = (open) => {
            customPeriodPanel.classList.toggle('is-open', open);
            customPeriodPanel.hidden = !open;
            customPeriodToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };

        customPeriodToggle.addEventListener('click', (event) => {
            event.preventDefault();
            setCustomPanelOpen(customPeriodPanel.hidden);
        });

        if (customPeriodCancel) {
            customPeriodCancel.addEventListener('click', () => {
                setCustomPanelOpen(false);
                customPeriodToggle.focus();
            });
        }

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !customPeriodPanel.hidden) {
                setCustomPanelOpen(false);
                customPeriodToggle.focus();
            }
        });
    }
};

/**
 * Tải từng phần (Progressive Enhancement) cho phân trang bảng Tồn kho & Lô FIFO trên `/quan-tri/kho-hang`.
 * Giữ nguyên vị trí cuộn trang và chỉ thay thế `[data-wh-table-section]`, có fallback điều hướng đầy đủ.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initWarehousePartialPagination = (root = document) => {
    if (document.documentElement.dataset.bsWhPaginationBound === '1') {
        return;
    }

    if (!root.querySelector('[data-inventory-page] [data-wh-table-section]')) {
        return;
    }

    document.documentElement.dataset.bsWhPaginationBound = '1';

    document.addEventListener('click', async (event) => {
        const link = event.target?.closest?.('[data-wh-table-section] .bs-ad-pagination-wrap a[href]');
        if (!link) {
            return;
        }

        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const section = link.closest('[data-wh-table-section]');
        const sectionName = section?.getAttribute('data-wh-table-section');
        const targetUrl = link.getAttribute('href');
        if (!section || !sectionName || !targetUrl) {
            return;
        }

        event.preventDefault();
        section.setAttribute('aria-busy', 'true');
        section.style.opacity = '0.68';

        try {
            const response = await fetch(targetUrl, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'text/html',
                },
            });

            if (!response.ok) {
                window.location.assign(targetUrl);
                return;
            }

            const html = await response.text();
            const parsedDoc = new DOMParser().parseFromString(html, 'text/html');
            const freshSection = parsedDoc.querySelector(`[data-wh-table-section="${sectionName}"]`);

            if (!freshSection) {
                window.location.assign(targetUrl);
                return;
            }

            section.innerHTML = freshSection.innerHTML;
            const viewport = section.querySelector('.bs-wh-table-viewport');
            if (viewport) {
                viewport.scrollTop = 0;
            }

            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState({}, '', targetUrl);
            }
        } catch {
            window.location.assign(targetUrl);
        } finally {
            section.removeAttribute('aria-busy');
            section.style.opacity = '';
        }
    });
};

/**
 * Điều khiển các hộp thoại Quản lý kho hàng (`#inventory-receive-dialog`, `#inventory-issue-dialog`,
 * `#inventory-adjust-dialog`, `#inventory-quick-receive-dialog`, `#inventory-bulk-receive-dialog`, `#inventory-lot-detail-dialog`).
 * Dùng event delegation trên `document` để tương thích với phân trang AJAX từng phần.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initWarehouseModals = (root = document) => {
    if (document.documentElement.dataset.bsWhModalsBound === '1') {
        return;
    }

    const pageRoot = root.querySelector('[data-inventory-page]');
    if (!pageRoot) {
        return;
    }

    document.documentElement.dataset.bsWhModalsBound = '1';

    const formatInt = (n) => new Intl.NumberFormat('vi-VN').format(Number(n) || 0);
    const makeUuid = () => {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return `inv-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
    };

    const dialogIds = [
        'inventory-receive-dialog',
        'inventory-issue-dialog',
        'inventory-adjust-dialog',
        'inventory-quick-receive-dialog',
        'inventory-bulk-receive-dialog',
        'inventory-lot-detail-dialog',
    ];

    const getDialog = (id) => document.getElementById(id);

    const updateSinglePreview = (type, dialog, currentStock) => {
        const qtyInput = dialog.querySelector('[data-inv-qty]');
        const previewEl = dialog.querySelector('[data-inv-preview]');
        if (!qtyInput || !previewEl) {
            return;
        }

        const val = parseInt(qtyInput.value, 10);
        if (Number.isNaN(val)) {
            previewEl.textContent = 'Nhập số hợp lệ';
            return;
        }

        if (type === 'receive' || type === 'quick-receive') {
            const safeVal = Math.max(0, val);
            const after = currentStock + safeVal;
            previewEl.textContent = `Sau nhập: ${formatInt(currentStock)} → ${formatInt(after)} cuốn (+${formatInt(safeVal)})`;
        } else if (type === 'issue') {
            const safeVal = Math.max(0, val);
            const after = currentStock - safeVal;
            previewEl.textContent = after < 0
                ? `Vượt tồn kho hiện có (${formatInt(currentStock)} cuốn)`
                : `Sau xuất: ${formatInt(currentStock)} → ${formatInt(after)} cuốn (-${formatInt(safeVal)})`;
        } else if (type === 'adjust') {
            const delta = val - currentStock;
            const sign = delta > 0 ? '+' : '';
            previewEl.textContent = `Sau điều chỉnh: ${formatInt(currentStock)} → ${formatInt(val)} cuốn (${sign}${formatInt(delta)})`;
        }
    };

    const openNativeDialog = (dialog, opener) => {
        if (!dialog || typeof dialog.showModal !== 'function') {
            return;
        }
        dialog.__returnFocusEl = opener || document.activeElement;
        dialog.showModal();
    };

    // Quick single-edition receive selector synchronization
    const quickDialog = getDialog('inventory-quick-receive-dialog');
    if (quickDialog) {
        const quickForm = quickDialog.querySelector('form');
        const quickSelect = quickDialog.querySelector('[data-inv-quick-edition]');
        const quickQty = quickDialog.querySelector('[data-inv-qty]');
        const quickCurrent = quickDialog.querySelector('[data-inv-current]');

        const syncQuickEdition = () => {
            if (!quickSelect || !quickForm) {
                return;
            }
            const opt = quickSelect.selectedOptions?.[0];
            const actionUrl = opt?.getAttribute('data-receive-url') || '';
            const currentStock = parseInt(opt?.getAttribute('data-current-stock') || '0', 10);
            quickForm.action = actionUrl;
            if (quickCurrent) {
                quickCurrent.textContent = formatInt(currentStock);
            }
            updateSinglePreview('quick-receive', quickDialog, currentStock);
        };

        quickSelect?.addEventListener('change', syncQuickEdition);
        quickQty?.addEventListener('input', () => {
            const opt = quickSelect?.selectedOptions?.[0];
            const currentStock = parseInt(opt?.getAttribute('data-current-stock') || '0', 10);
            updateSinglePreview('quick-receive', quickDialog, currentStock);
        });
    }

    // Bulk receive modal dynamic rows
    const bulkDialog = getDialog('inventory-bulk-receive-dialog');
    const bulkRowsContainer = bulkDialog?.querySelector('[data-inv-bulk-rows]') || null;
    const bulkRowTemplate = document.getElementById('inv-bulk-row-template');
    const bulkSummary = bulkDialog?.querySelector('[data-inv-bulk-summary]') || null;
    let bulkRowCounter = 0;

    const updateBulkSummary = () => {
        if (!bulkRowsContainer || !bulkSummary) {
            return;
        }
        const rows = Array.from(bulkRowsContainer.querySelectorAll('[data-inv-bulk-row]'));
        let validCount = 0;
        let totalQty = 0;
        const seen = new Set();
        let hasDuplicate = false;

        rows.forEach((row) => {
            const ed = row.querySelector('[data-inv-bulk-edition]')?.value || '';
            const qty = parseInt(row.querySelector('[data-inv-bulk-qty]')?.value || '0', 10);
            if (ed !== '') {
                if (seen.has(ed)) {
                    hasDuplicate = true;
                }
                seen.add(ed);
                validCount += 1;
                if (!Number.isNaN(qty) && qty > 0) {
                    totalQty += qty;
                }
            }
        });

        const dupNotice = hasDuplicate
            ? ' · <span class="text-[#D70015] font-medium">Lưu ý: Có phiên bản bị chọn trùng dòng.</span>'
            : '';
        bulkSummary.innerHTML = `Đang chọn <strong>${formatInt(validCount)}</strong> phiên bản · Tổng nhập thêm: <strong class="text-[#248A3D]">+${formatInt(totalQty)} cuốn</strong>${dupNotice}`;
    };

    const addBulkRow = () => {
        if (!bulkRowsContainer || !bulkRowTemplate) {
            return;
        }
        const html = bulkRowTemplate.innerHTML.replace(/__INDEX__/g, String(bulkRowCounter++));
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html.trim();
        const row = wrapper.firstElementChild;
        if (!row) {
            return;
        }

        row.querySelector('[data-inv-bulk-edition]')?.addEventListener('change', updateBulkSummary);
        row.querySelector('[data-inv-bulk-qty]')?.addEventListener('input', updateBulkSummary);
        row.querySelector('[data-inv-bulk-remove]')?.addEventListener('click', () => {
            if (bulkRowsContainer.querySelectorAll('[data-inv-bulk-row]').length > 1) {
                row.remove();
                updateBulkSummary();
            }
        });

        bulkRowsContainer.appendChild(row);
        updateBulkSummary();
    };

    bulkDialog?.querySelector('[data-inv-bulk-add]')?.addEventListener('click', addBulkRow);

    // Close / backdrop handlers for all native dialogs
    dialogIds.forEach((id) => {
        const dialog = getDialog(id);
        if (!dialog) {
            return;
        }
        dialog.querySelectorAll('[data-inv-close]').forEach((closeBtn) => {
            closeBtn.addEventListener('click', () => dialog.close());
        });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                dialog.close();
            }
        });
        dialog.addEventListener('close', () => {
            const ret = dialog.__returnFocusEl;
            if (ret && typeof ret.focus === 'function' && document.contains(ret)) {
                ret.focus();
            }
        });
    });

    // Event delegation on document for action buttons (works seamlessly across AJAX swaps)
    document.addEventListener('click', (event) => {
        const actionBtn = event.target?.closest?.('[data-inv-action]');
        if (actionBtn) {
            const type = actionBtn.getAttribute('data-inv-action');
            const dialog = type === 'receive'
                ? getDialog('inventory-receive-dialog')
                : type === 'issue'
                    ? getDialog('inventory-issue-dialog')
                    : type === 'adjust'
                        ? getDialog('inventory-adjust-dialog')
                        : null;
            if (!dialog) {
                return;
            }

            const form = dialog.querySelector('form');
            const currentStock = parseInt(actionBtn.getAttribute('data-current-stock') || '0', 10);
            const title = actionBtn.getAttribute('data-edition-title') || '';
            const label = actionBtn.getAttribute('data-edition-label') || '';
            const sku = actionBtn.getAttribute('data-edition-sku') || '';

            if (form) {
                form.action = actionBtn.getAttribute('data-action-url') || '';
                form.reset();
                const idemInput = form.querySelector('[data-inv-idem]');
                if (idemInput) {
                    idemInput.value = makeUuid();
                }
            }

            const metaEl = dialog.querySelector('[data-inv-meta]');
            if (metaEl) {
                metaEl.textContent = `${title} — ${label} (SKU: ${sku})`;
            }
            const currentEl = dialog.querySelector('[data-inv-current]');
            if (currentEl) {
                currentEl.textContent = formatInt(currentStock);
            }

            const qtyInput = dialog.querySelector('[data-inv-qty]');
            if (qtyInput) {
                if (type === 'adjust') {
                    qtyInput.value = String(currentStock);
                } else if (type === 'issue') {
                    qtyInput.max = String(Math.max(1, currentStock));
                    qtyInput.value = '1';
                } else {
                    qtyInput.value = '10';
                }
                qtyInput.oninput = () => updateSinglePreview(type, dialog, currentStock);
            }

            updateSinglePreview(type, dialog, currentStock);
            openNativeDialog(dialog, actionBtn);
            return;
        }

        const quickBtn = event.target?.closest?.('[data-inv-open-quick-receive]');
        if (quickBtn && quickDialog) {
            const form = quickDialog.querySelector('form');
            form?.reset();
            const idemInput = quickDialog.querySelector('[data-inv-idem]');
            if (idemInput) {
                idemInput.value = makeUuid();
            }
            const quickSelect = quickDialog.querySelector('[data-inv-quick-edition]');
            if (quickSelect) {
                quickSelect.dispatchEvent(new Event('change'));
            }
            openNativeDialog(quickDialog, quickBtn);
            return;
        }

        const bulkBtn = event.target?.closest?.('[data-inv-open-bulk]');
        if (bulkBtn && bulkDialog) {
            const form = bulkDialog.querySelector('form');
            form?.reset();
            const idemInput = bulkDialog.querySelector('[data-inv-idem]');
            if (idemInput) {
                idemInput.value = makeUuid();
            }
            if (bulkRowsContainer) {
                bulkRowsContainer.innerHTML = '';
                bulkRowCounter = 0;
                addBulkRow();
            }
            openNativeDialog(bulkDialog, bulkBtn);
            return;
        }

        const lotBtn = event.target?.closest?.('[data-lot-detail]');
        if (lotBtn) {
            const lotDialog = getDialog('inventory-lot-detail-dialog');
            if (!lotDialog) {
                return;
            }
            const setText = (attr, value) => {
                const el = lotDialog.querySelector(`[data-lot-field="${attr}"]`);
                if (el) {
                    el.textContent = value || '—';
                }
            };
            setText('lot_code', lotBtn.getAttribute('data-lot-code'));
            setText('book_title', lotBtn.getAttribute('data-lot-book'));
            setText('branch', lotBtn.getAttribute('data-lot-branch'));
            setText('origin', lotBtn.getAttribute('data-lot-origin'));
            setText('acquired_at', lotBtn.getAttribute('data-lot-acquired'));
            setText('unit_cost', lotBtn.getAttribute('data-lot-cost'));
            setText('quantities', lotBtn.getAttribute('data-lot-quantities'));
            setText('supplier', lotBtn.getAttribute('data-lot-supplier'));
            setText('po', lotBtn.getAttribute('data-lot-po'));
            setText('receipt', lotBtn.getAttribute('data-lot-receipt'));
            setText('source_lot', lotBtn.getAttribute('data-lot-source'));
            setText('notes', lotBtn.getAttribute('data-lot-notes'));
            openNativeDialog(lotDialog, lotBtn);
        }
    });
};

/**
 * Bộ điều khiển Vanilla JS thuần (progressive enhancement, không phụ thuộc Alpine runtime)
 * cho biểu mẫu Tạo Phiếu Điều chuyển Nội bộ Hợp nhất (`/quan-tri/dieu-chuyen/tao-moi`).
 *
 * Luồng tương tác:
 * - Chuyển phương thức (`single` 1 chặng / `two_leg` 2 chặng qua Kho trung tâm).
 * - Hai thẻ điểm kho (Kho xuất | nút đảo chiều ⇄ | Kho nhận):
 *   * 1 chặng: đảo chiều `central_to_branch` <-> `branch_to_central` và bảo toàn chi nhánh bán lẻ đã chọn.
 *   * 2 chặng: hoán đổi trực tiếp `twoLegSourceId` <-> `twoLegDestId` và giữ nguyên 2 chi nhánh hợp lệ.
 * - Cập nhật đồng bộ cặp trường ẩn duy nhất (`source_branch_id`, `destination_branch_id`),
 *   `form.action`, xem trước tuyến, tồn khả dụng theo kho xuất (`branchStockMap`),
 *   kiểm tra trùng phiên bản / vượt tồn (không tự giảm hay xóa dòng) và khóa/mở nút gửi.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initTransferCreateForm = (root = document) => {
    const form = root.querySelector('form[data-transfer-form]');
    if (!form || form.dataset.bsTransferBound === '1') {
        return;
    }
    form.dataset.bsTransferBound = '1';

    const configEl = form.querySelector('script[data-transfer-config]');
    if (!configEl) {
        return;
    }

    let config = {};
    try {
        config = JSON.parse(configEl.textContent || '{}');
    } catch {
        config = {};
    }

    const canUseTwoLeg = Boolean(config.canUseTwoLeg);
    const centralBranchId = String(config.centralBranchId ?? '');
    const centralBranchName = String(config.centralBranchName ?? 'Kho Trung tâm Book_Store');
    const retailBranches = Array.isArray(config.retailBranches) ? config.retailBranches : [];
    const editions = Array.isArray(config.editions) ? config.editions : [];
    const editionsById = new Map(editions.map((ed) => [String(ed.id), ed]));
    const branchStockMap = config.branchStockMap && typeof config.branchStockMap === 'object' ? config.branchStockMap : {};
    const singleAction = String(config.singleAction ?? form.getAttribute('action') ?? '');
    const twoLegAction = String(config.twoLegAction ?? singleAction);

    const state = {
        mode: canUseTwoLeg && config.initialMode === 'two_leg' ? 'two_leg' : 'single',
        direction: config.initialDirection === 'branch_to_central' ? 'branch_to_central' : 'central_to_branch',
        retailBranchId: String(config.initialRetailBranchId ?? ''),
        twoLegSourceId: String(config.initialTwoLegSourceId ?? ''),
        twoLegDestId: String(config.initialTwoLegDestId ?? ''),
        submitting: false,
    };

    const modeInput = form.querySelector('[data-transfer-mode-input]');
    const directionInput = form.querySelector('[data-transfer-direction-input]');
    const sourceInput = form.querySelector('[data-transfer-source-input]');
    const destInput = form.querySelector('[data-transfer-dest-input]');

    const modeRadios = Array.from(form.querySelectorAll('[data-transfer-mode-radio]'));
    const modeCards = Array.from(form.querySelectorAll('[data-transfer-mode-card]'));
    const swapBtn = form.querySelector('[data-transfer-swap]');

    const sourceCentral = form.querySelector('[data-source-central]');
    const sourceCentralBadge = form.querySelector('[data-source-central-badge]');
    const sourceRetailWrap = form.querySelector('[data-source-retail]');
    const sourceRetailBadge = form.querySelector('[data-source-retail-badge]');
    const sourceRetailSelect = form.querySelector('[data-source-retail-select]');

    const destCentral = form.querySelector('[data-dest-central]');
    const destCentralBadge = form.querySelector('[data-dest-central-badge]');
    const destRetailWrap = form.querySelector('[data-dest-retail]');
    const destRetailBadge = form.querySelector('[data-dest-retail-badge]');
    const destRetailSelect = form.querySelector('[data-dest-retail-select]');

    const sameBranchError = form.querySelector('[data-transfer-same-branch-error]');
    const previewPrefix = form.querySelector('[data-preview-prefix]');
    const previewSource = form.querySelector('[data-preview-source]');
    const previewHub = form.querySelector('[data-preview-hub]');
    const previewHubArrow = form.querySelector('[data-preview-hub-arrow]');
    const previewDest = form.querySelector('[data-preview-dest]');
    const previewTwoLegNote = form.querySelector('[data-preview-two-leg-note]');

    const rowsContainer = form.querySelector('[data-transfer-rows]');
    const rowTemplate = form.querySelector('#transfer-item-row-template');
    const addRowBtn = form.querySelector('[data-transfer-add-row]');

    const distinctCountEl = form.querySelector('[data-transfer-distinct-count]');
    const totalUnitsEl = form.querySelector('[data-transfer-total-units]');
    const validityStatusEl = form.querySelector('[data-transfer-validity-status]');
    const submitBtn = form.querySelector('[data-transfer-submit]');
    const submitLabelEl = form.querySelector('[data-transfer-submit-label]');

    const formatInt = (value) => new Intl.NumberFormat('vi-VN').format(Number(value) || 0);

    const getEffectiveSourceId = () => {
        if (state.mode === 'two_leg') {
            return state.twoLegSourceId;
        }
        return state.direction === 'central_to_branch' ? centralBranchId : state.retailBranchId;
    };

    const getEffectiveDestId = () => {
        if (state.mode === 'two_leg') {
            return state.twoLegDestId;
        }
        return state.direction === 'central_to_branch' ? state.retailBranchId : centralBranchId;
    };

    const resolveBranchName = (branchId) => {
        const key = String(branchId ?? '');
        if (!key) {
            return 'Chưa chọn';
        }
        if (key === centralBranchId) {
            return centralBranchName;
        }
        const found = retailBranches.find((b) => String(b.id) === key);
        return found ? String(found.name) : `#${key}`;
    };

    const getAvailableAtSource = (sourceId, editionId) => {
        const sKey = String(sourceId ?? '');
        const eKey = String(editionId ?? '');
        if (!sKey || !eKey) {
            return null;
        }
        const branchMap = branchStockMap[sKey];
        if (!branchMap || typeof branchMap !== 'object') {
            return 0;
        }
        return Number(branchMap[eKey] ?? 0);
    };

    const getRows = () => (rowsContainer ? Array.from(rowsContainer.querySelectorAll('[data-transfer-row]')) : []);

    const reindexRows = () => {
        const rows = getRows();
        rows.forEach((row, index) => {
            const edSelect = row.querySelector('[data-row-edition]');
            const edLabel = row.querySelector('[data-row-edition-label]');
            const qtyInput = row.querySelector('[data-row-qty]');
            const qtyLabel = row.querySelector('[data-row-qty-label]');
            const removeBtn = row.querySelector('[data-row-remove]');

            if (edSelect) {
                edSelect.id = `transfer-edition-${index}`;
                edSelect.name = `items[${index}][book_edition_id]`;
            }
            if (edLabel) {
                edLabel.setAttribute('for', `transfer-edition-${index}`);
            }
            if (qtyInput) {
                qtyInput.id = `transfer-qty-${index}`;
                qtyInput.name = `items[${index}][quantity]`;
            }
            if (qtyLabel) {
                qtyLabel.setAttribute('for', `transfer-qty-${index}`);
            }
            if (removeBtn) {
                removeBtn.disabled = rows.length <= 1;
            }
        });
    };

    const renderCover = (coverContainer, meta) => {
        if (!coverContainer) {
            return;
        }
        coverContainer.innerHTML = '';
        if (meta && meta.cover_url) {
            const thumb = document.createElement('div');
            thumb.className = 'bs-ad-book-thumb';
            const img = document.createElement('img');
            img.src = meta.cover_url;
            img.alt = meta.title || 'Ảnh bìa sách';
            thumb.appendChild(img);
            coverContainer.appendChild(thumb);
        } else {
            const placeholder = document.createElement('div');
            placeholder.className = 'bs-ad-book-thumb-placeholder';
            placeholder.setAttribute('aria-hidden', 'true');
            const title = (meta && meta.title ? String(meta.title) : 'BK').trim();
            placeholder.textContent = title.slice(0, 2).toUpperCase() || 'BK';
            coverContainer.appendChild(placeholder);
        }
    };

    const formatEditionOptionText = (ed, sourceId) => {
        const base = `${ed.title} — ${ed.edition_label} (SKU: ${ed.sku})`;
        if (!sourceId) {
            return `${base} — Chọn kho xuất để xem tồn`;
        }
        const avail = getAvailableAtSource(sourceId, ed.id);
        if (avail <= 0) {
            return `${base} — Hết hàng (0 cuốn)`;
        }
        return `${base} — Tồn khả dụng: ${formatInt(avail)} cuốn`;
    };

    const syncEditionOptionLabels = (effectiveSourceId) => {
        const rows = getRows();
        rows.forEach((row) => {
            const edSelect = row.querySelector('[data-row-edition]');
            if (!edSelect) {
                return;
            }
            Array.from(edSelect.options).forEach((opt) => {
                if (!opt.value) {
                    return;
                }
                const meta = editionsById.get(String(opt.value));
                if (meta) {
                    opt.textContent = formatEditionOptionText(meta, effectiveSourceId);
                }
            });
        });
    };

    let currentBlockingIssue = true;

    const syncAll = () => {
        const isTwoLeg = state.mode === 'two_leg';
        const isCentralSource = !isTwoLeg && state.direction === 'central_to_branch';
        const isCentralDest = !isTwoLeg && state.direction === 'branch_to_central';

        // 1. Mode cards & radio checked states
        modeRadios.forEach((radio) => {
            radio.checked = radio.value === state.mode;
        });
        modeCards.forEach((card) => {
            const cardMode = card.getAttribute('data-transfer-mode-card');
            card.classList.toggle('is-selected', cardMode === state.mode);
            card.setAttribute('aria-checked', cardMode === state.mode ? 'true' : 'false');
        });

        // 2. Endpoint cards (Kho xuất | ⇄ | Kho nhận)
        sourceCentral?.classList.toggle('bs-hidden', !isCentralSource);
        sourceCentralBadge?.classList.toggle('bs-hidden', !isCentralSource);
        sourceRetailWrap?.classList.toggle('bs-hidden', isCentralSource);
        sourceRetailBadge?.classList.toggle('bs-hidden', isCentralSource);

        destCentral?.classList.toggle('bs-hidden', !isCentralDest);
        destCentralBadge?.classList.toggle('bs-hidden', !isCentralDest);
        destRetailWrap?.classList.toggle('bs-hidden', isCentralDest);
        destRetailBadge?.classList.toggle('bs-hidden', isCentralDest);

        if (sourceRetailSelect) {
            sourceRetailSelect.value = isTwoLeg ? state.twoLegSourceId : (isCentralDest ? state.retailBranchId : '');
        }
        if (destRetailSelect) {
            destRetailSelect.value = isTwoLeg ? state.twoLegDestId : (isCentralSource ? state.retailBranchId : '');
        }

        // 3. Authoritative hidden fields & form action
        const effectiveSourceId = getEffectiveSourceId();
        const effectiveDestId = getEffectiveDestId();

        // Cập nhật nhãn tồn khả dụng theo kho xuất trực tiếp bên trong từng <option>
        syncEditionOptionLabels(effectiveSourceId);

        if (modeInput) {
            modeInput.value = state.mode;
        }
        if (directionInput) {
            directionInput.value = state.direction;
        }
        if (sourceInput) {
            sourceInput.value = effectiveSourceId;
        }
        if (destInput) {
            destInput.value = effectiveDestId;
        }
        form.setAttribute('action', isTwoLeg ? twoLegAction : singleAction);

        // 4. Route preview & same-branch validation
        const hasSameRetailPair = isTwoLeg && Boolean(state.twoLegSourceId) && state.twoLegSourceId === state.twoLegDestId;
        sameBranchError?.classList.toggle('bs-hidden', !hasSameRetailPair);

        if (previewPrefix) {
            previewPrefix.textContent = isTwoLeg ? 'Tuyến 2 chặng:' : 'Tuyến 1 chặng:';
        }
        if (previewSource) {
            previewSource.textContent = resolveBranchName(effectiveSourceId);
        }
        if (previewDest) {
            previewDest.textContent = resolveBranchName(effectiveDestId);
        }
        previewHub?.classList.toggle('bs-hidden', !isTwoLeg);
        previewHubArrow?.classList.toggle('bs-hidden', !isTwoLeg);
        previewTwoLegNote?.classList.toggle('bs-hidden', !isTwoLeg);

        // 5. Revalidate all book rows against effectiveSourceId (NEVER silently alter quantities or delete rows!)
        const rows = getRows();
        const editionCounts = new Map();
        rows.forEach((row) => {
            const eid = String(row.querySelector('[data-row-edition]')?.value ?? '');
            if (eid) {
                editionCounts.set(eid, (editionCounts.get(eid) || 0) + 1);
            }
        });

        let hasDuplicate = false;
        let hasOverStock = false;
        let hasIncompleteRow = false;
        let totalUnits = 0;

        rows.forEach((row) => {
            const edSelect = row.querySelector('[data-row-edition]');
            const qtyInput = row.querySelector('[data-row-qty]');
            const coverEl = row.querySelector('[data-row-cover]');
            const stockEl = row.querySelector('[data-row-stock]');
            const errorsWrap = row.querySelector('[data-row-errors]');
            const dupErrEl = row.querySelector('[data-row-dup-error]');
            const stockErrEl = row.querySelector('[data-row-stock-error]');

            const eid = String(edSelect?.value ?? '');
            const rawQty = parseInt(String(qtyInput?.value ?? ''), 10);
            const qty = Number.isNaN(rawQty) ? 0 : rawQty;
            if (qty > 0) {
                totalUnits += qty;
            }

            const meta = eid ? editionsById.get(eid) || null : null;
            renderCover(coverEl, meta);

            const isDup = Boolean(eid) && (editionCounts.get(eid) || 0) > 1;
            const avail = getAvailableAtSource(effectiveSourceId, eid);
            const isOver = Boolean(eid) && avail !== null && qty > avail;
            const isOutOfStock = Boolean(eid) && avail !== null && avail <= 0;

            if (isDup) {
                hasDuplicate = true;
            }
            if (isOver || isOutOfStock) {
                hasOverStock = true;
            }
            if (!eid || qty < 1) {
                hasIncompleteRow = true;
            }

            if (stockEl) {
                if (!eid) {
                    stockEl.className = 'text-xs text-[#6E6E73]';
                    stockEl.textContent = 'Chọn phiên bản sách để kiểm tra tồn khả dụng';
                } else if (avail === null) {
                    stockEl.className = 'text-xs text-[#6E6E73]';
                    stockEl.textContent = 'Chọn kho xuất để xem tồn khả dụng';
                } else {
                    const isDanger = isOver || isOutOfStock;
                    stockEl.className = isDanger
                        ? 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold bg-[#FEF2F2] text-[#B91C1C] border border-[#FECACA]'
                        : 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold bg-[#EDF6F1] text-[#1E4D3B] border border-[#C6DFD1]';
                    stockEl.textContent = `${formatInt(avail)} cuốn khả dụng tại kho xuất`;
                }
            }

            edSelect?.classList.toggle('bs-ad-input-error', isDup);
            qtyInput?.classList.toggle('bs-ad-input-error', isOver || (Boolean(eid) && qty < 1));

            dupErrEl?.classList.toggle('bs-hidden', !isDup);
            if (stockErrEl) {
                if (isOutOfStock) {
                    stockErrEl.textContent = `Kho xuất (${resolveBranchName(effectiveSourceId)}) hiện không còn tồn khả dụng cho phiên bản này.`;
                    stockErrEl.classList.remove('bs-hidden');
                } else if (isOver) {
                    stockErrEl.textContent = `Số lượng yêu cầu (${formatInt(qty)} cuốn) vượt quá tồn khả dụng tại kho xuất (${formatInt(avail)} cuốn).`;
                    stockErrEl.classList.remove('bs-hidden');
                } else {
                    stockErrEl.textContent = '';
                    stockErrEl.classList.add('bs-hidden');
                }
            }

            errorsWrap?.classList.toggle('bs-hidden', !(isDup || isOver || isOutOfStock));
        });

        // 6. Summary & form validity
        if (distinctCountEl) {
            distinctCountEl.textContent = formatInt(editionCounts.size);
        }
        if (totalUnitsEl) {
            totalUnitsEl.textContent = formatInt(totalUnits);
        }

        const missingEndpoints = !effectiveSourceId || !effectiveDestId;
        const sameEndpoints = !missingEndpoints && effectiveSourceId === effectiveDestId;
        currentBlockingIssue = missingEndpoints || sameEndpoints || hasDuplicate || hasOverStock || hasIncompleteRow || rows.length === 0;

        if (validityStatusEl) {
            let statusText = 'Tuyến và số lượng hợp lệ, sẵn sàng lập phiếu';
            if (missingEndpoints) {
                statusText = 'Chưa chọn đủ kho xuất và kho nhận';
            } else if (sameEndpoints) {
                statusText = 'Kho nhận phải khác kho xuất';
            } else if (hasDuplicate) {
                statusText = 'Có phiên bản sách bị chọn trùng';
            } else if (hasOverStock) {
                statusText = 'Có dòng vượt tồn khả dụng tại kho xuất';
            } else if (hasIncompleteRow) {
                statusText = 'Vui lòng chọn đủ phiên bản sách và số lượng tối thiểu 1 cuốn';
            }
            validityStatusEl.textContent = statusText;
            validityStatusEl.className = currentBlockingIssue
                ? 'inline-flex items-center font-medium text-[#B45309]'
                : 'inline-flex items-center font-medium text-[#1E4D3B]';
        }

        if (submitBtn) {
            submitBtn.disabled = currentBlockingIssue || state.submitting;
            submitBtn.setAttribute('aria-busy', state.submitting ? 'true' : 'false');
        }
        if (submitLabelEl) {
            submitLabelEl.textContent = state.submitting
                ? 'Đang xử lý...'
                : (isTwoLeg ? 'Tạo chuỗi 2 chặng qua Kho trung tâm' : 'Tạo phiếu điều chuyển 1 chặng');
        }
    };

    // Event: Switch transfer method freely between eligible mutually exclusive choices
    const setTransferMode = (nextMode) => {
        const resolved = nextMode === 'two_leg' && canUseTwoLeg ? 'two_leg' : 'single';
        if (state.mode !== resolved) {
            state.mode = resolved;
        }
        syncAll();
    };

    modeRadios.forEach((radio) => {
        radio.addEventListener('change', () => {
            if (radio.disabled) {
                return;
            }
            setTransferMode(radio.value);
        });
    });

    modeCards.forEach((card) => {
        card.addEventListener('click', (event) => {
            const radio = card.querySelector('[data-transfer-mode-radio]');
            if (!radio || radio.disabled) {
                event.preventDefault();
                return;
            }
            if (event.target !== radio) {
                radio.checked = true;
            }
            setTransferMode(radio.value);
        });
    });

    // Event: Swap button ⇄
    swapBtn?.addEventListener('click', () => {
        if (state.mode === 'two_leg') {
            const prevSource = state.twoLegSourceId;
            state.twoLegSourceId = state.twoLegDestId;
            state.twoLegDestId = prevSource;
        } else {
            state.direction = state.direction === 'central_to_branch' ? 'branch_to_central' : 'central_to_branch';
        }
        syncAll();
    });

    // Event: Source retail selector change
    sourceRetailSelect?.addEventListener('change', () => {
        if (state.mode === 'two_leg') {
            state.twoLegSourceId = sourceRetailSelect.value;
        } else {
            state.retailBranchId = sourceRetailSelect.value;
        }
        syncAll();
    });

    // Event: Destination retail selector change
    destRetailSelect?.addEventListener('change', () => {
        if (state.mode === 'two_leg') {
            state.twoLegDestId = destRetailSelect.value;
        } else {
            state.retailBranchId = destRetailSelect.value;
        }
        syncAll();
    });

    // Event: Add book row
    addRowBtn?.addEventListener('click', () => {
        if (!rowsContainer || !rowTemplate) {
            return;
        }
        const nextIndex = getRows().length;
        const html = rowTemplate.innerHTML.replace(/__INDEX__/g, String(nextIndex));
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html.trim();
        const newRow = wrapper.firstElementChild;
        if (!newRow) {
            return;
        }
        rowsContainer.appendChild(newRow);
        reindexRows();
        syncAll();
        newRow.querySelector('[data-row-edition]')?.focus();
    });

    // Delegated events inside rowsContainer
    rowsContainer?.addEventListener('change', (event) => {
        if (event.target?.matches?.('[data-row-edition], [data-row-qty]')) {
            syncAll();
        }
    });

    rowsContainer?.addEventListener('input', (event) => {
        if (event.target?.matches?.('[data-row-qty]')) {
            syncAll();
        }
    });

    rowsContainer?.addEventListener('click', (event) => {
        const removeBtn = event.target?.closest?.('[data-row-remove]');
        if (!removeBtn) {
            return;
        }
        const rows = getRows();
        if (rows.length <= 1) {
            return;
        }
        const row = removeBtn.closest('[data-transfer-row]');
        if (row) {
            row.remove();
            reindexRows();
            syncAll();
        }
    });

    // Form submit guard
    form.addEventListener('submit', (event) => {
        syncAll();
        if (state.submitting || currentBlockingIssue) {
            event.preventDefault();
            return;
        }
        state.submitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
        }
        if (submitLabelEl) {
            submitLabelEl.textContent = 'Đang xử lý...';
        }
    });

    reindexRows();
    syncAll();
};

/**
 * Bộ điều khiển Vanilla JS thuần (không phụ thuộc Alpine runtime)
 * cho biểu mẫu Lập Đơn đặt mua hàng đa dòng (`/quan-tri/nhap-hang/tao-moi`).
 *
 * Luồng tương tác:
 * Thêm/xóa dòng sản phẩm (`+ Thêm dòng sản phẩm` / `Xóa`) -> Tính thành tiền từng dòng & tổng cộng VNĐ tham khảo
 * -> Cảnh báo phiên bản sách trùng dòng -> Chặn gửi trùng khi submit.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initPurchaseOrderCreateForm = (root = document) => {
    const form = root.querySelector('form[data-po-form]');
    if (!form || form.dataset.bsPoBound === '1') {
        return;
    }
    form.dataset.bsPoBound = '1';

    const rowsContainer = form.querySelector('[data-po-rows]');
    const rowTemplate = form.querySelector('#po-item-row-template');
    const addRowBtn = form.querySelector('[data-po-add-row]');
    const rowCountEl = form.querySelector('[data-po-row-count]');
    const totalUnitsEl = form.querySelector('[data-po-total-units]');
    const grandTotalEl = form.querySelector('[data-po-grand-total]');
    const submitBtn = form.querySelector('[data-po-submit]');

    let submitting = false;

    const formatInt = (value) => new Intl.NumberFormat('vi-VN').format(Math.max(0, Math.round(Number(value) || 0)));
    const formatVnd = (value) => `${formatInt(value)} ₫`;

    const getRows = () => (rowsContainer ? Array.from(rowsContainer.querySelectorAll('[data-po-row]')) : []);

    const reindexRows = () => {
        const rows = getRows();
        rows.forEach((row, index) => {
            const edSelect = row.querySelector('[data-po-edition]');
            const edLabel = row.querySelector('[data-po-edition-label]');
            const qtyInput = row.querySelector('[data-po-qty]');
            const qtyLabel = row.querySelector('[data-po-qty-label]');
            const costInput = row.querySelector('[data-po-cost]');
            const costLabel = row.querySelector('[data-po-cost-label]');
            const removeBtn = row.querySelector('[data-po-remove]');

            if (edSelect) {
                edSelect.id = `po-item-edition-${index}`;
                edSelect.name = `items[${index}][book_edition_id]`;
            }
            if (edLabel) {
                edLabel.setAttribute('for', `po-item-edition-${index}`);
            }
            if (qtyInput) {
                qtyInput.id = `po-item-qty-${index}`;
                qtyInput.name = `items[${index}][ordered_quantity]`;
            }
            if (qtyLabel) {
                qtyLabel.setAttribute('for', `po-item-qty-${index}`);
            }
            if (costInput) {
                costInput.id = `po-item-cost-${index}`;
                costInput.name = `items[${index}][unit_cost_vnd]`;
            }
            if (costLabel) {
                costLabel.setAttribute('for', `po-item-cost-${index}`);
            }
            if (removeBtn) {
                removeBtn.disabled = rows.length <= 1;
            }
        });
    };

    const syncTotals = () => {
        const rows = getRows();
        const editionCounts = new Map();
        rows.forEach((row) => {
            const eid = String(row.querySelector('[data-po-edition]')?.value ?? '');
            if (eid) {
                editionCounts.set(eid, (editionCounts.get(eid) || 0) + 1);
            }
        });

        let totalUnits = 0;
        let grandTotal = 0;

        rows.forEach((row) => {
            const edSelect = row.querySelector('[data-po-edition]');
            const qtyInput = row.querySelector('[data-po-qty]');
            const costInput = row.querySelector('[data-po-cost]');
            const lineTotalEl = row.querySelector('[data-po-line-total]');
            const dupErrEl = row.querySelector('[data-po-dup-error]');

            const eid = String(edSelect?.value ?? '');
            const qty = Math.max(0, parseInt(String(qtyInput?.value ?? '0'), 10) || 0);
            const cost = Math.max(0, parseInt(String(costInput?.value ?? '0'), 10) || 0);
            const lineTotal = qty * cost;

            totalUnits += qty;
            grandTotal += lineTotal;

            if (lineTotalEl) {
                lineTotalEl.textContent = formatVnd(lineTotal);
            }

            const isDup = Boolean(eid) && (editionCounts.get(eid) || 0) > 1;
            edSelect?.classList.toggle('bs-ad-input-error', isDup);
            dupErrEl?.classList.toggle('bs-hidden', !isDup);
        });

        if (rowCountEl) {
            rowCountEl.textContent = formatInt(rows.length);
        }
        if (totalUnitsEl) {
            totalUnitsEl.textContent = `${formatInt(totalUnits)} cuốn`;
        }
        if (grandTotalEl) {
            grandTotalEl.textContent = formatVnd(grandTotal);
        }
    };

    addRowBtn?.addEventListener('click', () => {
        if (!rowsContainer || !rowTemplate) {
            return;
        }
        const nextIndex = getRows().length;
        const html = rowTemplate.innerHTML.replace(/__INDEX__/g, String(nextIndex));
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html.trim();
        const newRow = wrapper.firstElementChild;
        if (!newRow) {
            return;
        }
        rowsContainer.appendChild(newRow);
        reindexRows();
        syncTotals();
        newRow.querySelector('[data-po-edition]')?.focus();
    });

    rowsContainer?.addEventListener('input', (event) => {
        if (event.target?.matches?.('[data-po-qty], [data-po-cost]')) {
            syncTotals();
        }
    });

    rowsContainer?.addEventListener('change', (event) => {
        if (event.target?.matches?.('[data-po-edition], [data-po-qty], [data-po-cost]')) {
            syncTotals();
        }
    });

    rowsContainer?.addEventListener('click', (event) => {
        const removeBtn = event.target?.closest?.('[data-po-remove]');
        if (!removeBtn) {
            return;
        }
        const rows = getRows();
        if (rows.length <= 1) {
            return;
        }
        const row = removeBtn.closest('[data-po-row]');
        if (row) {
            row.remove();
            reindexRows();
            syncTotals();
        }
    });

    form.addEventListener('submit', (event) => {
        if (submitting) {
            event.preventDefault();
            return;
        }
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) {
            event.preventDefault();
            return;
        }
        submitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            submitBtn.textContent = 'Đang lưu đơn...';
        }
    });

    reindexRows();
    syncTotals();
};

/**
 * Modal xác nhận toàn cục cho mọi thao tác thay đổi trạng thái nghiệp vụ Quản trị (`form[data-confirm-state]`).
 *
 * Luồng tương tác:
 * Submit `form[data-confirm-state]` -> Kiểm tra tính hợp lệ HTML5 trước (`reportValidity`)
 * -> Mở `#admin-state-confirm-modal` với tiêu đề, mô tả hậu quả và nút xác nhận (`primary` / `danger`)
 * -> Hủy bỏ / Escape / Click nền mờ sẽ đóng modal và trả tiêu điểm về nút kích hoạt
 * -> Xác nhận sẽ gắn `bsConfirmBypass = '1'` và gửi form kèm đầy đủ CSRF + dữ liệu.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
const initAdminStateConfirmModal = (root = document) => {
    if (document.documentElement.dataset.bsStateConfirmBound === '1') {
        return;
    }

    const modal = document.getElementById('admin-state-confirm-modal');
    if (!modal) {
        return;
    }

    document.documentElement.dataset.bsStateConfirmBound = '1';

    const titleEl = modal.querySelector('#admin-state-confirm-modal-title');
    const messageEl = modal.querySelector('[data-state-confirm-message]');
    const confirmBtn = modal.querySelector('[data-state-confirm-submit]');
    const cancelBtn = modal.querySelector('[data-state-confirm-cancel]');

    let pendingForm = null;
    let pendingTriggerEl = null;

    const resetPending = () => {
        pendingForm = null;
        if (confirmBtn) {
            confirmBtn.disabled = false;
            confirmBtn.removeAttribute('aria-busy');
        }
    };

    const closeConfirmModal = () => {
        modal.classList.add('bs-hidden');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        const focusTarget = pendingTriggerEl;
        pendingTriggerEl = null;
        resetPending();
        if (focusTarget && typeof focusTarget.focus === 'function' && document.contains(focusTarget)) {
            focusTarget.focus();
        }
    };

    const openConfirmModal = (form, submitter) => {
        pendingForm = form;
        pendingTriggerEl = submitter || document.activeElement;

        const title = form.getAttribute('data-confirm-title') || 'Xác nhận thay đổi trạng thái';
        const message = form.getAttribute('data-confirm-message') || 'Bạn có chắc chắn muốn thực hiện thao tác thay đổi trạng thái nghiệp vụ này?';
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
            closeConfirmModal();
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
        btn.addEventListener('click', closeConfirmModal);
    });

    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            closeConfirmModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.classList.contains('bs-hidden')) {
            closeConfirmModal();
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
        openConfirmModal(form, event.submitter || null);
    }, true);
};
