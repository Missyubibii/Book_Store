/**
 * Tương tác Vanilla JS cho:
 * 1. Lập phiếu điều chuyển tồn kho nội bộ kèm Lưới tồn kho tìm kiếm được (`/quan-tri/dieu-chuyen/tao-moi`).
 * 2. Chuyển tab nhẹ trên trang Chi tiết Chi nhánh (`/quan-tri/chi-nhanh/{branch}`).
 *
 * Quy tắc an toàn:
 * - Không dùng Alpine.js, không dùng `innerHTML`, mọi nút DOM đều tạo qua `document.createElement` + `textContent`.
 * - Dùng `AbortController` và debounce 300ms khi gọi `GET /quan-tri/dieu-chuyen/ton-kho`.
 * - Danh sách sách đã chọn lưu trong `Map` theo `book_edition_id`, giữ nguyên qua mọi thao tác tìm kiếm/lọc/phân trang/đổi chế độ hiển thị.
 */

const formatViInt = (value) => new Intl.NumberFormat('vi-VN').format(Number(value) || 0);

const el = (tag, className = '', text = null) => {
    const node = document.createElement(tag);
    if (className) {
        node.className = className;
    }
    if (text !== null && text !== undefined) {
        node.textContent = String(text);
    }
    return node;
};

const createCoverNode = (title, coverUrl) => {
    const wrap = el('div', 'bs-tg-cover');
    if (coverUrl) {
        const img = document.createElement('img');
        img.src = String(coverUrl);
        img.alt = `Ảnh bìa ${String(title || '')}`;
        img.loading = 'lazy';
        wrap.appendChild(img);
    } else {
        const initials = String(title || 'BK').trim().slice(0, 2).toUpperCase() || 'BK';
        wrap.setAttribute('aria-hidden', 'true');
        wrap.textContent = initials;
    }
    return wrap;
};

const createStatusBadge = (status, label) => {
    const cls = status === 'out_of_stock'
        ? 'bs-tg-badge bs-tg-badge-out'
        : (status === 'low_stock' ? 'bs-tg-badge bs-tg-badge-low' : 'bs-tg-badge bs-tg-badge-ok');
    return el('span', cls, label || '');
};

