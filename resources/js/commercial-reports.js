/**
 * Tương tác Vanilla JS cho Báo cáo kinh doanh (`/quan-tri/bao-cao-kinh-doanh`)
 * và Thống kê danh mục (`/quan-tri/danh-muc-sach/thong-ke`).
 *
 * Không phụ thuộc Alpine.js; mọi thành phần đều hỗ trợ progressive enhancement,
 * bàn phím (Enter/Space), cảm ứng và trình đọc màn hình (ARIA).
 */

/**
 * Khởi tạo tương tác cho màn hình Báo cáo kinh doanh.
 *
 * Flow:
 * User Interaction (Đổi chi nhánh / Mở bộ chọn ngày tùy chọn / In báo cáo / Di chuột mốc biểu đồ SVG)
 * -> initCommercialReportsUi(root)
 * -> Submit biểu mẫu lọc / window.print() / hiển thị tooltip số liệu thực.
 */
export const initCommercialReportsUi = (root = document) => {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }

    // 1. Tự động gửi bộ lọc khi đổi chi nhánh
    root.querySelectorAll('[data-cr-auto-submit]').forEach((select) => {
        if (select.dataset.bsCrBound === '1') {
            return;
        }
        select.dataset.bsCrBound = '1';

        select.addEventListener('change', () => {
            const form = select.closest('form');
            if (form) {
                form.submit();
            }
        });
    });

    // 2. Bật / tắt bảng chọn khoảng ngày tùy chọn
    root.querySelectorAll('[data-cr-custom-toggle]').forEach((btn) => {
        if (btn.dataset.bsCrBound === '1') {
            return;
        }
        btn.dataset.bsCrBound = '1';

        const panelId = btn.getAttribute('aria-controls');
        const panel = panelId ? root.getElementById?.(panelId) || document.getElementById(panelId) : null;
        if (!panel) {
            return;
        }

        btn.addEventListener('click', () => {
            const isOpen = !panel.hidden;
            panel.hidden = isOpen;
            btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
            if (!isOpen) {
                const firstInput = panel.querySelector('input[type="date"]');
                if (firstInput) {
                    firstInput.focus();
                }
            }
        });
    });

    // 3. Nút In báo cáo thân thiện in ấn
    root.querySelectorAll('[data-cr-print-btn]').forEach((btn) => {
        if (btn.dataset.bsCrBound === '1') {
            return;
        }
        btn.dataset.bsCrBound = '1';

        btn.addEventListener('click', () => {
            window.print();
        });
    });

    // 4. Tooltip tương tác cho biểu đồ xu hướng SVG
    root.querySelectorAll('[data-cr-chart-stage]').forEach((stage) => {
        if (stage.dataset.bsCrBound === '1') {
            return;
        }
        stage.dataset.bsCrBound = '1';

        const tooltip = stage.querySelector('[data-cr-chart-tooltip]');
        if (!tooltip) {
            return;
        }

        const showTooltip = (pointEl) => {
            const title = pointEl.getAttribute('data-tooltip-title') || '';
            const primary = pointEl.getAttribute('data-tooltip-primary') || '';
            const secondary = pointEl.getAttribute('data-tooltip-secondary') || '';
            const extra = pointEl.getAttribute('data-tooltip-extra') || '';

            tooltip.textContent = '';

            if (title) {
                const titleEl = document.createElement('div');
                titleEl.style.fontWeight = '700';
                titleEl.textContent = title;
                tooltip.appendChild(titleEl);
            }
            if (primary) {
                const line1 = document.createElement('div');
                line1.textContent = primary;
                tooltip.appendChild(line1);
            }
            if (secondary) {
                const line2 = document.createElement('div');
                line2.textContent = secondary;
                tooltip.appendChild(line2);
            }
            if (extra) {
                const line3 = document.createElement('div');
                line3.style.opacity = '0.85';
                line3.textContent = extra;
                tooltip.appendChild(line3);
            }

            tooltip.hidden = false;
        };

        const hideTooltip = () => {
            tooltip.hidden = true;
        };

        stage.querySelectorAll('[data-cr-chart-point]').forEach((pointEl) => {
            pointEl.addEventListener('mouseenter', () => showTooltip(pointEl));
            pointEl.addEventListener('focus', () => showTooltip(pointEl));
            pointEl.addEventListener('click', () => showTooltip(pointEl));
            pointEl.addEventListener('mouseleave', hideTooltip);
            pointEl.addEventListener('blur', hideTooltip);
        });
    });
};

/**
 * Khởi tạo tương tác cho màn hình Thống kê danh mục (cây phân cấp đóng/mở + tìm kiếm tức thì).
 *
 * Flow:
 * User Interaction (Nhấn chevron / Enter / Space / Mở rộng tất cả / Thu gọn tất cả / Gõ tìm kiếm)
 * -> initCatalogStatisticsUi(root)
 * -> Cập nhật trạng thái `aria-expanded`, hiện/ẩn các dòng con và tự động mở đường dẫn tổ tiên khi khớp tìm kiếm.
 */
