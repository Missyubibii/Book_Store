/**
 * Hộp thoại Tìm kiếm Toàn cục Quản trị (Admin Global Search Command Palette).
 *
 * Luồng tương tác (Pure Vanilla JS — không phụ thuộc Alpine.js):
 * Người dùng nhấn nút `[data-global-search-trigger]` hoặc phím tắt `Ctrl+K` / `Cmd+K`
 * -> Mở dialog `[data-global-search-modal]`, khóa focus và tự động tải điều hướng nhanh
 * -> Gõ từ khóa -> Debounce 300ms + AbortController hủy yêu cầu cũ + bộ đếm tuần tự
 * -> Gọi `GET /quan-tri/tim-kiem/goi-y?q=...` -> Dựng DOM an toàn (textContent + <mark>, không dùng innerHTML)
 * -> Điều hướng bàn phím `ArrowDown` / `ArrowUp` / `Enter` / `Escape`.
 */

const VIETNAMESE_CHAR_MAP = {
    'à': 'a', 'á': 'a', 'ả': 'a', 'ã': 'a', 'ạ': 'a',
    'ă': 'a', 'ằ': 'a', 'ắ': 'a', 'ẳ': 'a', 'ẵ': 'a', 'ặ': 'a',
    'â': 'a', 'ầ': 'a', 'ấ': 'a', 'ẩ': 'a', 'ẫ': 'a', 'ậ': 'a',
    'è': 'e', 'é': 'e', 'ẻ': 'e', 'ẽ': 'e', 'ẹ': 'e',
    'ê': 'e', 'ề': 'e', 'ế': 'e', 'ể': 'e', 'ễ': 'e', 'ệ': 'e',
    'ì': 'i', 'í': 'i', 'ỉ': 'i', 'ĩ': 'i', 'ị': 'i',
    'ò': 'o', 'ó': 'o', 'ỏ': 'o', 'õ': 'o', 'ọ': 'o',
    'ô': 'o', 'ồ': 'o', 'ố': 'o', 'ổ': 'o', 'ỗ': 'o', 'ộ': 'o',
    'ơ': 'o', 'ờ': 'o', 'ớ': 'o', 'ở': 'o', 'ỡ': 'o', 'ợ': 'o',
    'ù': 'u', 'ú': 'u', 'ủ': 'u', 'ũ': 'u', 'ụ': 'u',
    'ư': 'u', 'ừ': 'u', 'ứ': 'u', 'ử': 'u', 'ữ': 'u', 'ự': 'u',
    'ỳ': 'y', 'ý': 'y', 'ỷ': 'y', 'ỹ': 'y', 'ỵ': 'y',
    'đ': 'd',
};

/**
 * Bỏ dấu tiếng Việt từng ký tự theo ánh xạ 1-1 để tô sáng chính xác.
 *
 * @param {string} ch
 * @returns {string}
 */
function foldChar(ch) {
    const lower = ch.toLowerCase();
    return VIETNAMESE_CHAR_MAP[lower] || lower;
}

/**
 * Chuẩn hóa chuỗi tìm kiếm về tiếng Việt không dấu, chữ thường.
 *
 * @param {string} text
 * @returns {string}
 */
function foldVietnamese(text) {
    return Array.from(String(text || '')).map(foldChar).join('').replace(/\s+/g, ' ').trim();
}

/**
 * Gắn văn bản có tô sáng từ khóa vào phần tử đích bằng DOM TextNode + `<mark>`.
 * Tuyệt đối KHÔNG dùng `innerHTML` để ngăn chặn XSS.
 *
 * @param {HTMLElement} target
 * @param {string} text
 * @param {string} query
 */
