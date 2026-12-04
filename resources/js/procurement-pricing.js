/**
 * Tương tác Vanilla JS thuần (KHÔNG dùng Alpine.js, KHÔNG dùng innerHTML)
 * cho So sánh báo giá Nhà cung cấp, Tạo nhanh Nhà cung cấp trên PO Create
 * và Phân tích Thương mại / Đề xuất Giá bán lẻ trên trang Chi tiết Sách.
 *
 * Luồng tương tác:
 * 1. `initProcurementPricingUi(root)`:
 *    - Nút "So sánh giá cung ứng" trên từng dòng PO -> Fetch JSON `admin.procurement.supplier-comparison`
 *      -> Mở modal tái sử dụng `#po-supplier-comparison-modal` (mặc định 3 NCC tốt nhất + Xem thêm 3 + Thu gọn về 3).
 *    - Chọn NCC khác trên bảng so sánh -> Mở modal xác nhận `#po-supplier-switch-modal` (bất biến 1 PO = 1 NCC)
 *      -> Cập nhật `<select name="supplier_id">`, giữ nguyên toàn bộ dòng/số lượng, đánh giá lại báo giá từng dòng
 *         mà không âm thầm ghi đè đơn giá người dùng đã nhập thủ công.
 *    - Nút "+ Thêm nhà cung cấp" -> Mở `#po-quick-supplier-modal` -> Fetch POST `admin.procurement.quick-supplier`
 *      -> Giữ nguyên mọi dòng PO đang nhập, thêm & chọn ngay NCC mới.
 * 2. `initBookCommercialAnalysisUi(root)`:
 *    - Chuyển đổi phiên bản và 6 tab tiến tiến (`Tổng quan`, `Tồn kho theo địa điểm`,
 *      `Nhà cung cấp và báo giá`, `Lô FIFO`, `Phân tích giá bán`, `Hiệu quả kinh doanh`).
 *    - Máy tính đề xuất giá bán lẻ theo cơ sở giá vốn và biên lợi nhuận gộp mục tiêu (không nhầm với markup).
 */

const formatInt = (value) => new Intl.NumberFormat('vi-VN').format(Math.round(Number(value) || 0));
const formatVnd = (value) => `${formatInt(value)} ₫`;

const getCsrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const openModalEl = (modal) => {
    if (!modal) {
        return;
    }
    modal.classList.remove('bs-hidden');
    modal.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
};

const closeModalEl = (modal) => {
    if (!modal) {
        return;
    }
    modal.classList.add('bs-hidden');
    modal.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
};

