/**
 * Tương tác Vanilla JS (Progressive Enhancement) cho Bảng điều khiển Kho trung tâm (`/quan-tri/kho-trung-tam`).
 *
 * Luồng tương tác:
 * - Chuyển tab vận hành (`[data-cw-tab]`) kèm đồng bộ tham số `?tab=` trên URL và hỗ trợ bàn phím (ArrowLeft/ArrowRight/Home/End).
 * - Chuyển khung thời gian biểu đồ biến động kho (`[data-cw-range-btn]`, 7 ngày / 30 ngày) không tải lại trang.
 * - Phân trang & lọc AJAX cục bộ cho từng bảng 7 dòng (`[data-cw-table-section]`): giữ nguyên vị trí cuộn trang và fallback điều hướng đầy đủ khi lỗi mạng.
 *
 * Lưu ý: KHÔNG dùng Alpine.js; mọi chức năng chạy thuần Vanilla JS.
 */

/**
 * Khởi tạo toàn bộ tương tác giao diện của màn hình Kho trung tâm.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export function initCentralWarehouseUi(root = document) {
    const page = root.querySelector('[data-central-warehouse-page]');
    if (!page || page.dataset.bsCwBound === '1') {
        return;
    }

    page.dataset.bsCwBound = '1';

    initOperationalTabs(page);
    initMovementRangeToggle(page);
    initPartialTableSwaps(page);
}

/**
 * Điều khiển hệ thống tab vận hành (Tồn kho, Hàng chờ nhập, Điều chuyển, Lô FIFO, Nhật ký, Hồ sơ kho).
 *
 * @param {HTMLElement} page
 * @returns {void}
 */
function initOperationalTabs(page) {
    const tablist = page.querySelector('[data-cw-tablist]');
    if (!tablist) {
        return;
    }

    const tabs = Array.from(tablist.querySelectorAll('[data-cw-tab]'));
    const panels = Array.from(page.querySelectorAll('[data-cw-tabpanel]'));
    if (tabs.length === 0 || panels.length === 0) {
        return;
    }

    const activateTab = (tabKey, updateUrl = true, focusTab = false) => {
        tabs.forEach((btn) => {
            const isSelected = btn.getAttribute('data-cw-tab') === tabKey;
            btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            btn.setAttribute('tabindex', isSelected ? '0' : '-1');
            btn.classList.toggle('is-active', isSelected);
            if (isSelected && focusTab) {
                btn.focus();
            }
        });

        panels.forEach((panel) => {
            const isMatch = panel.getAttribute('data-cw-tabpanel') === tabKey;
            if (isMatch) {
                panel.removeAttribute('hidden');
            } else {
                panel.setAttribute('hidden', 'hidden');
            }
        });

        if (updateUrl && window.history && typeof window.history.replaceState === 'function') {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', tabKey);
                window.history.replaceState({}, '', url.toString());
            } catch {
                // Bỏ qua nếu URL không phân tích được
            }
        }
    };

    tablist.addEventListener('click', (event) => {
        const btn = event.target?.closest?.('[data-cw-tab]');
        if (!btn) {
            return;
        }
        const tabKey = btn.getAttribute('data-cw-tab');
        if (tabKey) {
            activateTab(tabKey, true, false);
        }
    });

    tablist.addEventListener('keydown', (event) => {
        const currentBtn = event.target?.closest?.('[data-cw-tab]');
        if (!currentBtn) {
            return;
        }

        const currentIndex = tabs.indexOf(currentBtn);
        if (currentIndex === -1) {
            return;
        }

        let nextIndex = null;
        if (event.key === 'ArrowRight') {
            nextIndex = (currentIndex + 1) % tabs.length;
        } else if (event.key === 'ArrowLeft') {
            nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
        } else if (event.key === 'Home') {
            nextIndex = 0;
        } else if (event.key === 'End') {
            nextIndex = tabs.length - 1;
        }

        if (nextIndex !== null) {
            event.preventDefault();
            const nextKey = tabs[nextIndex].getAttribute('data-cw-tab');
            if (nextKey) {
                activateTab(nextKey, true, true);
            }
        }
    });
}