function appendHighlightedText(target, text, query) {
    const raw = String(text || '');
    const foldedQuery = foldVietnamese(query);

    if (!raw || foldedQuery.length < 2) {
        target.appendChild(document.createTextNode(raw));
        return;
    }

    const chars = Array.from(raw);
    const foldedText = chars.map(foldChar).join('');
    const queryLen = foldedQuery.length;

    let cursor = 0;
    let searchFrom = 0;

    while (searchFrom < chars.length) {
        const pos = foldedText.indexOf(foldedQuery, searchFrom);
        if (pos === -1) {
            break;
        }

        if (pos > cursor) {
            target.appendChild(document.createTextNode(chars.slice(cursor, pos).join('')));
        }

        const mark = document.createElement('mark');
        mark.className = 'bs-gs-mark';
        mark.textContent = chars.slice(pos, pos + queryLen).join('');
        target.appendChild(mark);

        cursor = pos + queryLen;
        searchFrom = cursor;
    }

    if (cursor < chars.length) {
        target.appendChild(document.createTextNode(chars.slice(cursor).join('')));
    }
}

/**
 * Tạo khối trạng thái (đang tải, rỗng, lỗi) an toàn bằng DOM API.
 *
 * @param {string} title
 * @param {string} description
 * @param {boolean} isError
 * @returns {HTMLDivElement}
 */
function createStateBlock(title, description, isError = false) {
    const box = document.createElement('div');
    box.className = isError ? 'bs-gs-state is-error' : 'bs-gs-state';
    box.setAttribute('role', 'status');

    const heading = document.createElement('p');
    heading.className = 'bs-gs-state-title';
    heading.textContent = title;
    box.appendChild(heading);

    if (description) {
        const desc = document.createElement('p');
        desc.className = 'bs-gs-state-desc';
        desc.textContent = description;
        box.appendChild(desc);
    }

    return box;
}

/**
 * Khởi tạo mô-đun Tìm kiếm Toàn cục Quản trị trong phạm vi `root`.
 *
 * @param {Document|HTMLElement} root
 */