export const initCatalogStatisticsUi = (root = document) => {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }

    root.querySelectorAll('[data-cs-root]').forEach((container) => {
        if (container.dataset.bsCsBound === '1') {
            return;
        }
        container.dataset.bsCsBound = '1';

        const rows = Array.from(container.querySelectorAll('[data-cs-row]'));
        const toggleButtons = Array.from(container.querySelectorAll('[data-cs-toggle]'));
        const expandAllBtn = container.querySelector('[data-cs-expand-all]');
        const collapseAllBtn = container.querySelector('[data-cs-collapse-all]');
        const searchInput = container.querySelector('[data-cs-search-input]');
        const clearBtn = container.querySelector('[data-cs-search-clear]');
        const resultCountEl = container.querySelector('[data-cs-result-count]');
        const clientEmptyEl = container.querySelector('[data-cs-client-empty]');

        if (rows.length === 0) {
            return;
        }

        const initialCountText = resultCountEl ? resultCountEl.textContent : '';
        const expandedSet = new Set();

        // Khởi tạo trạng thái mở từ thuộc tính aria-expanded do máy chủ render
        toggleButtons.forEach((btn) => {
            if (btn.getAttribute('aria-expanded') === 'true') {
                const catId = btn.getAttribute('data-cs-toggle');
                if (catId) {
                    expandedSet.add(catId);
                }
            }
        });

        const getAncestors = (row) => {
            const raw = (row.getAttribute('data-ancestor-ids') || '').trim();
            return raw === '' ? [] : raw.split(',').filter(Boolean);
        };

        const syncTreeVisibility = () => {
            const query = searchInput ? searchInput.value.trim().toLowerCase() : '';

            if (clearBtn) {
                clearBtn.hidden = query === '';
            }

            if (query === '') {
                let visibleRoots = 0;
                rows.forEach((row) => {
                    const ancestors = getAncestors(row);
                    const allAncestorsExpanded = ancestors.every((ancId) => expandedSet.has(ancId));
                    row.hidden = ancestors.length > 0 && !allAncestorsExpanded;
                    if (ancestors.length === 0) {
                        visibleRoots++;
                    }
                });

                toggleButtons.forEach((btn) => {
                    const catId = btn.getAttribute('data-cs-toggle');
                    btn.setAttribute('aria-expanded', catId && expandedSet.has(catId) ? 'true' : 'false');
                });

                if (clientEmptyEl) {
                    clientEmptyEl.hidden = true;
                }
                if (resultCountEl && initialCountText) {
                    resultCountEl.textContent = initialCountText;
                }
                return;
            }

            // Chế độ lọc tìm kiếm trực tiếp: hiện các danh mục khớp VÀ toàn bộ đường dẫn tổ tiên của chúng
            const visibleIds = new Set();
            const matchedIds = new Set();

            rows.forEach((row) => {
                const haystack = row.getAttribute('data-search-text') || '';
                const catId = row.getAttribute('data-cat-id') || '';
                if (haystack.includes(query)) {
                    matchedIds.add(catId);
                    visibleIds.add(catId);
                    getAncestors(row).forEach((ancId) => visibleIds.add(ancId));
                }
            });

            rows.forEach((row) => {
                const catId = row.getAttribute('data-cat-id') || '';
                row.hidden = !visibleIds.has(catId);
            });

            toggleButtons.forEach((btn) => {
                const catId = btn.getAttribute('data-cs-toggle') || '';
                btn.setAttribute('aria-expanded', visibleIds.has(catId) ? 'true' : 'false');
            });

            if (clientEmptyEl) {
                clientEmptyEl.hidden = matchedIds.size > 0;
            }
            if (resultCountEl) {
                resultCountEl.textContent = `Khớp ${matchedIds.size} danh mục trên trang này`;
            }
        };

        const toggleNode = (catId) => {
            if (!catId) {
                return;
            }
            if (expandedSet.has(catId)) {
                expandedSet.delete(catId);
            } else {
                expandedSet.add(catId);
            }
            syncTreeVisibility();
        };

        toggleButtons.forEach((btn) => {
            const catId = btn.getAttribute('data-cs-toggle');
            btn.addEventListener('click', () => toggleNode(catId));
            btn.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    toggleNode(catId);
                }
            });
        });

        if (expandAllBtn) {
            expandAllBtn.addEventListener('click', () => {
                toggleButtons.forEach((btn) => {
                    const catId = btn.getAttribute('data-cs-toggle');
                    if (catId) {
                        expandedSet.add(catId);
                    }
                });
                syncTreeVisibility();
            });
        }

        if (collapseAllBtn) {
            collapseAllBtn.addEventListener('click', () => {
                expandedSet.clear();
                syncTreeVisibility();
            });
        }

        if (searchInput) {
            searchInput.addEventListener('input', syncTreeVisibility);
        }

        if (clearBtn && searchInput) {
            clearBtn.addEventListener('click', () => {
                searchInput.value = '';
                syncTreeVisibility();
                searchInput.focus();
            });
        }
    });
};