/**
 * Khởi tạo cụm tính năng So sánh Nhà cung cấp & Tạo nhanh NCC trên màn hình Tạo PO (`/quan-tri/nhap-hang/tao-moi`).
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export const initProcurementPricingUi = (root = document) => {
    const form = root.querySelector('form[data-po-form]');
    if (!form || form.dataset.bsPoPricingBound === '1') {
        return;
    }
    form.dataset.bsPoPricingBound = '1';

    const comparisonUrl = form.getAttribute('data-po-comparison-url') || '';
    const quickSupplierUrl = form.getAttribute('data-po-quick-supplier-url') || '';
    const quickOfferUrl = form.getAttribute('data-po-quick-offer-url') || '';
    const supplierSelect = form.querySelector('#po-supplier-id');
    const rowsContainer = form.querySelector('[data-po-rows]');
    const inlineNotice = form.querySelector('[data-po-pricing-notice]');

    // Parse bản đồ báo giá hiện hành `[supplier_id => [book_edition_id => { unit_cost_vnd, declared_available_qty, lead_time_days }]]`
    let offersMap = {};
    const offersMapScript = form.querySelector('script[data-po-offers-map]');
    if (offersMapScript) {
        try {
            const parsed = JSON.parse(offersMapScript.textContent || '{}');
            if (parsed && typeof parsed === 'object') {
                offersMap = parsed;
            }
        } catch {
            offersMap = {};
        }
    }

    // Modal so sánh NCC (1 hộp thoại dùng chung cho mọi dòng)
    const compareModal = document.getElementById('po-supplier-comparison-modal');
    const compareEditionEl = compareModal?.querySelector('[data-compare-edition-title]');
    const compareMetaEl = compareModal?.querySelector('[data-compare-meta]');
    const compareSelectedBanner = compareModal?.querySelector('[data-compare-selected-banner]');
    const compareStatusEl = compareModal?.querySelector('[data-compare-status]');
    const compareListEl = compareModal?.querySelector('[data-compare-list]');
    const compareCountEl = compareModal?.querySelector('[data-compare-count]');
    const compareLoadMoreBtn = compareModal?.querySelector('[data-compare-load-more]');
    const compareCollapseBtn = compareModal?.querySelector('[data-compare-collapse]');
    const quickOfferOpenBtn = compareModal?.querySelector('[data-compare-open-quick-offer]');
    const quickOfferPanel = compareModal?.querySelector('[data-compare-quick-offer-panel]');
    const quickOfferForm = compareModal?.querySelector('[data-compare-quick-offer-form]');
    const quickOfferCancelBtn = compareModal?.querySelector('[data-qo-cancel]');
    const quickOfferSubmitBtn = compareModal?.querySelector('[data-qo-submit]');
    const quickOfferErrorEl = compareModal?.querySelector('[data-qo-error]');

    // Modal xác nhận đổi NCC cho toàn bộ PO
    const switchModal = document.getElementById('po-supplier-switch-modal');
    const switchMessageEl = switchModal?.querySelector('[data-switch-message]');
    const switchConfirmBtn = switchModal?.querySelector('[data-switch-confirm]');
    const switchCancelBtn = switchModal?.querySelector('[data-switch-cancel]');

    // Modal tạo nhanh NCC
    const quickSupplierModal = document.getElementById('po-quick-supplier-modal');
    const quickSupplierOpenBtn = form.querySelector('[data-po-quick-supplier-open]');
    const quickSupplierForm = quickSupplierModal?.querySelector('[data-quick-supplier-form]');
    const quickSupplierSubmitBtn = quickSupplierModal?.querySelector('[data-quick-supplier-submit]');
    const quickSupplierErrorBanner = quickSupplierModal?.querySelector('[data-qs-general-error]');

    const compareState = {
        activeRow: null,
        editionId: '',
        requestedQty: 1,
        offset: 0,
        limit: 3,
        totalCount: 0,
        loadedItems: [],
        lastPayload: null,
        loading: false,
    };

    let pendingSwitchOffer = null;

    const showInlineNotice = (message, tone = 'success') => {
        if (!inlineNotice) {
            return;
        }
        inlineNotice.textContent = message;
        inlineNotice.classList.remove(
            'bs-hidden',
            'bs-pp-inline-notice-success',
            'bs-pp-inline-notice-warning',
            'bs-pp-inline-notice-danger',
        );
        inlineNotice.classList.add(`bs-pp-inline-notice-${tone}`);
    };

    const getRows = () => (rowsContainer ? Array.from(rowsContainer.querySelectorAll('[data-po-row]')) : []);

    const getOfferFor = (supplierId, editionId) => {
        const sKey = String(supplierId || '');
        const eKey = String(editionId || '');
        if (!sKey || !eKey) {
            return null;
        }
        const supplierOffers = offersMap[sKey];
        if (!supplierOffers || typeof supplierOffers !== 'object') {
            return null;
        }
        return supplierOffers[eKey] || null;
    };

    const setRowQuoteStatus = (row, text, stateClass = '') => {
        const statusEl = row.querySelector('[data-po-row-quote-status]');
        if (!statusEl) {
            return;
        }
        statusEl.textContent = text;
        statusEl.classList.remove('is-quoted', 'is-missing', 'is-manual');
        if (stateClass) {
            statusEl.classList.add(stateClass);
        }
    };

    const notifyTotalsRecalc = (row) => {
        const costInput = row?.querySelector('[data-po-cost]');
        if (costInput) {
            costInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
    };

    /**
     * Đánh giá lại đơn giá báo giá cho từng dòng PO khi đổi Nhà cung cấp hoặc đổi phiên bản sách.
     * Bất biến:
     * - Không âm thầm ghi đè đơn giá do nhân sự đã nhập thủ công (`dataset.poCostManual === '1'`).
     * - Không giữ lại báo giá tự động của nhà cung cấp cũ làm báo giá cho nhà cung cấp mới không có báo giá.
     */
    const evaluateRowAgainstSupplier = (row, { supplierChanged = false } = {}) => {
        const supplierId = String(supplierSelect?.value || '');
        const edSelect = row.querySelector('[data-po-edition]');
        const costInput = row.querySelector('[data-po-cost]');
        const editionId = String(edSelect?.value || '');

        if (!editionId) {
            setRowQuoteStatus(row, 'Chọn phiên bản sách để so sánh báo giá từ các nhà cung cấp.');
            return;
        }

        if (!supplierId) {
            setRowQuoteStatus(row, 'Chọn nhà cung cấp hoặc bấm "So sánh giá cung ứng" để chọn nhà cung cấp tối ưu.');
            return;
        }

        const offer = getOfferFor(supplierId, editionId);
        const isManual = row.dataset.poCostManual === '1';

        if (offer && Number(offer.unit_cost_vnd) > 0) {
            if (isManual) {
                setRowQuoteStatus(
                    row,
                    `Đang giữ giá thỏa thuận thủ công (báo giá hiện hành của NCC này: ${formatVnd(offer.unit_cost_vnd)}).`,
                    'is-manual',
                );
            } else {
                if (costInput) {
                    costInput.value = String(offer.unit_cost_vnd);
                }
                row.dataset.poCostManual = '0';
                setRowQuoteStatus(
                    row,
                    `Đang áp dụng báo giá của NCC đã chọn: ${formatVnd(offer.unit_cost_vnd)}.`,
                    'is-quoted',
                );
            }
        } else if (isManual) {
            setRowQuoteStatus(
                row,
                'NCC này chưa có báo giá cho phiên bản này — đang giữ đơn giá thỏa thuận thủ công của bạn.',
                'is-missing',
            );
        } else {
            if (supplierChanged && costInput) {
                costInput.value = '';
            }
            setRowQuoteStatus(
                row,
                'Chưa có báo giá — cần nhập giá thỏa thuận',
                'is-missing',
            );
        }

        notifyTotalsRecalc(row);
    };

    const evaluateAllRowsForSupplier = (supplierChanged = true) => {
        getRows().forEach((row) => evaluateRowAgainstSupplier(row, { supplierChanged }));
    };

    // Theo dõi nhập giá thủ công trên từng dòng
    rowsContainer?.addEventListener('input', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLInputElement) || !target.matches('[data-po-cost]')) {
            return;
        }
        const row = target.closest('[data-po-row]');
        if (!row) {
            return;
        }
        row.dataset.poCostManual = target.value.trim() !== '' ? '1' : '0';
        const supplierId = String(supplierSelect?.value || '');
        const editionId = String(row.querySelector('[data-po-edition]')?.value || '');
        if (supplierId && editionId) {
            const offer = getOfferFor(supplierId, editionId);
            if (row.dataset.poCostManual === '1') {
                setRowQuoteStatus(
                    row,
                    offer
                        ? `Đang dùng đơn giá thỏa thuận thủ công (báo giá NCC: ${formatVnd(offer.unit_cost_vnd)}).`
                        : 'Đang dùng đơn giá thỏa thuận thủ công (NCC chưa có báo giá niêm yết).',
                    'is-manual',
                );
            } else {
                setRowQuoteStatus(row, 'Chưa có báo giá — cần nhập giá thỏa thuận', 'is-missing');
            }
        }
    });

    // Khi chọn phiên bản sách trên dòng: tự kiểm tra báo giá của NCC đang chọn
    rowsContainer?.addEventListener('change', (event) => {
        const target = event.target;
        if (!(target instanceof HTMLSelectElement) || !target.matches('[data-po-edition]')) {
            return;
        }
        const row = target.closest('[data-po-row]');
        if (!row) {
            return;
        }
        row.dataset.poCostManual = '0';
        evaluateRowAgainstSupplier(row, { supplierChanged: false });
    });

    // Khi đổi trực tiếp <select name="supplier_id">
    supplierSelect?.addEventListener('change', () => {
        evaluateAllRowsForSupplier(true);
    });

    const clearElement = (el) => {
        if (!el) {
            return;
        }
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    };

    const buildOfferCard = (offer) => {
        const card = document.createElement('article');
        card.className = `bs-pp-offer-card${offer.is_selected_supplier ? ' is-selected' : ''}`;

        const top = document.createElement('div');
        top.className = 'bs-pp-offer-top';

        const supplierBox = document.createElement('div');
        supplierBox.className = 'bs-pp-offer-supplier';

        const nameEl = document.createElement('div');
        nameEl.className = 'bs-pp-offer-name';
        nameEl.textContent = `#${offer.rank} · ${offer.supplier_name}`;
        supplierBox.appendChild(nameEl);

        const codeEl = document.createElement('div');
        codeEl.className = 'bs-pp-offer-code';
        codeEl.textContent = `Mã NCC: ${offer.supplier_code}${offer.last_quoted_at ? ` · Cập nhật: ${offer.last_quoted_at}` : ''}`;
        supplierBox.appendChild(codeEl);

        const priceEl = document.createElement('div');
        priceEl.className = 'bs-pp-offer-price';
        priceEl.textContent = offer.formatted_unit_cost || formatVnd(offer.unit_cost_vnd);

        top.appendChild(supplierBox);
        top.appendChild(priceEl);
        card.appendChild(top);

        // Badges phân biệt rõ "Giá thấp nhất" vs "Đủ số lượng cung ứng" vs "Đang chọn trên PO"
        const badgesWrap = document.createElement('div');
        badgesWrap.className = 'bs-pp-badges';

        if (offer.is_selected_supplier) {
            const selectedBadge = document.createElement('span');
            selectedBadge.className = 'bs-pp-badge bs-pp-badge-selected';
            selectedBadge.textContent = 'Đang chọn trên PO';
            badgesWrap.appendChild(selectedBadge);
        }
        if (offer.is_lowest_price) {
            const lowestBadge = document.createElement('span');
            lowestBadge.className = 'bs-pp-badge bs-pp-badge-lowest';
            lowestBadge.textContent = 'Giá thấp nhất';
            badgesWrap.appendChild(lowestBadge);
        }
        if (offer.is_sufficient_supply) {
            const suffBadge = document.createElement('span');
            suffBadge.className = 'bs-pp-badge bs-pp-badge-sufficient';
            suffBadge.textContent = 'Đủ số lượng cung ứng';
            badgesWrap.appendChild(suffBadge);
        }
        if (badgesWrap.childNodes.length > 0) {
            card.appendChild(badgesWrap);
        }

        // Lưới thông số
        const grid = document.createElement('div');
        grid.className = 'bs-pp-offer-grid';

        const metrics = [
            { label: 'Số lượng NCC khai báo', value: offer.declared_stock_label || 'Chưa khai báo' },
            { label: 'Thời gian giao dự kiến', value: offer.lead_time_label || 'Chưa khai báo' },
            { label: 'Lãi gộp ước tính / cuốn', value: offer.estimated_margin_label || 'Ước tính: —' },
        ];

        metrics.forEach((metric) => {
            const box = document.createElement('div');
            box.className = 'bs-pp-offer-metric';
            const label = document.createElement('span');
            label.className = 'bs-pp-offer-metric-label';
            label.textContent = metric.label;
            const val = document.createElement('span');
            val.className = 'bs-pp-offer-metric-value';
            val.textContent = metric.value;
            box.appendChild(label);
            box.appendChild(val);
            grid.appendChild(box);
        });
        card.appendChild(grid);

        if (offer.supply_warning) {
            const warn = document.createElement('div');
            warn.className = 'bs-pp-offer-warning';
            warn.textContent = offer.supply_warning;
            card.appendChild(warn);
        }

        const actions = document.createElement('div');
        actions.className = 'bs-pp-offer-actions';

        const noteText = document.createElement('span');
        noteText.className = 'bs-ad-muted-meta';
        noteText.textContent = offer.is_selected_supplier
            ? 'Áp dụng báo giá này cho dòng sản phẩm hiện tại.'
            : 'Chọn nhà cung cấp này sẽ áp dụng cho toàn bộ đơn đặt mua.';
        actions.appendChild(noteText);

        const chooseBtn = document.createElement('button');
        chooseBtn.type = 'button';
        chooseBtn.className = offer.is_selected_supplier
            ? 'bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm'
            : 'bs-ui-btn bs-ui-btn-primary bs-ui-btn-sm';
        chooseBtn.textContent = offer.is_selected_supplier ? 'Áp dụng báo giá này' : 'Chọn nhà cung cấp này';
        chooseBtn.addEventListener('click', () => handleChooseSupplierFromComparison(offer));
        actions.appendChild(chooseBtn);

        card.appendChild(actions);

        return card;
    };

    const renderComparisonPanel = () => {
        if (!compareModal || !compareListEl) {
            return;
        }

        const payload = compareState.lastPayload;
        if (payload && payload.edition) {
            if (compareEditionEl) {
                compareEditionEl.textContent = `${payload.edition.book_title} — ${payload.edition.edition_label}`;
            }
            if (compareMetaEl) {
                compareMetaEl.textContent = `SKU: ${payload.edition.sku || '—'} · Giá bán lẻ hiện tại: ${payload.edition.formatted_retail_price} · Nhu cầu đặt: ${formatInt(payload.requested_qty)} cuốn`;
            }
        }

        // Hiển thị thông tin NCC đang chọn trên PO ngay cả khi nằm ngoài danh sách Top 3
        if (compareSelectedBanner) {
            const selectedOffer = payload?.selected_supplier_offer || null;
            const currentSupplierId = String(supplierSelect?.value || '');
            if (selectedOffer) {
                const isInVisible = compareState.loadedItems.some((item) => item.supplier_id === selectedOffer.supplier_id);
                compareSelectedBanner.textContent = isInVisible
                    ? `Nhà cung cấp đang chọn trên PO: ${selectedOffer.supplier_name} (Hạng #${selectedOffer.rank} · ${selectedOffer.formatted_unit_cost}).`
                    : `Nhà cung cấp đang chọn trên PO hiện nằm ngoài danh sách hiển thị: ${selectedOffer.supplier_name} (Hạng #${selectedOffer.rank} · ${selectedOffer.formatted_unit_cost} · ${selectedOffer.declared_stock_label}).`;
                compareSelectedBanner.classList.remove('bs-hidden');
            } else if (currentSupplierId) {
                const selectedOptionText = supplierSelect?.selectedOptions?.[0]?.textContent?.trim() || 'Nhà cung cấp đang chọn';
                compareSelectedBanner.textContent = `${selectedOptionText} hiện chưa có báo giá hợp lệ cho phiên bản sách này.`;
                compareSelectedBanner.classList.remove('bs-hidden');
            } else {
                compareSelectedBanner.classList.add('bs-hidden');
            }
        }

        clearElement(compareListEl);

        if (compareState.loadedItems.length === 0) {
            if (compareStatusEl) {
                compareStatusEl.textContent = 'Chưa có nhà cung cấp đang hoạt động nào gửi báo giá hợp lệ cho phiên bản sách này.';
                compareStatusEl.classList.remove('bs-hidden');
            }
        } else {
            compareStatusEl?.classList.add('bs-hidden');
            compareState.loadedItems.forEach((offer) => {
                compareListEl.appendChild(buildOfferCard(offer));
            });
        }

        const visibleCount = compareState.loadedItems.length;
        const totalCount = compareState.totalCount;

        if (compareCountEl) {
            compareCountEl.textContent = totalCount > 0
                ? `Đang hiển thị ${formatInt(visibleCount)} / ${formatInt(totalCount)} nhà cung cấp có báo giá`
                : 'Không có báo giá phù hợp';
        }

        if (compareLoadMoreBtn) {
            const hasMore = visibleCount < totalCount;
            compareLoadMoreBtn.classList.toggle('bs-hidden', !hasMore);
            compareLoadMoreBtn.disabled = compareState.loading;
        }

        if (compareCollapseBtn) {
            compareCollapseBtn.classList.toggle('bs-hidden', visibleCount <= 3);
        }
    };

    const fetchComparisonSlice = async ({ append = false } = {}) => {
        if (!comparisonUrl || !compareState.editionId || compareState.loading) {
            return;
        }

        compareState.loading = true;
        if (compareStatusEl && !append) {
            compareStatusEl.textContent = 'Đang tải và xếp hạng báo giá từ các nhà cung cấp...';
            compareStatusEl.classList.remove('bs-hidden');
        }
        if (compareLoadMoreBtn) {
            compareLoadMoreBtn.disabled = true;
        }

        const offset = append ? compareState.loadedItems.length : 0;
        const params = new URLSearchParams({
            book_edition_id: compareState.editionId,
            requested_qty: String(compareState.requestedQty),
            offset: String(offset),
            limit: String(compareState.limit),
        });

        const selectedSupplierId = String(supplierSelect?.value || '');
        if (selectedSupplierId) {
            params.set('selected_supplier_id', selectedSupplierId);
        }

        try {
            const response = await fetch(`${comparisonUrl}?${params.toString()}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            const payload = await response.json();
            if (!response.ok || !payload?.ok) {
                throw new Error(payload?.message || 'Không thể tải danh sách báo giá nhà cung cấp.');
            }

            const data = payload.data;
            compareState.lastPayload = data;
            compareState.totalCount = Number(data.total_count || 0);
            compareState.loadedItems = append
                ? [...compareState.loadedItems, ...(data.items || [])]
                : [...(data.items || [])];

            // Đồng bộ cache báo giá client-side để đánh giá lại các dòng tức thì
            (data.items || []).forEach((item) => {
                const sKey = String(item.supplier_id);
                if (!offersMap[sKey]) {
                    offersMap[sKey] = {};
                }
                offersMap[sKey][String(compareState.editionId)] = {
                    unit_cost_vnd: Number(item.unit_cost_vnd),
                    declared_available_qty: Number(item.declared_stock_quantity || 0),
                    lead_time_days: item.lead_time_days,
                };
            });

            renderComparisonPanel();
        } catch (error) {
            if (compareStatusEl) {
                compareStatusEl.textContent = error?.message || 'Đã xảy ra lỗi khi tải báo giá nhà cung cấp.';
                compareStatusEl.classList.remove('bs-hidden');
            }
        } finally {
            compareState.loading = false;
            if (compareLoadMoreBtn) {
                compareLoadMoreBtn.disabled = false;
            }
        }
    };

    const applySupplierSwitch = (offer) => {
        if (!supplierSelect || !offer) {
            return;
        }

        const newSupplierId = String(offer.supplier_id);
        let optionExists = Array.from(supplierSelect.options).some((opt) => String(opt.value) === newSupplierId);
        if (!optionExists) {
            const opt = document.createElement('option');
            opt.value = newSupplierId;
            opt.textContent = `${offer.supplier_name} (${offer.supplier_code})`;
            supplierSelect.appendChild(opt);
        }

        if (!offersMap[newSupplierId]) {
            offersMap[newSupplierId] = {};
        }
        offersMap[newSupplierId][String(compareState.editionId)] = {
            unit_cost_vnd: Number(offer.unit_cost_vnd),
            declared_available_qty: Number(offer.declared_stock_quantity || 0),
            lead_time_days: offer.lead_time_days,
        };

        supplierSelect.value = newSupplierId;

        // Dòng đang so sánh: áp dụng trực tiếp báo giá người dùng vừa chọn
        if (compareState.activeRow) {
            const activeCostInput = compareState.activeRow.querySelector('[data-po-cost]');
            if (activeCostInput) {
                activeCostInput.value = String(offer.unit_cost_vnd);
            }
            compareState.activeRow.dataset.poCostManual = '0';
        }

        // Đánh giá lại toàn bộ các dòng còn lại trên PO (giữ nguyên sản phẩm, số lượng & giá nhập tay)
        evaluateAllRowsForSupplier(true);

        closeModalEl(switchModal);
        closeModalEl(compareModal);
        showInlineNotice(
            `Đã chuyển toàn bộ đơn đặt mua sang nhà cung cấp ${offer.supplier_name} (${offer.supplier_code}) và cập nhật đối chiếu báo giá theo từng dòng.`,
            'success',
        );
    };

    const handleChooseSupplierFromComparison = (offer) => {
        const currentSupplierId = String(supplierSelect?.value || '');
        const targetSupplierId = String(offer.supplier_id);

        if (currentSupplierId === targetSupplierId) {
            if (compareState.activeRow) {
                const costInput = compareState.activeRow.querySelector('[data-po-cost]');
                if (costInput) {
                    costInput.value = String(offer.unit_cost_vnd);
                }
                compareState.activeRow.dataset.poCostManual = '0';
                setRowQuoteStatus(
                    compareState.activeRow,
                    `Đã áp dụng báo giá của ${offer.supplier_name}: ${offer.formatted_unit_cost}.`,
                    'is-quoted',
                );
                notifyTotalsRecalc(compareState.activeRow);
            }
            closeModalEl(compareModal);
            return;
        }

        // Bất biến 1 PO = 1 Nhà cung cấp: hiển thị hộp thoại xác nhận rõ phạm vi toàn đơn
        pendingSwitchOffer = offer;
        if (switchMessageEl) {
            const currentName = supplierSelect?.selectedOptions?.[0]?.textContent?.trim();
            switchMessageEl.textContent = currentSupplierId && currentName
                ? `Một đơn đặt mua chỉ áp dụng cho duy nhất một nhà cung cấp. Chuyển từ "${currentName}" sang "${offer.supplier_name} (${offer.supplier_code})" sẽ áp dụng cho TOÀN BỘ đơn đặt mua. Tất cả phiên bản sách và số lượng đã chọn sẽ được giữ nguyên; các dòng chưa có báo giá từ nhà cung cấp mới sẽ được đánh dấu "Chưa có báo giá — cần nhập giá thỏa thuận" và không ghi đè đơn giá bạn đã nhập thủ công.`
                : `Chọn "${offer.supplier_name} (${offer.supplier_code})" làm nhà cung cấp duy nhất cho toàn bộ đơn đặt mua này? Toàn bộ dòng sách và số lượng đã chọn sẽ được giữ nguyên.`;
        }
        openModalEl(switchModal);
    };

    // Click nút "So sánh giá cung ứng" trên từng dòng PO
    rowsContainer?.addEventListener('click', (event) => {
        const trigger = event.target?.closest?.('[data-po-compare-btn]');
        if (!trigger) {
            return;
        }
        const row = trigger.closest('[data-po-row]');
        if (!row) {
            return;
        }
        const editionId = String(row.querySelector('[data-po-edition]')?.value || '');
        if (!editionId) {
            showInlineNotice('Vui lòng chọn phiên bản sách in ở dòng này trước khi so sánh báo giá nhà cung cấp.', 'warning');
            row.querySelector('[data-po-edition]')?.focus();
            return;
        }

        const qty = Math.max(1, parseInt(String(row.querySelector('[data-po-qty]')?.value || '1'), 10) || 1);
        compareState.activeRow = row;
        compareState.editionId = editionId;
        compareState.requestedQty = qty;
        compareState.offset = 0;
        compareState.loadedItems = [];
        compareState.lastPayload = null;

        clearElement(compareListEl);
        openModalEl(compareModal);
        fetchComparisonSlice({ append: false });
    });

    compareLoadMoreBtn?.addEventListener('click', () => {
        fetchComparisonSlice({ append: true });
    });

    compareCollapseBtn?.addEventListener('click', () => {
        compareState.loadedItems = compareState.loadedItems.slice(0, 3);
        renderComparisonPanel();
    });

    switchConfirmBtn?.addEventListener('click', () => {
        if (pendingSwitchOffer) {
            const target = pendingSwitchOffer;
            pendingSwitchOffer = null;
            applySupplierSwitch(target);
        }
    });

    switchCancelBtn?.addEventListener('click', () => {
        pendingSwitchOffer = null;
        closeModalEl(switchModal);
    });

    // Modal tạo nhanh Nhà cung cấp (+ Thêm nhà cung cấp)
    const clearQuickSupplierErrors = () => {
        if (!quickSupplierModal) {
            return;
        }
        if (quickSupplierErrorBanner) {
            quickSupplierErrorBanner.textContent = '';
            quickSupplierErrorBanner.classList.add('bs-hidden');
        }
        quickSupplierModal.querySelectorAll('[data-qs-error]').forEach((el) => {
            el.textContent = '';
            el.classList.add('bs-hidden');
        });
        quickSupplierModal.querySelectorAll('.bs-ad-input-error').forEach((el) => {
            el.classList.remove('bs-ad-input-error');
        });
    };

    quickSupplierOpenBtn?.addEventListener('click', () => {
        clearQuickSupplierErrors();
        openModalEl(quickSupplierModal);
        quickSupplierForm?.querySelector('input[name="name"]')?.focus();
    });

    quickSupplierForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!quickSupplierUrl) {
            return;
        }

        clearQuickSupplierErrors();

        const formData = new FormData(quickSupplierForm);
        const payload = {};
        formData.forEach((value, key) => {
            payload[key] = typeof value === 'string' ? value.trim() : value;
        });

        if (quickSupplierSubmitBtn) {
            quickSupplierSubmitBtn.disabled = true;
            quickSupplierSubmitBtn.setAttribute('aria-busy', 'true');
        }

        try {
            const response = await fetch(quickSupplierUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: JSON.stringify(payload),
            });

            const data = await response.json();

            if (response.status === 422 && data?.errors) {
                Object.entries(data.errors).forEach(([field, messages]) => {
                    const errEl = quickSupplierModal?.querySelector(`[data-qs-error="${field}"]`);
                    const inputEl = quickSupplierForm.querySelector(`[name="${field}"]`);
                    const firstMsg = Array.isArray(messages) ? messages[0] : String(messages);
                    if (errEl) {
                        errEl.textContent = firstMsg;
                        errEl.classList.remove('bs-hidden');
                    }
                    inputEl?.classList.add('bs-ad-input-error');
                });
                if (quickSupplierErrorBanner) {
                    quickSupplierErrorBanner.textContent = data.message || 'Vui lòng kiểm tra lại thông tin nhà cung cấp.';
                    quickSupplierErrorBanner.classList.remove('bs-hidden');
                }
                return;
            }

            if (!response.ok || !data?.ok || !data?.supplier) {
                throw new Error(data?.message || 'Không thể tạo mới nhà cung cấp.');
            }

            const created = data.supplier;
            if (supplierSelect) {
                const option = document.createElement('option');
                option.value = String(created.id);
                option.textContent = created.label || `${created.name} (${created.code})`;
                supplierSelect.appendChild(option);
                supplierSelect.value = String(created.id);
            }

            offersMap[String(created.id)] = {};
            evaluateAllRowsForSupplier(true);

            quickSupplierForm.reset();
            closeModalEl(quickSupplierModal);
            showInlineNotice(
                data.message || `Đã thêm nhà cung cấp ${created.name} (${created.code}) và chọn cho đơn đặt mua hiện tại.`,
                'success',
            );
        } catch (error) {
            if (quickSupplierErrorBanner) {
                quickSupplierErrorBanner.textContent = error?.message || 'Không thể tạo nhà cung cấp. Vui lòng thử lại.';
                quickSupplierErrorBanner.classList.remove('bs-hidden');
            }
        } finally {
            if (quickSupplierSubmitBtn) {
                quickSupplierSubmitBtn.disabled = false;
                quickSupplierSubmitBtn.removeAttribute('aria-busy');
            }
        }
    });

    // Đánh giá ban đầu cho các dòng đang có (không xóa giá trị old() / default hiện tại)
    quickOfferOpenBtn?.addEventListener('click', () => {
        if (!quickOfferPanel) {
            return;
        }
        quickOfferPanel.classList.toggle('bs-hidden');
        if (!quickOfferPanel.classList.contains('bs-hidden')) {
            const supSel = quickOfferForm?.querySelector('#qo-supplier-id');
            if (supSel && supplierSelect?.value && !supSel.value) {
                supSel.value = supplierSelect.value;
            }
            quickOfferErrorEl?.classList.add('bs-hidden');
        }
    });

    quickOfferCancelBtn?.addEventListener('click', () => {
        quickOfferPanel?.classList.add('bs-hidden');
    });

    quickOfferForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!quickOfferUrl || !compareState.editionId) {
            return;
        }
        if (quickOfferErrorEl) {
            quickOfferErrorEl.textContent = '';
            quickOfferErrorEl.classList.add('bs-hidden');
        }
        if (quickOfferSubmitBtn) {
            quickOfferSubmitBtn.disabled = true;
        }

        const formData = new FormData(quickOfferForm);
        const payload = {
            supplier_id: Number(formData.get('supplier_id') || 0),
            book_edition_id: Number(compareState.editionId),
            quoted_unit_cost_vnd: formData.get('quoted_unit_cost_vnd') !== '' ? Number(formData.get('quoted_unit_cost_vnd')) : null,
            declared_available_qty: formData.get('declared_available_qty') !== '' ? Number(formData.get('declared_available_qty')) : 0,
            lead_time_days: formData.get('lead_time_days') !== '' ? Number(formData.get('lead_time_days')) : null,
        };

        try {
            const response = await fetch(quickOfferUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(payload),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.ok) {
                const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                throw new Error(firstErr || data.message || 'Không thể ghi nhận báo giá.');
            }

            if (data.offer) {
                const sKey = String(data.offer.supplier_id);
                const eKey = String(data.offer.book_edition_id);
                if (!offersMap[sKey]) {
                    offersMap[sKey] = {};
                }
                offersMap[sKey][eKey] = {
                    unit_cost_vnd: data.offer.unit_cost_vnd,
                    declared_available_qty: data.offer.declared_available_qty,
                    lead_time_days: data.offer.lead_time_days,
                };
            }

            quickOfferForm.reset();
            quickOfferPanel?.classList.add('bs-hidden');
            showInlineNotice(data.message || 'Đã ghi nhận báo giá nhà cung cấp.', 'success');

            if (compareState.activeRow) {
                const compareBtn = compareState.activeRow.querySelector('[data-po-compare-btn]');
                compareBtn?.click();
            }
        } catch (error) {
            if (quickOfferErrorEl) {
                quickOfferErrorEl.textContent = error?.message || 'Không thể ghi nhận báo giá.';
                quickOfferErrorEl.classList.remove('bs-hidden');
            }
        } finally {
            if (quickOfferSubmitBtn) {
                quickOfferSubmitBtn.disabled = false;
            }
        }
    });

    getRows().forEach((row) => {
        const supplierId = String(supplierSelect?.value || '');
        const editionId = String(row.querySelector('[data-po-edition]')?.value || '');
        if (supplierId && editionId) {
            const offer = getOfferFor(supplierId, editionId);
            const costVal = parseInt(String(row.querySelector('[data-po-cost]')?.value || ''), 10);
            if (offer && Number(offer.unit_cost_vnd) === costVal) {
                row.dataset.poCostManual = '0';
                setRowQuoteStatus(row, `Đang áp dụng báo giá của NCC đã chọn: ${formatVnd(offer.unit_cost_vnd)}.`, 'is-quoted');
            } else if (!offer) {
                setRowQuoteStatus(row, 'Chưa có báo giá — cần nhập giá thỏa thuận', 'is-missing');
            }
        }
    });
};

/**
 * Khởi tạo cụm phân tích thương mại đa tab và máy tính đề xuất giá bán lẻ trên trang Chi tiết Sách.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export const initBookCommercialAnalysisUi = (root = document) => {
    const containers = root.querySelectorAll('[data-book-commercial-analysis]');
    containers.forEach((container) => {
        if (container.dataset.bsCommercialBound === '1') {
            return;
        }
        container.dataset.bsCommercialBound = '1';

        const editionButtons = Array.from(container.querySelectorAll('[data-commercial-edition-btn]'));
        const editionPanels = Array.from(container.querySelectorAll('[data-commercial-edition-panel]'));
        const tabButtons = Array.from(container.querySelectorAll('[data-commercial-tab-btn]'));

        let activeEditionId = container.getAttribute('data-active-edition') || (editionPanels[0]?.getAttribute('data-commercial-edition-panel') || '');
        let activeTab = container.getAttribute('data-active-tab') || 'overview';

        const syncVisibility = () => {
            editionButtons.forEach((btn) => {
                const isSelected = btn.getAttribute('data-commercial-edition-btn') === activeEditionId;
                btn.classList.toggle('is-active', isSelected);
                btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            });

            tabButtons.forEach((btn) => {
                const isSelected = btn.getAttribute('data-commercial-tab-btn') === activeTab;
                btn.classList.toggle('is-active', isSelected);
                btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
                btn.setAttribute('tabindex', isSelected ? '0' : '-1');
            });

            editionPanels.forEach((panel) => {
                const panelEditionId = panel.getAttribute('data-commercial-edition-panel');
                const isActiveEdition = panelEditionId === activeEditionId;
                panel.classList.toggle('bs-hidden', !isActiveEdition);

                if (isActiveEdition) {
                    panel.querySelectorAll('[data-commercial-tab-panel]').forEach((tabPanel) => {
                        const isTabActive = tabPanel.getAttribute('data-commercial-tab-panel') === activeTab;
                        tabPanel.classList.toggle('bs-hidden', !isTabActive);
                    });
                }
            });
        };

        editionButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                activeEditionId = btn.getAttribute('data-commercial-edition-btn') || activeEditionId;
                syncVisibility();
            });
        });

        tabButtons.forEach((btn, idx) => {
            btn.addEventListener('click', () => {
                activeTab = btn.getAttribute('data-commercial-tab-btn') || 'overview';
                syncVisibility();
            });

            btn.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
                    return;
                }
                event.preventDefault();
                const nextIndex = event.key === 'ArrowRight'
                    ? (idx + 1) % tabButtons.length
                    : (idx - 1 + tabButtons.length) % tabButtons.length;
                const nextBtn = tabButtons[nextIndex];
                if (nextBtn) {
                    activeTab = nextBtn.getAttribute('data-commercial-tab-btn') || activeTab;
                    syncVisibility();
                    nextBtn.focus();
                }
            });
        });

        // Khởi tạo máy tính đề xuất giá bán lẻ cho từng phiên bản
        container.querySelectorAll('[data-pricing-calculator]').forEach((calcEl) => {
            const configScript = calcEl.querySelector('script[data-pricing-config]');
            if (!configScript) {
                return;
            }

            let config = null;
            try {
                config = JSON.parse(configScript.textContent || '{}');
            } catch {
                return;
            }

            const basisSelect = calcEl.querySelector('[data-pricing-basis]');
            const marginInput = calcEl.querySelector('[data-pricing-margin]');
            const roundingSelect = calcEl.querySelector('[data-pricing-rounding]');
            const refCostEl = calcEl.querySelector('[data-pricing-ref-cost]');
            const suggestedEl = calcEl.querySelector('[data-pricing-suggested]');
            const expectedProfitEl = calcEl.querySelector('[data-pricing-expected-profit]');
            const currentMarginEl = calcEl.querySelector('[data-pricing-current-margin]');
            const warningBox = calcEl.querySelector('[data-pricing-warning]');
            const applyBtn = calcEl.querySelector('[data-pricing-apply-btn]');

            const panelRoot = calcEl.closest('[data-commercial-tab-panel]');
            const targetPriceInput = panelRoot?.querySelector('[data-price-update-input]');

            let latestSuggestedVnd = null;

            const recalculate = () => {
                const basisKey = String(basisSelect?.value || 'weighted_avg');
                const rawMargin = parseFloat(String(marginInput?.value ?? '30'));
                const marginPct = Number.isFinite(rawMargin) ? rawMargin : 30;

                const basisMeta = config.cost_bases?.[basisKey] || null;
                const refCost = basisMeta && basisMeta.cost_vnd !== null && basisMeta.cost_vnd !== undefined
                    ? Number(basisMeta.cost_vnd)
                    : null;
                const currentRetail = Number(config.current_retail_price_vnd || 0);

                if (refCostEl) {
                    refCostEl.textContent = refCost !== null ? formatVnd(refCost) : 'Chưa có dữ liệu';
                }

                if (marginPct < 0 || marginPct >= 95) {
                    latestSuggestedVnd = null;
                    if (suggestedEl) {
                        suggestedEl.textContent = 'Biên LN mục tiêu không hợp lệ (0% – <95%)';
                    }
                    if (expectedProfitEl) {
                        expectedProfitEl.textContent = '—';
                    }
                    if (applyBtn) {
                        applyBtn.disabled = true;
                    }
                    return;
                }

                if (refCost === null) {
                    latestSuggestedVnd = null;
                    if (suggestedEl) {
                        suggestedEl.textContent = 'Chưa đủ dữ liệu giá vốn';
                    }
                    if (expectedProfitEl) {
                        expectedProfitEl.textContent = '—';
                    }
                    if (currentMarginEl) {
                        currentMarginEl.textContent = '—';
                    }
                    if (warningBox) {
                        warningBox.classList.add('bs-hidden');
                    }
                    if (applyBtn) {
                        applyBtn.disabled = true;
                    }
                    return;
                }

                const marginDecimal = marginPct / 100;
                const rawSuggested = refCost > 0 ? Math.ceil(refCost / (1 - marginDecimal)) : 0;
                const roundingUnit = parseInt(String(roundingSelect?.value || '1'), 10);
                const safeUnit = Number.isFinite(roundingUnit) && roundingUnit > 1 ? roundingUnit : 1;
                const suggested = safeUnit > 1 && rawSuggested > 0
                    ? Math.ceil(rawSuggested / safeUnit) * safeUnit
                    : rawSuggested;
                latestSuggestedVnd = suggested;

                const expectedProfit = suggested - refCost;
                const effectiveMarginPct = suggested > 0 ? ((expectedProfit / suggested) * 100) : marginPct;
                const currentProfit = currentRetail - refCost;
                const currentMargin = currentRetail > 0 ? ((currentProfit / currentRetail) * 100) : null;

                if (suggestedEl) {
                    suggestedEl.textContent = formatVnd(suggested);
                }
                if (expectedProfitEl) {
                    expectedProfitEl.textContent = `${formatVnd(expectedProfit)} / cuốn (biên ${effectiveMarginPct.toFixed(2).replace('.', ',')}%)`;
                }
                if (currentMarginEl) {
                    currentMarginEl.textContent = currentMargin !== null
                        ? `${formatVnd(currentProfit)} (${currentMargin.toFixed(1).replace('.', ',')}%)`
                        : 'Chưa thiết lập giá bán';
                }
                if (applyBtn) {
                    applyBtn.disabled = false;
                }

                if (warningBox) {
                    if (currentRetail < refCost) {
                        warningBox.textContent = `Cảnh báo: Giá bán lẻ hiện tại (${formatVnd(currentRetail)}) thấp hơn giá vốn tham chiếu (${formatVnd(refCost)}).`;
                        warningBox.classList.remove('bs-hidden', 'bs-pp-inline-notice-warning');
                        warningBox.classList.add('bs-pp-inline-notice-danger');
                    } else if (currentRetail < suggested) {
                        warningBox.textContent = `Giá bán lẻ hiện tại (${formatVnd(currentRetail)}) thấp hơn mức đề xuất (${formatVnd(suggested)}) cho biên lợi nhuận gộp ${marginPct.toFixed(1).replace('.', ',')}%.`;
                        warningBox.classList.remove('bs-hidden', 'bs-pp-inline-notice-danger');
                        warningBox.classList.add('bs-pp-inline-notice-warning');
                    } else {
                        warningBox.textContent = '';
                        warningBox.classList.add('bs-hidden');
                    }
                }
            };

            basisSelect?.addEventListener('change', recalculate);
            marginInput?.addEventListener('input', recalculate);
            roundingSelect?.addEventListener('change', recalculate);

            applyBtn?.addEventListener('click', () => {
                if (latestSuggestedVnd !== null && targetPriceInput) {
                    targetPriceInput.value = String(latestSuggestedVnd);
                    targetPriceInput.focus();
                }
            });

            recalculate();
        });

        syncVisibility();
    });
};