export function initAdminGlobalSearch(root = document) {
    const scope = root && typeof root.querySelector === 'function' ? root : document;
    const modal = scope.querySelector('[data-global-search-modal]');

    if (!modal || modal.dataset.gsBound === '1') {
        return;
    }
    modal.dataset.gsBound = '1';

    const panel = modal.querySelector('[data-global-search-panel]');
    const backdrop = modal.querySelector('[data-global-search-backdrop]');
    const input = modal.querySelector('[data-global-search-input]');
    const closeBtn = modal.querySelector('[data-global-search-close]');
    const body = modal.querySelector('[data-global-search-body]');
    const statusLive = modal.querySelector('[data-global-search-status]');
    const allLink = modal.querySelector('[data-global-search-all-link]');
    const triggers = Array.from(scope.querySelectorAll('[data-global-search-trigger]'));

    if (!panel || !input || !body) {
        return;
    }

    const suggestUrl = modal.dataset.suggestUrl || '/quan-tri/tim-kiem/goi-y';
    const resultsBaseUrl = modal.dataset.resultsUrl || '/quan-tri/tim-kiem';

    let isOpen = false;
    let previouslyFocused = null;
    let debounceTimer = null;
    let activeAbortController = null;
    let requestSeq = 0;
    let activeIndex = -1;
    let resultLinks = [];
    let currentAllResultsUrl = resultsBaseUrl;

    const getFocusableElements = () => {
        return Array.from(
            panel.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])',
            ),
        ).filter((el) => !el.hasAttribute('hidden') && el.offsetParent !== null);
    };

    const setActiveIndex = (nextIndex) => {
        if (resultLinks.length === 0) {
            activeIndex = -1;
            return;
        }

        if (nextIndex < 0) {
            activeIndex = resultLinks.length - 1;
        } else if (nextIndex >= resultLinks.length) {
            activeIndex = 0;
        } else {
            activeIndex = nextIndex;
        }

        resultLinks.forEach((link, idx) => {
            const isSelected = idx === activeIndex;
            link.classList.toggle('is-active', isSelected);
            link.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            if (isSelected) {
                link.scrollIntoView({ block: 'nearest' });
            }
        });
    };

    const updateAllResultsLink = (url, query) => {
        currentAllResultsUrl = url || resultsBaseUrl;
        if (!allLink) {
            return;
        }
        allLink.setAttribute('href', currentAllResultsUrl);
        allLink.textContent = query && query.length >= 2
            ? 'Xem tất cả kết quả'
            : 'Mở trang tìm kiếm đầy đủ';
    };

    const renderPayload = (payload) => {
        body.replaceChildren();
        resultLinks = [];
        activeIndex = -1;

        const query = typeof payload?.query === 'string' ? payload.query : '';
        const groups = Array.isArray(payload?.groups) ? payload.groups : [];
        const totalMatches = Number(payload?.total_matches || 0);

        updateAllResultsLink(payload?.all_results_url || resultsBaseUrl, query);

        if (groups.length === 0) {
            const emptyTitle = query.length >= 2
                ? `Không tìm thấy kết quả cho “${query}”`
                : 'Chưa có trang điều hướng nhanh khả dụng';
            const emptyDesc = query.length >= 2
                ? 'Thử nhập từ khóa ngắn hơn như mã đơn hàng, SKU, ISBN hoặc tên sách không dấu.'
                : 'Hãy nhập tối thiểu 2 ký tự để bắt đầu tìm kiếm.';
            body.appendChild(createStateBlock(emptyTitle, emptyDesc, false));
            if (statusLive) {
                statusLive.textContent = emptyTitle;
            }
            return;
        }

        groups.forEach((group) => {
            const items = Array.isArray(group?.items) ? group.items : [];
            if (items.length === 0) {
                return;
            }

            const section = document.createElement('section');
            section.className = 'bs-gs-group';

            const header = document.createElement('div');
            header.className = 'bs-gs-group-header';

            const labelSpan = document.createElement('span');
            labelSpan.textContent = String(group.label || '');
            header.appendChild(labelSpan);

            const countSpan = document.createElement('span');
            countSpan.className = 'bs-gs-group-count';
            countSpan.textContent = `${Number(group.total || items.length)}`;
            header.appendChild(countSpan);

            section.appendChild(header);

            const list = document.createElement('ul');
            list.className = 'bs-gs-group-list';
            list.setAttribute('role', 'listbox');

            items.forEach((item) => {
                const li = document.createElement('li');
                li.setAttribute('role', 'presentation');

                const link = document.createElement('a');
                link.className = 'bs-gs-item';
                link.setAttribute('href', String(item.url || '#'));
                link.setAttribute('role', 'option');
                link.setAttribute('aria-selected', 'false');

                const main = document.createElement('div');
                main.className = 'bs-gs-item-main';

                const titleRow = document.createElement('div');
                titleRow.className = 'bs-gs-item-title-row';

                if (item.badge) {
                    const badge = document.createElement('span');
                    badge.className = 'bs-gs-badge';
                    badge.textContent = String(item.badge);
                    titleRow.appendChild(badge);
                }

                const titleEl = document.createElement('span');
                titleEl.className = 'bs-gs-item-title';
                appendHighlightedText(titleEl, String(item.title || ''), query);
                titleRow.appendChild(titleEl);

                main.appendChild(titleRow);

                if (item.subtitle) {
                    const subtitleEl = document.createElement('p');
                    subtitleEl.className = 'bs-gs-item-subtitle';
                    appendHighlightedText(subtitleEl, String(item.subtitle), query);
                    main.appendChild(subtitleEl);
                }

                link.appendChild(main);

                if (item.meta) {
                    const metaEl = document.createElement('span');
                    metaEl.className = 'bs-gs-item-meta';
                    metaEl.textContent = String(item.meta);
                    link.appendChild(metaEl);
                }

                const itemIdx = resultLinks.length;
                link.addEventListener('mouseenter', () => setActiveIndex(itemIdx));

                resultLinks.push(link);
                li.appendChild(link);
                list.appendChild(li);
            });

            section.appendChild(list);
            body.appendChild(section);
        });

        if (statusLive) {
            statusLive.textContent = payload?.mode === 'quick_nav'
                ? `Hiển thị ${resultLinks.length} trang điều hướng nhanh.`
                : `Tìm thấy ${totalMatches} kết quả phù hợp.`;
        }
    };

    const fetchSuggestions = async (rawQuery) => {
        if (activeAbortController) {
            activeAbortController.abort();
        }

        const seq = ++requestSeq;
        const controller = new AbortController();
        activeAbortController = controller;

        const trimmed = String(rawQuery || '').trim();
        body.replaceChildren(createStateBlock('Đang tìm kiếm...', 'Vui lòng chờ trong giây lát.', false));

        try {
            const url = new URL(suggestUrl, window.location.origin);
            if (trimmed !== '') {
                url.searchParams.set('q', trimmed);
            }

            const response = await fetch(url.toString(), {
                method: 'GET',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (seq !== requestSeq) {
                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const payload = await response.json();
            if (seq !== requestSeq) {
                return;
            }

            renderPayload(payload);
        } catch (err) {
            if (err && err.name === 'AbortError') {
                return;
            }
            if (seq !== requestSeq) {
                return;
            }

            body.replaceChildren(
                createStateBlock(
                    'Không thể tải gợi ý tìm kiếm',
                    'Đã xảy ra sự cố kết nối hoặc phiên làm việc đã hết hạn. Vui lòng thử lại.',
                    true,
                ),
            );
            if (statusLive) {
                statusLive.textContent = 'Không thể tải gợi ý tìm kiếm.';
            }
        }
    };

    const openModal = () => {
        if (isOpen) {
            return;
        }
        isOpen = true;
        previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        modal.removeAttribute('hidden');
        document.body.style.overflow = 'hidden';

        window.requestAnimationFrame(() => {
            input.focus();
            input.select();
        });

        fetchSuggestions(input.value);
    };

    const closeModal = () => {
        if (!isOpen) {
            return;
        }
        isOpen = false;
        if (debounceTimer) {
            window.clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (activeAbortController) {
            activeAbortController.abort();
            activeAbortController = null;
        }

        modal.setAttribute('hidden', '');
        document.body.style.overflow = '';

        if (previouslyFocused && typeof previouslyFocused.focus === 'function') {
            previouslyFocused.focus();
        }
        previouslyFocused = null;
    };

    triggers.forEach((trigger) => {
        trigger.addEventListener('click', (event) => {
            event.preventDefault();
            openModal();
        });
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', () => closeModal());
    }

    if (backdrop) {
        backdrop.addEventListener('click', () => closeModal());
    }

    input.addEventListener('input', () => {
        if (debounceTimer) {
            window.clearTimeout(debounceTimer);
        }
        const value = input.value;
        debounceTimer = window.setTimeout(() => {
            fetchSuggestions(value);
        }, 300);
    });

    // Điều hướng bàn phím và khóa tiêu điểm (Focus Trap) bên trong hộp thoại
    modal.addEventListener('keydown', (event) => {
        if (!isOpen) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal();
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActiveIndex(activeIndex + 1);
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex(activeIndex - 1);
            return;
        }

        if (event.key === 'Enter' && document.activeElement === input) {
            event.preventDefault();
            if (activeIndex >= 0 && resultLinks[activeIndex]) {
                window.location.assign(resultLinks[activeIndex].href);
            } else if (input.value.trim().length >= 2) {
                window.location.assign(currentAllResultsUrl);
            }
            return;
        }

        if (event.key === 'Tab') {
            const focusables = getFocusableElements();
            if (focusables.length === 0) {
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    // Phím tắt toàn cục Ctrl+K / Cmd+K
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            if (isOpen) {
                closeModal();
            } else {
                openModal();
            }
        }
    });
}
