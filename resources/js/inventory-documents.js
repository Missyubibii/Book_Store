import '../css/inventory-documents.css';

/**
 * Tương tác Vanilla JS thuần (progressive enhancement, không dùng Alpine runtime)
 * cho màn hình Quản lý kho hàng (menu thao tác gọn) và Biểu mẫu Chứng từ kho có kiểm soát.
 *
 * Flow:
 * - `[data-inv-dropdown]`: đóng/mở menu thả xuống (`Nghiệp vụ khác ▾`, `Thao tác ▾`) bằng event delegation.
 * - `form[data-inv-doc-form]`: chuyển loại chứng từ, đồng bộ `Loại nghiệp vụ`, nhãn kho/đơn vị,
 *   thêm/xóa dòng sách in, bật/tắt `Chưa xác định được giá vốn` theo từng dòng,
 *   và xem trước tồn kho thực tế theo đúng kho đã chọn (`Chưa chọn kho` khi chưa chọn).
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export const initInventoryDocumentsUi = (root = document) => {
    bindInventoryDropdowns();
    initDocumentCreateForm(root);
};

const bindInventoryDropdowns = () => {
    if (document.documentElement.dataset.bsInvDropdownBound === '1') {
        return;
    }
    document.documentElement.dataset.bsInvDropdownBound = '1';

    const closeAll = (exceptContainer = null) => {
        document.querySelectorAll('[data-inv-dropdown]').forEach((container) => {
            if (container === exceptContainer) {
                return;
            }
            const trigger = container.querySelector('[data-inv-dropdown-trigger]');
            const menu = container.querySelector('[data-inv-dropdown-menu]');
            if (menu) {
                menu.hidden = true;
            }
            if (trigger) {
                trigger.setAttribute('aria-expanded', 'false');
            }
        });
    };

    document.addEventListener('click', (event) => {
        const trigger = event.target?.closest?.('[data-inv-dropdown-trigger]');
        if (trigger) {
            event.preventDefault();
            const container = trigger.closest('[data-inv-dropdown]');
            const menu = container?.querySelector('[data-inv-dropdown-menu]');
            if (!container || !menu) {
                return;
            }
            const willOpen = menu.hidden;
            closeAll(container);
            menu.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            return;
        }

        if (!event.target?.closest?.('[data-inv-dropdown-menu]')) {
            closeAll();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeAll();
        }
    });
};

const initDocumentCreateForm = (root = document) => {
    const form = root.querySelector('form[data-inv-doc-form]');
    if (!form || form.dataset.bsInvDocBound === '1') {
        return;
    }
    form.dataset.bsInvDocBound = '1';

    const formatInt = (value) => new Intl.NumberFormat('vi-VN').format(Number(value) || 0);

    const parseJsonScript = (id, fallback) => {
        const el = document.getElementById(id);
        if (!el || !el.textContent) {
            return fallback;
        }
        try {
            return JSON.parse(el.textContent);
        } catch {
            return fallback;
        }
    };

    const subtypeMap = parseJsonScript('inv-doc-subtypes-json', {});
    const branchBalances = parseJsonScript('inv-doc-branch-balances-json', {});

    const typeRadios = Array.from(form.querySelectorAll('input[name="document_type"]'));
    const subtypeSelect = form.querySelector('[data-doc-subtype]');
    const branchSelect = form.querySelector('[data-doc-branch]');
    const branchLabel = form.querySelector('[data-doc-branch-label]');
    const originLabel = form.querySelector('[data-doc-origin-label]');
    const originInput = form.querySelector('[data-doc-origin-input]');
    const linesContainer = form.querySelector('[data-doc-lines]');
    const lineTemplate = document.getElementById('inv-doc-line-template');
    const addLineBtn = form.querySelector('[data-doc-add-line]');
    const duplicateWarning = form.querySelector('[data-doc-duplicate-warning]');

    let nextIndex = linesContainer
        ? linesContainer.querySelectorAll('[data-doc-line]').length
        : 0;

    const getCurrentType = () => {
        const checked = typeRadios.find((radio) => radio.checked);
        return checked ? checked.value : 'exceptional_receipt';
    };

    const syncTypeMetadata = () => {
        const docType = getCurrentType();

        typeRadios.forEach((radio) => {
            const card = radio.closest('.bs-doc-type-option');
            if (card) {
                card.classList.toggle('is-active', radio.checked);
            }
        });

        if (branchLabel) {
            branchLabel.textContent = docType === 'exceptional_receipt'
                ? 'Kho tiếp nhận'
                : docType === 'exceptional_issue'
                    ? 'Kho xuất'
                    : 'Kho kiểm kê';
        }

        if (originLabel) {
            originLabel.textContent = docType === 'exceptional_receipt'
                ? 'Nguồn gốc hàng hóa'
                : docType === 'exceptional_issue'
                    ? 'Đơn vị / Người tiếp nhận'
                    : 'Đơn vị / Tổ kiểm kê (không bắt buộc)';
        }

        if (originInput) {
            originInput.required = docType === 'exceptional_receipt';
        }

        if (subtypeSelect) {
            const allowed = subtypeMap[docType] || {};
            const currentVal = subtypeSelect.value;
            const entries = Object.entries(allowed);

            while (subtypeSelect.firstChild) {
                subtypeSelect.removeChild(subtypeSelect.firstChild);
            }

            entries.forEach(([value, label]) => {
                const opt = document.createElement('option');
                opt.value = value;
                opt.textContent = String(label);
                subtypeSelect.appendChild(opt);
            });

            if (Object.prototype.hasOwnProperty.call(allowed, currentVal)) {
                subtypeSelect.value = currentVal;
            } else if (entries.length > 0) {
                subtypeSelect.value = entries[0][0];
            }
        }

        syncAllLines();
    };

    const syncLine = (row) => {
        const docType = getCurrentType();
        const branchId = branchSelect ? String(branchSelect.value || '') : '';
        const editionSelect = row.querySelector('[data-doc-edition]');
        const editionId = editionSelect ? String(editionSelect.value || '') : '';
        const qtyLabel = row.querySelector('[data-doc-qty-label]');
        const qtyInput = row.querySelector('[data-doc-qty]');
        const costSection = row.querySelector('[data-doc-cost-section]');
        const unknownCheckbox = row.querySelector('[data-doc-cost-unknown]');
        const costModeHidden = row.querySelector('[data-doc-cost-mode]');
        const unitCostInput = row.querySelector('[data-doc-unit-cost]');
        const previewEl = row.querySelector('[data-doc-balance-preview]');

        if (qtyLabel) {
            qtyLabel.textContent = docType === 'exceptional_receipt'
                ? 'Số lượng nhập'
                : docType === 'exceptional_issue'
                    ? 'Số lượng xuất'
                    : 'Số lượng kiểm kê thực tế';
        }

        if (qtyInput) {
            qtyInput.min = docType === 'inventory_count' ? '0' : '1';
        }

        // Giá vốn áp dụng cho phiếu nhập kho đặc biệt và phiếu kiểm kê (khi có chênh lệch thừa)
        const showCost = docType !== 'exceptional_issue';
        if (costSection) {
            costSection.hidden = !showCost;
        }

        if (unknownCheckbox && costModeHidden && unitCostInput) {
            const isUnknown = !showCost || unknownCheckbox.checked;
            costModeHidden.value = isUnknown ? 'unknown' : 'known';
            unitCostInput.disabled = isUnknown;
            unitCostInput.required = showCost && !isUnknown;
            if (isUnknown) {
                unitCostInput.value = '';
            }
        }

        if (!previewEl) {
            return;
        }

        previewEl.classList.remove('is-warning', 'is-danger');

        if (!branchId) {
            previewEl.textContent = 'Chưa chọn kho — vui lòng chọn kho cụ thể để xem tồn kho thực tế.';
            previewEl.classList.add('is-warning');
            return;
        }

        if (!editionId) {
            previewEl.textContent = 'Chưa chọn phiên bản sách in.';
            return;
        }

        const entry = branchBalances?.[editionId]?.[branchId] || { physical: 0, reserved: 0, available: 0 };
        const physical = Number(entry.physical || 0);
        const reserved = Number(entry.reserved || 0);
        const available = Number(entry.available || 0);
        const qtyVal = qtyInput && qtyInput.value !== '' ? parseInt(qtyInput.value, 10) : NaN;

        let summary = `Tại kho đã chọn: Tồn vật lý ${formatInt(physical)} · Giữ chỗ ${formatInt(reserved)} · Khả dụng ${formatInt(available)} cuốn.`;

        if (!Number.isNaN(qtyVal)) {
            if (docType === 'exceptional_issue' && qtyVal > available) {
                summary += ` Cảnh báo: Số lượng xuất (${formatInt(qtyVal)}) vượt quá tồn khả dụng tại kho này!`;
                previewEl.classList.add('is-danger');
            } else if (docType === 'inventory_count') {
                const delta = qtyVal - physical;
                if (qtyVal < reserved) {
                    summary += ` Cảnh báo: Số lượng kiểm kê (${formatInt(qtyVal)}) nhỏ hơn số đang giữ chỗ (${formatInt(reserved)})!`;
                    previewEl.classList.add('is-danger');
                } else if (delta > 0) {
                    summary += ` Chênh lệch dự kiến: Thừa +${formatInt(delta)} cuốn.`;
                } else if (delta < 0) {
                    summary += ` Chênh lệch dự kiến: Thiếu ${formatInt(delta)} cuốn.`;
                } else {
                    summary += ' Khớp tồn sổ sách (không phát sinh bút toán).';
                }
            }
        }

        previewEl.textContent = summary;
    };

    const syncDuplicates = () => {
        if (!linesContainer || !duplicateWarning) {
            return;
        }
        const seen = new Set();
        let hasDup = false;
        linesContainer.querySelectorAll('[data-doc-edition]').forEach((select) => {
            const val = String(select.value || '');
            if (val !== '') {
                if (seen.has(val)) {
                    hasDup = true;
                }
                seen.add(val);
            }
        });
        duplicateWarning.hidden = !hasDup;
    };

    const syncAllLines = () => {
        if (!linesContainer) {
            return;
        }
        const rows = Array.from(linesContainer.querySelectorAll('[data-doc-line]'));
        rows.forEach((row, idx) => {
            const titleEl = row.querySelector('[data-doc-line-number]');
            if (titleEl) {
                titleEl.textContent = `Dòng sách #${idx + 1}`;
            }
            const removeBtn = row.querySelector('[data-doc-remove-line]');
            if (removeBtn) {
                removeBtn.disabled = rows.length <= 1;
            }
            syncLine(row);
        });
        syncDuplicates();
    };

    const bindLineEvents = (row) => {
        row.querySelector('[data-doc-edition]')?.addEventListener('change', () => {
            syncLine(row);
            syncDuplicates();
        });
        row.querySelector('[data-doc-qty]')?.addEventListener('input', () => syncLine(row));
        row.querySelector('[data-doc-cost-unknown]')?.addEventListener('change', () => syncLine(row));
        row.querySelector('[data-doc-remove-line]')?.addEventListener('click', () => {
            if (!linesContainer) {
                return;
            }
            if (linesContainer.querySelectorAll('[data-doc-line]').length <= 1) {
                return;
            }
            row.remove();
            syncAllLines();
        });
    };

    typeRadios.forEach((radio) => {
        radio.addEventListener('change', syncTypeMetadata);
    });

    branchSelect?.addEventListener('change', syncAllLines);

    if (linesContainer) {
        linesContainer.querySelectorAll('[data-doc-line]').forEach(bindLineEvents);
    }

    addLineBtn?.addEventListener('click', () => {
        if (!linesContainer || !lineTemplate || !(lineTemplate instanceof HTMLTemplateElement)) {
            return;
        }
        const idx = nextIndex++;
        const fragment = lineTemplate.content.cloneNode(true);
        const row = fragment.querySelector('[data-doc-line]');
        if (!row) {
            return;
        }

        row.querySelectorAll('[name]').forEach((el) => {
            const name = el.getAttribute('name');
            if (name && name.includes('__INDEX__')) {
                el.setAttribute('name', name.replace(/__INDEX__/g, String(idx)));
            }
        });
        row.querySelectorAll('[id]').forEach((el) => {
            const id = el.getAttribute('id');
            if (id && id.includes('__INDEX__')) {
                el.setAttribute('id', id.replace(/__INDEX__/g, String(idx)));
            }
        });
        row.querySelectorAll('label[for]').forEach((el) => {
            const forAttr = el.getAttribute('for');
            if (forAttr && forAttr.includes('__INDEX__')) {
                el.setAttribute('for', forAttr.replace(/__INDEX__/g, String(idx)));
            }
        });

        bindLineEvents(row);
        linesContainer.appendChild(row);
        syncAllLines();
    });

    syncTypeMetadata();
};
