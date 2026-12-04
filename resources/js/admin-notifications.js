/**
 * Trung tâm Thông báo bền vững trên Header Quản trị (`layouts/admin.blade.php`).
 *
 * Luồng tương tác:
 * User Click Chuông / Polling 30 giây (tạm dừng khi tab ẩn) / Chuyển bộ lọc Tất cả|Chưa đọc
 * -> GET /quan-tri/thong-bao/tom-tat (`admin.notifications.summary`)
 * -> Render danh sách bằng DOM API an toàn (KHÔNG dùng `innerHTML`)
 * -> Click mục thông báo -> POST /quan-tri/thong-bao/{id}/da-doc -> Điều hướng tới bản ghi được phân quyền.
 */

const POLL_INTERVAL_MS = 30000;
const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * Tạo biểu tượng SVG tĩnh an toàn theo loại thông báo.
 *
 * @param {string} iconType
 * @returns {SVGSVGElement}
 */
const createNotificationIcon = (iconType) => {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');

    const appendPath = (tag, attrs) => {
        const el = document.createElementNS(SVG_NS, tag);
        Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, v));
        svg.appendChild(el);
    };

    switch (iconType) {
        case 'cancel':
            appendPath('circle', { cx: '12', cy: '12', r: '10' });
            appendPath('line', { x1: '15', y1: '9', x2: '9', y2: '15' });
            appendPath('line', { x1: '9', y1: '9', x2: '15', y2: '15' });
            break;
        case 'procurement':
            appendPath('path', { d: 'M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z' });
            appendPath('polyline', { points: '3.27 6.96 12 12.01 20.73 6.96' });
            break;
        case 'transfer':
            appendPath('polyline', { points: '17 1 21 5 17 9' });
            appendPath('path', { d: 'M3 11V9a4 4 0 0 1 4-4h14' });
            appendPath('polyline', { points: '7 23 3 19 7 15' });
            appendPath('path', { d: 'M21 13v2a4 4 0 0 1-4 4H3' });
            break;
        case 'shipment':
            appendPath('rect', { x: '1', y: '3', width: '15', height: '13' });
            appendPath('polygon', { points: '16 8 20 8 23 11 23 16 16 16 16 8' });
            appendPath('circle', { cx: '5.5', cy: '18.5', r: '2.5' });
            appendPath('circle', { cx: '18.5', cy: '18.5', r: '2.5' });
            break;
        case 'payment':
            appendPath('rect', { x: '2', y: '5', width: '20', height: '14', rx: '2' });
            appendPath('line', { x1: '2', y1: '10', x2: '22', y2: '10' });
            break;
        case 'stock':
            appendPath('path', { d: 'M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z' });
            appendPath('line', { x1: '12', y1: '9', x2: '12', y2: '13' });
            appendPath('line', { x1: '12', y1: '17', x2: '12.01', y2: '17' });
            break;
        case 'staff':
            appendPath('path', { d: 'M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2' });
            appendPath('circle', { cx: '8.5', cy: '7', r: '4' });
            break;
        default:
            appendPath('path', { d: 'M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z' });
            appendPath('line', { x1: '3', y1: '6', x2: '21', y2: '6' });
            break;
    }

    return svg;
};

/**
 * Khởi tạo chuông thông báo Quản trị trên header.
 *
 * @param {Document|HTMLElement} root
 * @returns {void}
 */