const initBranchDetailTabs = (root) => {
    const tabShell = root.querySelector('[data-branch-detail-tabs]');
    if (!tabShell || tabShell.dataset.bsBranchTabsBound === '1') {
        return;
    }
    tabShell.dataset.bsBranchTabsBound = '1';

    const buttons = Array.from(tabShell.querySelectorAll('[data-branch-tab-btn]'));
    const panels = Array.from(root.querySelectorAll('[data-branch-tab-panel]'));
    if (buttons.length === 0 || panels.length === 0) {
        return;
    }

    const activateTab = (tabKey) => {
        buttons.forEach((btn) => {
            const active = btn.getAttribute('data-branch-tab-btn') === tabKey;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        panels.forEach((panel) => {
            const active = panel.getAttribute('data-branch-tab-panel') === tabKey;
            panel.classList.toggle('bs-hidden', !active);
            panel.setAttribute('aria-hidden', active ? 'false' : 'true');
        });
    };

    buttons.forEach((btn) => {
        btn.addEventListener('click', (event) => {
            if (btn.tagName === 'A') {
                event.preventDefault();
            }
            const key = btn.getAttribute('data-branch-tab-btn');
            if (!key) {
                return;
            }
            activateTab(key);
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', key);
                window.history.replaceState({}, '', url.toString());
            } catch {
                // Ignore history API issues
            }
        });
    });
};

export const initTransferInventoryGrid = (root = document) => {
    initBranchDetailTabs(root);

    const form = root.querySelector('form[data-transfer-form]');
    if (!form || form.dataset.bsTransferGridBound === '1') {
        return;
    }
    form.dataset.bsTransferGridBound = '1';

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
    const singleAction = String(config.singleAction ?? form.getAttribute('action') ?? '');
    const twoLegAction = String(config.twoLegAction ?? singleAction);
    const inventoryGridUrl = String(config.inventoryGridUrl ?? '');

    const modeInput = form.querySelector('[data-transfer-mode-input]');
    const directionInput = form.querySelector('[data-transfer-direction-input]');
    const sourceInput = form.querySelector('[data-transfer-source-input]');
    const destInput = form.querySelector('[data-transfer-dest-input]');

    const modeRadios = Array.from(form.querySelectorAll('[data-transfer-mode-radio]'));
    const modeCards = Array.from(form.querySelectorAll('[data-transfer-mode-card]'));
    const swapBtn = form.querySelector('[data-transfer-swap]');

    const sourceCentralBadge = form.querySelector('[data-source-central-badge]');
    const sourceRetailBadge = form.querySelector('[data-source-retail-badge]');
    const sourceCentralBox = form.querySelector('[data-source-central]');
    const sourceRetailWrap = form.querySelector('[data-source-retail]');
    const sourceRetailSelect = form.querySelector('[data-source-retail-select]');

    const destCentralBadge = form.querySelector('[data-dest-central-badge]');
    const destRetailBadge = form.querySelector('[data-dest-retail-badge]');
    const destCentralBox = form.querySelector('[data-dest-central]');
    const destRetailWrap = form.querySelector('[data-dest-retail]');
    const destRetailSelect = form.querySelector('[data-dest-retail-select]');

    const sameBranchError = form.querySelector('[data-transfer-same-branch-error]');
    const previewPrefix = form.querySelector('[data-preview-prefix]');
    const previewSource = form.querySelector('[data-preview-source]');
    const previewHub = form.querySelector('[data-preview-hub]');
    const previewHubArrow = form.querySelector('[data-preview-hub-arrow]');
    const previewDest = form.querySelector('[data-preview-dest]');
    const previewTwoLegNote = form.querySelector('[data-preview-two-leg-note]');

    // Grid controls
    const searchInput = form.querySelector('[data-tg-search]');
    const filterSelect = form.querySelector('[data-tg-filter]');
    const categorySelect = form.querySelector('[data-tg-category]');
    const sortSelect = form.querySelector('[data-tg-sort]');
    const thresholdInput = form.querySelector('[data-tg-threshold]');
    const targetInput = form.querySelector('[data-tg-target]');
    const viewButtons = Array.from(form.querySelectorAll('[data-tg-view-btn]'));
    const applySuggestionsBtn = form.querySelector('[data-tg-apply-suggestions]');
    const gridStatusEl = form.querySelector('[data-tg-status]');
    const gridContainer = form.querySelector('[data-tg-container]');
    const paginationEl = form.querySelector('[data-tg-pagination]');

    // Selected panel & summary
    const selectedListEl = form.querySelector('[data-tg-selected-list]');
    const selectedInputsEl = form.querySelector('[data-tg-selected-inputs]');
    const clearAllBtn = form.querySelector('[data-tg-clear-all]');
    const distinctCountEl = form.querySelector('[data-transfer-distinct-count]');
    const totalUnitsEl = form.querySelector('[data-transfer-total-units]');
    const validityStatusEl = form.querySelector('[data-transfer-validity-status]');
    const submitBtn = form.querySelector('[data-transfer-submit]');
    const submitLabelEl = form.querySelector('[data-transfer-submit-label]');

    const state = {
        mode: canUseTwoLeg && config.initialMode === 'two_leg' ? 'two_leg' : 'single',
        direction: config.initialDirection === 'branch_to_central' ? 'branch_to_central' : 'central_to_branch',
        retailBranchId: String(config.initialRetailBranchId ?? ''),
        twoLegSourceId: String(config.initialTwoLegSourceId ?? ''),
        twoLegDestId: String(config.initialTwoLegDestId ?? ''),
        search: '',
        filter: 'all',
        categoryId: '',
        sort: 'dest_asc',
        lowStockThreshold: Number(config.defaultLowStockThreshold ?? 5) || 5,
        targetStock: Number(config.defaultTargetStock ?? 10) || 10,
        view: 'grid',
        page: 1,
        loading: false,
        lastPayload: config.initialGridData || { meta: { page: 1, last_page: 1, total: 0, per_page: 12 }, items: [], replenish_suggestions: [] },
    };

    /** @type {Map<number, {book_edition_id: number, quantity: number, title: string, edition_label: string, sku: string, cover_url: ?string, source_available: number, dest_available: number}>} */
    const selectedMap = new Map();
    if (Array.isArray(config.initialSelectedItems)) {
        config.initialSelectedItems.forEach((item) => {
            const eid = Number(item?.book_edition_id ?? 0);
            if (eid > 0) {
                selectedMap.set(eid, {
                    book_edition_id: eid,
                    quantity: Math.max(1, Number(item?.quantity ?? 1) || 1),
                    title: String(item?.title ?? `Phiên bản #${eid}`),
                    edition_label: String(item?.edition_label ?? ''),
                    sku: String(item?.sku ?? ''),
                    cover_url: item?.cover_url || null,
                    source_available: Math.max(0, Number(item?.source_available ?? 0) || 0),
                    dest_available: Math.max(0, Number(item?.dest_available ?? 0) || 0),
                });
            }
        });
    }

    let abortController = null;
    let searchTimer = null;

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

    const syncRouteUi = () => {
        const isTwoLeg = state.mode === 'two_leg';
        const isCentralSource = !isTwoLeg && state.direction === 'central_to_branch';
        const isCentralDest = !isTwoLeg && state.direction === 'branch_to_central';

        form.setAttribute('action', isTwoLeg ? twoLegAction : singleAction);
        if (modeInput) {
            modeInput.value = state.mode;
        }
        if (directionInput) {
            directionInput.value = state.direction;
        }

        modeRadios.forEach((radio) => {
            radio.checked = radio.value === state.mode;
        });
        modeCards.forEach((card) => {
            const selected = card.getAttribute('data-transfer-mode-card') === state.mode;
            card.classList.toggle('is-selected', selected);
            card.setAttribute('aria-checked', selected ? 'true' : 'false');
        });

        sourceCentralBadge?.classList.toggle('bs-hidden', !isCentralSource);
        sourceRetailBadge?.classList.toggle('bs-hidden', isCentralSource);
        sourceCentralBox?.classList.toggle('bs-hidden', !isCentralSource);
        sourceRetailWrap?.classList.toggle('bs-hidden', isCentralSource);

        destCentralBadge?.classList.toggle('bs-hidden', !isCentralDest);
        destRetailBadge?.classList.toggle('bs-hidden', isCentralDest);
        destCentralBox?.classList.toggle('bs-hidden', !isCentralDest);
        destRetailWrap?.classList.toggle('bs-hidden', isCentralDest);

        if (sourceRetailSelect) {
            sourceRetailSelect.value = isTwoLeg ? state.twoLegSourceId : (isCentralDest ? state.retailBranchId : '');
        }
        if (destRetailSelect) {
            destRetailSelect.value = isTwoLeg ? state.twoLegDestId : (isCentralSource ? state.retailBranchId : '');
        }

        const effectiveSource = getEffectiveSourceId();
        const effectiveDest = getEffectiveDestId();
        if (sourceInput) {
            sourceInput.value = effectiveSource;
        }
        if (destInput) {
            destInput.value = effectiveDest;
        }

        const sameBranch = Boolean(effectiveSource && effectiveDest && effectiveSource === effectiveDest);
        sameBranchError?.classList.toggle('bs-hidden', !sameBranch);

        if (previewPrefix) {
            previewPrefix.textContent = isTwoLeg ? 'Tuyến 2 chặng:' : 'Tuyến 1 chặng:';
        }
        if (previewSource) {
            previewSource.textContent = resolveBranchName(effectiveSource);
        }
        if (previewDest) {
            previewDest.textContent = resolveBranchName(effectiveDest);
        }
        previewHub?.classList.toggle('bs-hidden', !isTwoLeg);
        previewHubArrow?.classList.toggle('bs-hidden', !isTwoLeg);
        previewTwoLegNote?.classList.toggle('bs-hidden', !isTwoLeg);

        if (submitLabelEl) {
            submitLabelEl.textContent = isTwoLeg
                ? 'Tạo chuỗi 2 chặng qua Kho trung tâm'
                : 'Tạo phiếu điều chuyển 1 chặng';
        }
    };

    const syncSummaryAndHiddenInputs = () => {
        if (selectedInputsEl) {
            selectedInputsEl.textContent = '';
            let idx = 0;
            selectedMap.forEach((item) => {
                const idInput = document.createElement('input');
                idInput.type = 'hidden';
                idInput.name = `items[${idx}][book_edition_id]`;
                idInput.value = String(item.book_edition_id);

                const qtyInput = document.createElement('input');
                qtyInput.type = 'hidden';
                qtyInput.name = `items[${idx}][quantity]`;
                qtyInput.value = String(item.quantity);

                selectedInputsEl.appendChild(idInput);
                selectedInputsEl.appendChild(qtyInput);
                idx += 1;
            });
        }

        const effectiveSource = getEffectiveSourceId();
        const effectiveDest = getEffectiveDestId();
        const sameBranch = Boolean(effectiveSource && effectiveDest && effectiveSource === effectiveDest);

        let totalUnits = 0;
        let insufficientCount = 0;
        selectedMap.forEach((item) => {
            totalUnits += Math.max(0, Number(item.quantity) || 0);
            if (!effectiveSource || item.quantity > item.source_available || item.source_available <= 0) {
                insufficientCount += 1;
            }
        });

        if (distinctCountEl) {
            distinctCountEl.textContent = formatViInt(selectedMap.size);
        }
        if (totalUnitsEl) {
            totalUnitsEl.textContent = formatViInt(totalUnits);
        }

        if (clearAllBtn) {
            clearAllBtn.disabled = selectedMap.size === 0;
        }

        let valid = true;
        let statusMsg = 'Sẵn sàng lập phiếu điều chuyển.';
        if (!effectiveSource || !effectiveDest) {
            valid = false;
            statusMsg = 'Vui lòng chọn đầy đủ kho xuất và kho nhận.';
        } else if (sameBranch) {
            valid = false;
            statusMsg = 'Kho nhận phải khác kho xuất.';
        } else if (selectedMap.size === 0) {
            valid = false;
            statusMsg = 'Chưa chọn phiên bản sách nào để điều chuyển.';
        } else if (insufficientCount > 0) {
            valid = false;
            statusMsg = `Có ${insufficientCount} phiên bản vượt quá tồn khả dụng tại kho xuất. Vui lòng điều chỉnh hoặc xóa bớt.`;
        }

        if (validityStatusEl) {
            validityStatusEl.textContent = statusMsg;
            validityStatusEl.classList.toggle('text-[#1E4D3B]', valid);
            validityStatusEl.classList.toggle('text-[#B45309]', !valid);
        }
        if (submitBtn) {
            submitBtn.disabled = !valid;
        }
    };

    const renderSelectedPanel = () => {
        if (!selectedListEl) {
            return;
        }
        selectedListEl.textContent = '';

        if (selectedMap.size === 0) {
            const empty = el('p', 'text-sm text-[#6E6E73]', 'Chưa có phiên bản sách nào được chọn. Hãy chọn từ lưới tồn kho ở trên để thêm dòng sách điều chuyển.');
            selectedListEl.appendChild(empty);
            syncSummaryAndHiddenInputs();
            return;
        }

        const effectiveSource = getEffectiveSourceId();

        selectedMap.forEach((item, eid) => {
            const isInsufficient = Boolean(effectiveSource) && (item.source_available <= 0 || item.quantity > item.source_available);
            const row = el('div', `bs-tg-selected-item${isInsufficient ? ' is-invalid' : ''}`);

            const left = el('div', 'flex items-center gap-3 min-w-0 flex-1');
            left.appendChild(createCoverNode(item.title, item.cover_url));

            const meta = el('div', 'flex flex-col gap-0.5 min-w-0 flex-1');
            meta.appendChild(el('span', 'text-sm font-semibold text-[#1D1D1F] break-words', item.title));
            meta.appendChild(el('span', 'text-xs text-[#6E6E73] break-words', `${item.edition_label} · SKU: ${item.sku}`));
            const stockLine = el(
                'span',
                `text-xs font-medium ${isInsufficient ? 'text-[#B42318]' : 'text-[#1E4D3B]'}`,
                isInsufficient
                    ? `Không đủ tồn tại kho xuất: chỉ còn ${formatViInt(item.source_available)} cuốn (đang chọn ${formatViInt(item.quantity)})`
                    : `Kho xuất khả dụng: ${formatViInt(item.source_available)} cuốn · Kho nhận hiện có: ${formatViInt(item.dest_available)} cuốn`,
            );
            meta.appendChild(stockLine);
            left.appendChild(meta);

            const controls = el('div', 'flex items-center gap-2 shrink-0');
            const qtyInput = el('input', 'bs-tg-qty-input');
            qtyInput.type = 'number';
            qtyInput.min = '1';
            qtyInput.max = String(Math.max(1, item.source_available || 100000));
            qtyInput.step = '1';
            qtyInput.value = String(item.quantity);
            qtyInput.setAttribute('aria-label', `Số lượng điều chuyển cho ${item.title}`);
            qtyInput.addEventListener('change', () => {
                const parsed = Math.max(1, parseInt(qtyInput.value, 10) || 1);
                item.quantity = parsed;
                qtyInput.value = String(parsed);
                selectedMap.set(eid, item);
                renderSelectedPanel();
                renderGridFromPayload(state.lastPayload);
            });

            const removeBtn = el('button', 'bs-tg-action-btn is-danger', 'Xóa');
            removeBtn.type = 'button';
            removeBtn.addEventListener('click', () => {
                selectedMap.delete(eid);
                renderSelectedPanel();
                renderGridFromPayload(state.lastPayload);
            });

            controls.appendChild(qtyInput);
            controls.appendChild(removeBtn);

            row.appendChild(left);
            row.appendChild(controls);
            selectedListEl.appendChild(row);
        });

        syncSummaryAndHiddenInputs();
    };

    const toggleOrUpdateSelection = (item, qty) => {
        const eid = Number(item.id);
        const safeQty = Math.max(1, Math.min(Number(item.source_available) || 1, Number(qty) || 1));
        selectedMap.set(eid, {
            book_edition_id: eid,
            quantity: safeQty,
            title: String(item.title || ''),
            edition_label: String(item.edition_label || ''),
            sku: String(item.sku || ''),
            cover_url: item.cover_url || null,
            source_available: Math.max(0, Number(item.source_available) || 0),
            dest_available: Math.max(0, Number(item.dest_available) || 0),
        });
        renderSelectedPanel();
        renderGridFromPayload(state.lastPayload);
    };

    const renderPagination = (meta) => {
        if (!paginationEl) {
            return;
        }
        paginationEl.textContent = '';

        const total = Number(meta?.total ?? 0);
        const page = Number(meta?.page ?? 1);
        const lastPage = Number(meta?.last_page ?? 1);
        const perPage = Number(meta?.per_page ?? 12);
        const from = total === 0 ? 0 : ((page - 1) * perPage) + 1;
        const to = Math.min(total, page * perPage);

        const info = el('span', 'text-xs text-[#6E6E73]', `Hiển thị ${formatViInt(from)} – ${formatViInt(to)} / ${formatViInt(total)} phiên bản sách in`);
        const controls = el('div', 'bs-tg-page-controls');

        const prevBtn = el('button', 'bs-tg-action-btn is-secondary', 'Trang trước');
        prevBtn.type = 'button';
        prevBtn.disabled = page <= 1 || state.loading;
        prevBtn.addEventListener('click', () => {
            if (state.page > 1) {
                state.page -= 1;
                fetchInventoryGrid();
            }
        });

        const pageText = el('span', 'text-xs font-semibold text-[#1D1D1F] px-2', `Trang ${page} / ${lastPage}`);

        const nextBtn = el('button', 'bs-tg-action-btn is-secondary', 'Trang sau');
        nextBtn.type = 'button';
        nextBtn.disabled = page >= lastPage || state.loading;
        nextBtn.addEventListener('click', () => {
            if (state.page < lastPage) {
                state.page += 1;
                fetchInventoryGrid();
            }
        });

        controls.appendChild(prevBtn);
        controls.appendChild(pageText);
        controls.appendChild(nextBtn);

        paginationEl.appendChild(info);
        paginationEl.appendChild(controls);
    };

    const renderGridFromPayload = (payload) => {
        if (!gridContainer) {
            return;
        }
        const items = Array.isArray(payload?.items) ? payload.items : [];
        const meta = payload?.meta || {};
        const suggestions = Array.isArray(payload?.replenish_suggestions) ? payload.replenish_suggestions : [];

        if (applySuggestionsBtn) {
            applySuggestionsBtn.disabled = suggestions.length === 0;
            applySuggestionsBtn.textContent = suggestions.length > 0
                ? `Chọn theo gợi ý bổ sung (${formatViInt(suggestions.length)})`
                : 'Chọn theo gợi ý bổ sung';
        }

        gridContainer.textContent = '';

        if (items.length === 0) {
            const emptyBox = el('div', 'p-6 rounded-xl border border-[#E5E5EA] bg-[#FFFFFF] text-center text-sm text-[#6E6E73]', 'Không tìm thấy phiên bản sách in nào khớp với bộ lọc hiện tại.');
            gridContainer.appendChild(emptyBox);
            renderPagination(meta);
            return;
        }

        if (state.view === 'table') {
            const wrap = el('div', 'bs-tg-table-wrap');
            const table = el('table', 'bs-tg-table');
            const thead = document.createElement('thead');
            const trHead = document.createElement('tr');
            ['Sách và phiên bản', 'Kho xuất khả dụng', 'Kho nhận (KD / Thực / GZ)', 'Đang nhập về', 'Gợi ý bổ sung', 'Chọn điều chuyển'].forEach((label) => {
                trHead.appendChild(el('th', '', label));
            });
            thead.appendChild(trHead);
            table.appendChild(thead);

            const tbody = document.createElement('tbody');
            items.forEach((item) => {
                const eid = Number(item.id);
                const selected = selectedMap.get(eid);
                const defaultQty = selected ? selected.quantity : Math.max(1, Number(item.suggested_qty) || 1);
                const tr = document.createElement('tr');

                const tdBook = document.createElement('td');
                const bookWrap = el('div', 'flex items-center gap-2.5 min-w-[200px]');
                bookWrap.appendChild(createCoverNode(item.title, item.cover_url));
                const info = el('div', 'bs-tg-info');
                info.appendChild(el('span', 'bs-tg-title', item.title));
                info.appendChild(el('span', 'bs-tg-sub', `${item.edition_label} · SKU: ${item.sku}${item.isbn ? ` · ISBN: ${item.isbn}` : ''}`));
                bookWrap.appendChild(info);
                tdBook.appendChild(bookWrap);

                const tdSource = el('td', 'whitespace-nowrap font-semibold text-[#1E4D3B]', `Tồn khả dụng: ${formatViInt(item.source_available)} cuốn`);

                const tdDest = document.createElement('td');
                const destStack = el('div', 'flex flex-col gap-1');
                destStack.appendChild(createStatusBadge(item.dest_status, `${item.dest_status_label} (${formatViInt(item.dest_available)})`));
                destStack.appendChild(el('span', 'text-xs text-[#6E6E73]', `Thực: ${formatViInt(item.dest_on_hand)} · GZ: ${formatViInt(item.dest_reserved)}`));
                tdDest.appendChild(destStack);

                const tdIncoming = el('td', 'whitespace-nowrap text-sm', formatViInt(item.committed_incoming));
                const tdSuggest = el('td', 'whitespace-nowrap font-semibold text-[#1D1D1F]', item.suggested_qty > 0 ? `+${formatViInt(item.suggested_qty)}` : '0');

                const tdAction = document.createElement('td');
                const actWrap = el('div', 'flex items-center gap-2');
                const qtyInput = el('input', 'bs-tg-qty-input');
                qtyInput.type = 'number';
                qtyInput.min = '1';
                qtyInput.max = String(Math.max(1, Number(item.source_available) || 1));
                qtyInput.value = String(defaultQty);
                qtyInput.disabled = Number(item.source_available) <= 0;

                const btn = el('button', `bs-tg-action-btn${selected ? ' is-secondary' : ''}`, selected ? 'Cập nhật' : 'Chọn');
                btn.type = 'button';
                btn.disabled = Number(item.source_available) <= 0;
                btn.addEventListener('click', () => {
                    toggleOrUpdateSelection(item, parseInt(qtyInput.value, 10) || 1);
                });

                actWrap.appendChild(qtyInput);
                actWrap.appendChild(btn);
                tdAction.appendChild(actWrap);

                tr.appendChild(tdBook);
                tr.appendChild(tdSource);
                tr.appendChild(tdDest);
                tr.appendChild(tdIncoming);
                tr.appendChild(tdSuggest);
                tr.appendChild(tdAction);
                tbody.appendChild(tr);
            });

            table.appendChild(tbody);
            wrap.appendChild(table);
            gridContainer.appendChild(wrap);
            renderPagination(meta);
            return;
        }

        const grid = el('div', 'bs-tg-grid');
        items.forEach((item) => {
            const eid = Number(item.id);
            const selected = selectedMap.get(eid);
            const defaultQty = selected ? selected.quantity : Math.max(1, Number(item.suggested_qty) || 1);

            const card = el('article', `bs-tg-card${selected ? ' is-selected' : ''}`);

            const head = el('div', 'bs-tg-card-head');
            head.appendChild(createCoverNode(item.title, item.cover_url));

            const info = el('div', 'bs-tg-info');
            info.appendChild(el('h4', 'bs-tg-title', item.title));
            info.appendChild(el('span', 'bs-tg-sub', `${item.edition_label} · SKU: ${item.sku}`));
            if (item.isbn) {
                info.appendChild(el('span', 'bs-tg-sub', `ISBN: ${item.isbn}`));
            }
            info.appendChild(createStatusBadge(item.dest_status, `${item.dest_status_label} (${formatViInt(item.dest_available)} cuốn)`));
            head.appendChild(info);

            const metrics = el('div', 'bs-tg-metrics');

            const mSource = el('div', 'bs-tg-metric');
            mSource.appendChild(el('span', 'bs-tg-metric-label', 'Kho xuất khả dụng'));
            mSource.appendChild(el('span', 'bs-tg-metric-value text-[#1E4D3B]', `Tồn khả dụng: ${formatViInt(item.source_available)} cuốn`));

            const mDest = el('div', 'bs-tg-metric');
            mDest.appendChild(el('span', 'bs-tg-metric-label', 'Kho nhận (Thực / GZ)'));
            mDest.appendChild(el('span', 'bs-tg-metric-value', `${formatViInt(item.dest_on_hand)} / ${formatViInt(item.dest_reserved)}`));

            const mIncoming = el('div', 'bs-tg-metric');
            mIncoming.appendChild(el('span', 'bs-tg-metric-label', 'Đang nhập về'));
            mIncoming.appendChild(el('span', 'bs-tg-metric-value', `${formatViInt(item.committed_incoming)} cuốn`));

            const mSuggest = el('div', 'bs-tg-metric');
            mSuggest.appendChild(el('span', 'bs-tg-metric-label', 'Gợi ý bổ sung'));
            mSuggest.appendChild(el('span', 'bs-tg-metric-value', item.suggested_qty > 0 ? `+${formatViInt(item.suggested_qty)} cuốn` : '0 cuốn'));

            metrics.appendChild(mSource);
            metrics.appendChild(mDest);
            metrics.appendChild(mIncoming);
            metrics.appendChild(mSuggest);

            const foot = el('div', 'bs-tg-card-foot');
            const qtyInput = el('input', 'bs-tg-qty-input');
            qtyInput.type = 'number';
            qtyInput.min = '1';
            qtyInput.max = String(Math.max(1, Number(item.source_available) || 1));
            qtyInput.step = '1';
            qtyInput.value = String(defaultQty);
            qtyInput.disabled = Number(item.source_available) <= 0;
            qtyInput.setAttribute('aria-label', `Số lượng điều chuyển cho ${item.title}`);

            const btn = el('button', `bs-tg-action-btn${selected ? ' is-secondary' : ''}`, selected ? 'Cập nhật SL' : 'Chọn sách');
            btn.type = 'button';
            btn.disabled = Number(item.source_available) <= 0;
            btn.addEventListener('click', () => {
                toggleOrUpdateSelection(item, parseInt(qtyInput.value, 10) || 1);
            });

            foot.appendChild(qtyInput);
            foot.appendChild(btn);

            card.appendChild(head);
            card.appendChild(metrics);
            card.appendChild(foot);
            grid.appendChild(card);
        });

        gridContainer.appendChild(grid);
        renderPagination(meta);
    };

    const revalidateSelectedItemsFromPayload = (payload) => {
        const items = Array.isArray(payload?.items) ? payload.items : [];
        const lookup = new Map();
        items.forEach((it) => {
            lookup.set(Number(it.id), it);
        });
        selectedMap.forEach((sel, eid) => {
            const fresh = lookup.get(eid);
            if (fresh) {
                sel.source_available = Math.max(0, Number(fresh.source_available) || 0);
                sel.dest_available = Math.max(0, Number(fresh.dest_available) || 0);
                selectedMap.set(eid, sel);
            }
        });
    };

    const fetchInventoryGrid = async (revalidateAllSelected = false) => {
        if (!inventoryGridUrl) {
            return;
        }
        if (abortController) {
            abortController.abort();
        }
        abortController = new AbortController();
        state.loading = true;
        if (gridStatusEl) {
            gridStatusEl.textContent = 'Đang tải tồn kho theo tuyến kho đã chọn...';
        }

        const params = new URLSearchParams();
        const effectiveSource = getEffectiveSourceId();
        const effectiveDest = getEffectiveDestId();
        if (effectiveSource) {
            params.set('source_branch_id', effectiveSource);
        }
        if (effectiveDest) {
            params.set('destination_branch_id', effectiveDest);
        }
        if (state.search) {
            params.set('search', state.search);
        }
        params.set('filter', state.filter);
        if (state.categoryId) {
            params.set('category_id', state.categoryId);
        }
        params.set('low_stock_threshold', String(state.lowStockThreshold));
        params.set('target_stock', String(state.targetStock));
        params.set('sort', state.sort);
        params.set('view', state.view);
        params.set('page', String(state.page));

        try {
            const response = await fetch(`${inventoryGridUrl}?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: abortController.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const payload = await response.json();
            state.lastPayload = payload;
            state.loading = false;
            if (gridStatusEl) {
                gridStatusEl.textContent = `Đã đồng bộ ${formatViInt(payload?.meta?.total ?? 0)} phiên bản sách in.`;
            }
            revalidateSelectedItemsFromPayload(payload);

            // Khi đổi kho xuất, tái kiểm tra tồn khả dụng cho các sách đã chọn không nằm ở trang hiện tại
            if (revalidateAllSelected && selectedMap.size > 0 && effectiveSource) {
                const onPageIds = new Set((payload?.items || []).map((it) => Number(it.id)));
                const missingIds = Array.from(selectedMap.keys()).filter((id) => !onPageIds.has(id));
                if (missingIds.length > 0) {
                    const checkParams = new URLSearchParams({
                        source_branch_id: effectiveSource,
                        destination_branch_id: effectiveDest || '',
                        filter: 'all',
                        view: 'grid',
                        page: '1',
                    });
                    for (const missingId of missingIds) {
                        const sel = selectedMap.get(missingId);
                        if (!sel || !sel.sku) {
                            continue;
                        }
                        checkParams.set('search', sel.sku);
                        try {
                            const res = await fetch(`${inventoryGridUrl}?${checkParams.toString()}`, {
                                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            });
                            if (res.ok) {
                                const data = await res.json();
                                const matched = (data?.items || []).find((it) => Number(it.id) === missingId);
                                if (matched) {
                                    sel.source_available = Math.max(0, Number(matched.source_available) || 0);
                                    sel.dest_available = Math.max(0, Number(matched.dest_available) || 0);
                                    selectedMap.set(missingId, sel);
                                }
                            }
                        } catch {
                            // Keep existing state on transient error
                        }
                    }
                }
            }

            renderSelectedPanel();
            renderGridFromPayload(payload);
        } catch (err) {
            if (err && err.name === 'AbortError') {
                return;
            }
            state.loading = false;
            if (gridStatusEl) {
                gridStatusEl.textContent = 'Không thể tải dữ liệu tồn kho. Vui lòng thử lại.';
            }
        }
    };

    const handleRouteChange = () => {
        syncRouteUi();
        state.page = 1;
        fetchInventoryGrid(true);
    };

    modeRadios.forEach((radio) => {
        radio.addEventListener('change', () => {
            if (!radio.checked) {
                return;
            }
            if (radio.value === 'two_leg' && !canUseTwoLeg) {
                return;
            }
            state.mode = radio.value === 'two_leg' ? 'two_leg' : 'single';
            handleRouteChange();
        });
    });

    sourceRetailSelect?.addEventListener('change', () => {
        if (state.mode === 'two_leg') {
            state.twoLegSourceId = sourceRetailSelect.value;
        } else {
            state.retailBranchId = sourceRetailSelect.value;
        }
        handleRouteChange();
    });

    destRetailSelect?.addEventListener('change', () => {
        if (state.mode === 'two_leg') {
            state.twoLegDestId = destRetailSelect.value;
        } else {
            state.retailBranchId = destRetailSelect.value;
        }
        handleRouteChange();
    });

    swapBtn?.addEventListener('click', () => {
        if (state.mode === 'two_leg') {
            const tmp = state.twoLegSourceId;
            state.twoLegSourceId = state.twoLegDestId;
            state.twoLegDestId = tmp;
        } else {
            state.direction = state.direction === 'central_to_branch' ? 'branch_to_central' : 'central_to_branch';
        }
        handleRouteChange();
    });

    searchInput?.addEventListener('input', () => {
        if (searchTimer) {
            window.clearTimeout(searchTimer);
        }
        searchTimer = window.setTimeout(() => {
            state.search = searchInput.value.trim();
            state.page = 1;
            fetchInventoryGrid();
        }, 300);
    });

    filterSelect?.addEventListener('change', () => {
        state.filter = filterSelect.value || 'all';
        state.page = 1;
        fetchInventoryGrid();
    });

    categorySelect?.addEventListener('change', () => {
        state.categoryId = categorySelect.value || '';
        state.page = 1;
        fetchInventoryGrid();
    });

    sortSelect?.addEventListener('change', () => {
        state.sort = sortSelect.value || 'dest_asc';
        state.page = 1;
        fetchInventoryGrid();
    });

    thresholdInput?.addEventListener('change', () => {
        state.lowStockThreshold = Math.max(1, Math.min(1000, parseInt(thresholdInput.value, 10) || 5));
        thresholdInput.value = String(state.lowStockThreshold);
        state.page = 1;
        fetchInventoryGrid();
    });

    targetInput?.addEventListener('change', () => {
        state.targetStock = Math.max(1, Math.min(10000, parseInt(targetInput.value, 10) || 10));
        targetInput.value = String(state.targetStock);
        state.page = 1;
        fetchInventoryGrid();
    });

    viewButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const nextView = btn.getAttribute('data-tg-view-btn') === 'table' ? 'table' : 'grid';
            if (state.view === nextView) {
                return;
            }
            state.view = nextView;
            state.page = 1;
            viewButtons.forEach((b) => {
                const isActive = b.getAttribute('data-tg-view-btn') === nextView;
                b.classList.toggle('is-active', isActive);
                b.setAttribute('aria-pressed', isActive ? 'true' : 'false');
            });
            fetchInventoryGrid();
        });
    });

    applySuggestionsBtn?.addEventListener('click', () => {
        const suggestions = Array.isArray(state.lastPayload?.replenish_suggestions)
            ? state.lastPayload.replenish_suggestions
            : [];
        suggestions.forEach((s) => {
            const eid = Number(s.book_edition_id);
            if (eid > 0 && Number(s.quantity) > 0) {
                selectedMap.set(eid, {
                    book_edition_id: eid,
                    quantity: Math.max(1, Number(s.quantity)),
                    title: String(s.title || ''),
                    edition_label: String(s.edition_label || ''),
                    sku: String(s.sku || ''),
                    cover_url: s.cover_url || null,
                    source_available: Math.max(0, Number(s.source_available) || 0),
                    dest_available: Math.max(0, Number(s.dest_available) || 0),
                });
            }
        });
        renderSelectedPanel();
        renderGridFromPayload(state.lastPayload);
    });

    let clearArmedTimer = null;
    clearAllBtn?.addEventListener('click', () => {
        if (selectedMap.size === 0) {
            return;
        }
        if (clearAllBtn.dataset.clearArmed === '1') {
            if (clearArmedTimer) {
                window.clearTimeout(clearArmedTimer);
                clearArmedTimer = null;
            }
            delete clearAllBtn.dataset.clearArmed;
            clearAllBtn.textContent = 'Xóa tất cả';
            selectedMap.clear();
            renderSelectedPanel();
            renderGridFromPayload(state.lastPayload);
            return;
        }
        clearAllBtn.dataset.clearArmed = '1';
        clearAllBtn.textContent = 'Nhấn lần nữa để xác nhận xóa';
        clearArmedTimer = window.setTimeout(() => {
            delete clearAllBtn.dataset.clearArmed;
            clearAllBtn.textContent = 'Xóa tất cả';
        }, 5000);
    });

    form.addEventListener('submit', (event) => {
        syncSummaryAndHiddenInputs();
        if (submitBtn && submitBtn.disabled) {
            event.preventDefault();
        }
    });

    syncRouteUi();
    renderSelectedPanel();
    renderGridFromPayload(state.lastPayload);
};