/**
 * Chuyển đổi khung thời gian 7 ngày / 30 ngày cho biểu đồ biến động kho.
 *
 * @param {HTMLElement} page
 * @returns {void}
 */
function initMovementRangeToggle(page) {
    const toggleWrap = page.querySelector('[data-cw-range-toggle]');
    if (!toggleWrap) {
        return;
    }

    const buttons = Array.from(toggleWrap.querySelectorAll('[data-cw-range-btn]'));
    const panels = Array.from(page.querySelectorAll('[data-cw-range-panel]'));
    if (buttons.length === 0 || panels.length === 0) {
        return;
    }

    toggleWrap.addEventListener('click', (event) => {
        const btn = event.target?.closest?.('[data-cw-range-btn]');
        if (!btn) {
            return;
        }

        event.preventDefault();
        const range = btn.getAttribute('data-cw-range-btn');
        if (!range) {
            return;
        }

        buttons.forEach((item) => {
            const isActive = item.getAttribute('data-cw-range-btn') === range;
            item.classList.toggle('is-active', isActive);
            item.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        panels.forEach((panel) => {
            const isMatch = panel.getAttribute('data-cw-range-panel') === range;
            if (isMatch) {
                panel.removeAttribute('hidden');
            } else {
                panel.setAttribute('hidden', 'hidden');
            }
        });

        if (window.history && typeof window.history.replaceState === 'function') {
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('range', range);
                window.history.replaceState({}, '', url.toString());
            } catch {
                // Bỏ qua lỗi URL
            }
        }
    });
}

/**
 * Tải cục bộ (AJAX swap) cho phân trang và bộ lọc của từng bảng 7 dòng trên Kho trung tâm.
 * Giữ nguyên vị trí cuộn trang, tự động fallback về điều hướng truyền thống nếu có lỗi.
 *
 * @param {HTMLElement} page
 * @returns {void}
 */
function initPartialTableSwaps(page) {
    const swapSection = async (section, targetUrl) => {
        const sectionName = section.getAttribute('data-cw-table-section');
        if (!sectionName || !targetUrl) {
            window.location.assign(targetUrl);
            return;
        }

        section.setAttribute('aria-busy', 'true');
        section.classList.add('is-loading');

        try {
            const response = await fetch(targetUrl, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'text/html',
                },
            });

            if (!response.ok) {
                window.location.assign(targetUrl);
                return;
            }

            const html = await response.text();
            const parsedDoc = new DOMParser().parseFromString(html, 'text/html');
            const freshSection = parsedDoc.querySelector(`[data-cw-table-section="${sectionName}"]`);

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
            section.classList.remove('is-loading');
        }
    };

    // Chặn click trên link phân trang và nút xóa lọc trong `[data-cw-table-section]`
    page.addEventListener('click', (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const link = event.target?.closest?.('[data-cw-table-section] .bs-ad-pagination-wrap a[href], [data-cw-table-section] a[data-cw-ajax-link][href]');
        if (!link) {
            return;
        }

        const section = link.closest('[data-cw-table-section]');
        const targetUrl = link.getAttribute('href');
        if (!section || !targetUrl) {
            return;
        }

        event.preventDefault();
        swapSection(section, targetUrl);
    });

    // Chặn submit form lọc GET trong `[data-cw-table-section]` để lọc tại chỗ không nhảy trang
    page.addEventListener('submit', (event) => {
        const form = event.target?.closest?.('[data-cw-table-section] form[data-cw-ajax-filter]');
        if (!form) {
            return;
        }

        const section = form.closest('[data-cw-table-section]');
        if (!section) {
            return;
        }

        event.preventDefault();
        const action = form.getAttribute('action') || window.location.pathname;
        const formData = new FormData(form);
        const params = new URLSearchParams();
        formData.forEach((value, key) => {
            if (typeof value === 'string' && value.trim() !== '') {
                params.append(key, value.trim());
            }
        });
        const queryString = params.toString();
        const targetUrl = queryString !== '' ? `${action}?${queryString}` : action;
        swapSection(section, targetUrl);
    });
}