export const initAdminNotifications = (root = document) => {
    if (!root || typeof root.querySelector !== 'function') {
        return;
    }

    const container = root.querySelector('[data-admin-notifications]');
    if (!container || container.dataset.bsNotifBound === '1') {
        return;
    }
    container.dataset.bsNotifBound = '1';

    const trigger = container.querySelector('[data-notif-trigger]');
    const badge = container.querySelector('[data-notif-badge]');
    const dropdown = container.querySelector('[data-notif-dropdown]');
    const listEl = container.querySelector('[data-notif-list]');
    const markAllBtn = container.querySelector('[data-notif-mark-all]');
    const filterButtons = Array.from(container.querySelectorAll('[data-notif-filter]'));

    const summaryUrl = container.getAttribute('data-summary-url') || '';
    const readAllUrl = container.getAttribute('data-read-all-url') || '';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    if (!trigger || !dropdown || !listEl || !summaryUrl) {
        return;
    }

    let isOpen = false;
    let activeFilter = 'all';
    let isFetching = false;
    let pollTimerId = null;

    const updateBadge = (unreadCount) => {
        const count = Math.max(0, Number(unreadCount) || 0);
        if (badge) {
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.hidden = count === 0;
        }
        if (markAllBtn) {
            markAllBtn.disabled = count === 0;
        }
        trigger.setAttribute(
            'aria-label',
            count > 0 ? `Thông báo (${count} chưa đọc)` : 'Thông báo'
        );
    };

    const renderEmpty = (message) => {
        listEl.textContent = '';
        const empty = document.createElement('div');
        empty.className = 'bs-nt-empty';
        empty.textContent = message;
        listEl.appendChild(empty);
    };

    const markSingleAndNavigate = async (item) => {
        if (!item || !item.read_endpoint) {
            if (item?.url) {
                window.location.assign(item.url);
            }
            return;
        }

        try {
            await fetch(item.read_endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });
        } catch {
            // Vẫn điều hướng ngay cả khi mạng chậm
        }

        window.location.assign(item.url || '/quan-tri/thong-bao');
    };

    const renderItems = (payload) => {
        updateBadge(payload.unread_count);
        listEl.textContent = '';

        if (payload.table_ready === false) {
            renderEmpty('Bảng thông báo chưa được áp dụng trên CSDL hiện tại.');
            return;
        }

        const items = Array.isArray(payload.items) ? payload.items : [];
        if (items.length === 0) {
            renderEmpty(
                activeFilter === 'unread'
                    ? 'Không có thông báo chưa đọc.'
                    : 'Chưa có thông báo vận hành nào.'
            );
            return;
        }

        items.forEach((item) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `bs-nt-item-btn ${item.is_read ? 'is-read' : 'is-unread'}`;
            btn.setAttribute('role', 'menuitem');

            const iconWrap = document.createElement('span');
            iconWrap.className = `bs-nt-item-icon bs-nt-icon-${item.icon || 'order'}`;
            iconWrap.appendChild(createNotificationIcon(item.icon || 'order'));

            const content = document.createElement('span');
            content.className = 'bs-nt-item-content';

            const head = document.createElement('span');
            head.className = 'bs-nt-item-head';

            const title = document.createElement('span');
            title.className = 'bs-nt-item-title';
            title.textContent = item.title || 'Thông báo';
            head.appendChild(title);

            if (!item.is_read) {
                const dot = document.createElement('span');
                dot.className = 'bs-nt-unread-dot';
                dot.setAttribute('aria-label', 'Chưa đọc');
                head.appendChild(dot);
            }

            const desc = document.createElement('span');
            desc.className = 'bs-nt-item-desc';
            desc.textContent = item.description || '';

            const meta = document.createElement('span');
            meta.className = 'bs-nt-item-meta';
            meta.textContent = item.time_formatted || item.time_relative || '';

            if (item.reference_code) {
                const sep = document.createElement('span');
                sep.setAttribute('aria-hidden', 'true');
                sep.textContent = ' · ';
                meta.appendChild(sep);

                const chip = document.createElement('span');
                chip.className = 'bs-nt-ref-chip';
                chip.textContent = item.reference_code;
                meta.appendChild(chip);
            }

            content.appendChild(head);
            content.appendChild(desc);
            content.appendChild(meta);

            btn.appendChild(iconWrap);
            btn.appendChild(content);

            btn.addEventListener('click', () => {
                markSingleAndNavigate(item);
            });

            listEl.appendChild(btn);
        });
    };

    const fetchSummary = async ({ showLoading = false } = {}) => {
        if (isFetching) {
            return;
        }

        isFetching = true;
        if (showLoading && listEl.childElementCount === 0) {
            renderEmpty('Đang tải thông báo...');
        }

        try {
            const url = `${summaryUrl}?filter=${encodeURIComponent(activeFilter)}`;
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) {
                if (isOpen) {
                    renderEmpty('Không thể tải thông báo lúc này.');
                }
                return;
            }

            const payload = await response.json();
            renderItems(payload);
        } catch {
            if (isOpen) {
                renderEmpty('Không thể kết nối máy chủ để tải thông báo.');
            }
        } finally {
            isFetching = false;
        }
    };

    const setOpen = (nextOpen, { restoreFocus = false } = {}) => {
        isOpen = Boolean(nextOpen);
        dropdown.hidden = !isOpen;
        trigger.setAttribute('aria-expanded', isOpen ? 'true' : 'false');

        if (isOpen) {
            fetchSummary({ showLoading: true });
        } else if (restoreFocus && typeof trigger.focus === 'function') {
            trigger.focus();
        }
    };

    const startPolling = () => {
        if (pollTimerId !== null) {
            return;
        }
        pollTimerId = window.setInterval(() => {
            if (!document.hidden) {
                fetchSummary({ showLoading: false });
            }
        }, POLL_INTERVAL_MS);
    };

    const stopPolling = () => {
        if (pollTimerId !== null) {
            window.clearInterval(pollTimerId);
            pollTimerId = null;
        }
    };

    trigger.addEventListener('click', (event) => {
        event.stopPropagation();
        setOpen(!isOpen);
    });

    filterButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            const nextFilter = btn.getAttribute('data-notif-filter') === 'unread' ? 'unread' : 'all';
            if (nextFilter === activeFilter) {
                return;
            }
            activeFilter = nextFilter;
            filterButtons.forEach((b) => {
                const isSelected = b.getAttribute('data-notif-filter') === activeFilter;
                b.classList.toggle('is-active', isSelected);
                b.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            });
            fetchSummary({ showLoading: true });
        });
    });

    if (markAllBtn && readAllUrl) {
        markAllBtn.addEventListener('click', async () => {
            if (markAllBtn.disabled) {
                return;
            }
            markAllBtn.disabled = true;
            try {
                const response = await fetch(readAllUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                });
                if (response.ok) {
                    updateBadge(0);
                    await fetchSummary({ showLoading: false });
                }
            } catch {
                // Giữ trạng thái hiện tại nếu lỗi mạng
            }
        });
    }

    document.addEventListener('click', (event) => {
        if (isOpen && !container.contains(event.target)) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (!isOpen) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            setOpen(false, { restoreFocus: true });
            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const items = Array.from(listEl.querySelectorAll('.bs-nt-item-btn'));
            if (items.length === 0) {
                return;
            }
            event.preventDefault();
            const currentIndex = items.indexOf(document.activeElement);
            const nextIndex = event.key === 'ArrowDown'
                ? (currentIndex + 1) % items.length
                : (currentIndex <= 0 ? items.length - 1 : currentIndex - 1);
            items[nextIndex].focus();
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stopPolling();
        } else {
            fetchSummary({ showLoading: false });
            startPolling();
        }
    });

    // Đồng bộ lần đầu và bắt đầu polling nhẹ mỗi 30 giây khi tab đang mở
    if (!document.hidden) {
        fetchSummary({ showLoading: false });
        startPolling();
    }
};
