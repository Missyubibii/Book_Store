/**
 * Luồng Tương tác Hiệu sách Công khai (Public Storefront Interactions — Module 3)
 *
 * Flow 1 (Popover Giỏ hàng, Tài khoản & Menu di động):
 *   User Interaction (Click nút Giỏ hàng / Tài khoản / Menu hoặc phím Escape / Click ngoài)
 *   -> Alpine Component `storefrontShell` (hoặc Progressive Handler `initStorefrontUi`)
 *   -> Client-side State Change: Cập nhật `activePanel`, `aria-expanded` và lớp `.bs-hidden`.
 *
 * Flow 2 (Thư viện ảnh trang Chi tiết sách & Xác nhận làm trống giỏ hàng — Vanilla JS):
 *   User Interaction (Click ảnh thu nhỏ `[data-sf-thumb-url]` trong `[data-sf-gallery]`)
 *   -> Cập nhật `src`/`alt` của `[data-sf-main-cover]` và trạng thái `aria-pressed`.
 */

const VALID_CATEGORIES = ['all', 'print', 'ebook'];

function buildSearchMessage(keyword) {
    const cleaned = String(keyword ?? '').trim();

    if (cleaned === '') {
        return 'Vui lòng nhập tên sách hoặc tác giả để tra cứu khi danh mục sản phẩm được mở bán.';
    }

    return `Chưa có kết quả cho từ khóa "${cleaned}" vì danh mục ấn phẩm đang được chuẩn bị và chưa mở bán đầu sách.`;
}

/**
 * Đăng ký thành phần dữ liệu Alpine.js cho giao diện hiệu sách trước khi Alpine khởi chạy.
 *
 * @param {object} Alpine Thực thể Alpine toàn cục
 */
export function registerStorefrontAlpine(Alpine) {
    if (!Alpine || typeof Alpine.data !== 'function' || Alpine.__bsStorefrontRegistered) {
        return;
    }

    Alpine.__bsStorefrontRegistered = true;

    Alpine.data('storefrontShell', () => ({
        activePanel: null,
        selectedCategory: 'all',
        searchSubmitted: false,
        searchMessage: '',

        init() {
            const form = this.$el?.querySelector('[data-storefront-search]');
            const initial = String(form?.dataset.initialQuery ?? '').trim();

            if (initial !== '') {
                this.searchSubmitted = true;
                this.searchMessage = buildSearchMessage(initial);
            }
        },

        togglePanel(name) {
            this.activePanel = this.activePanel === name ? null : name;
        },

        closePanels() {
            this.activePanel = null;
        },

        selectCategory(category) {
            this.selectedCategory = VALID_CATEGORIES.includes(category) ? category : 'all';
        },

        submitSearch(event) {
            const form = event?.target;
            const input = form?.querySelector('input[name="tu-khoa"]');
            this.searchMessage = buildSearchMessage(input?.value ?? '');
            this.searchSubmitted = true;
        },
    }));
}

/**
 * Khởi tạo tương tác cho hiệu sách công khai (Progressive Enhancement — thuần Vanilla JS).
 *
 * @param {Document|HTMLElement} root Gốc DOM cần gắn sự kiện
 */
export function initStorefrontUi(root = document) {
    if (!root || typeof root.querySelector !== 'function') {
        return;
    }

    const shell = root.querySelector('[data-storefront-root]');
    if (!shell || shell.dataset.bsStorefrontBound === 'true') {
        return;
    }
    shell.dataset.bsStorefrontBound = 'true';

    let activePanel = null;

    const syncPanels = () => {
        if (window.Alpine) {
            return;
        }

        const toggles = shell.querySelectorAll('[data-panel-toggle]');
        const panels = shell.querySelectorAll('[data-panel-content]');

        toggles.forEach((btn) => {
            const name = btn.getAttribute('data-panel-toggle');
            btn.setAttribute('aria-expanded', activePanel === name ? 'true' : 'false');
        });

        panels.forEach((panel) => {
            const name = panel.getAttribute('data-panel-content');
            panel.classList.toggle('bs-hidden', activePanel !== name);
        });
    };

    shell.querySelectorAll('[data-panel-toggle]').forEach((button) => {
        button.addEventListener('click', (event) => {
            if (window.Alpine) {
                return;
            }
            event.stopPropagation();
            const target = button.getAttribute('data-panel-toggle');
            activePanel = activePanel === target ? null : target;
            syncPanels();
        });
    });

    shell.querySelectorAll('[data-panel-close]').forEach((button) => {
        button.addEventListener('click', () => {
            if (window.Alpine) {
                return;
            }
            activePanel = null;
            syncPanels();
        });
    });

    document.addEventListener('click', (event) => {
        if (window.Alpine || activePanel === null) {
            return;
        }

        const clickedInsidePopover = event.target instanceof Element
            && (event.target.closest('[data-popover-container]') || event.target.closest('[data-panel-content]'));

        if (!clickedInsidePopover) {
            activePanel = null;
            syncPanels();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (!window.Alpine && event.key === 'Escape' && activePanel !== null) {
            activePanel = null;
            syncPanels();
        }
    });

    // Chuyển tab xem trước danh mục trên trang chủ
    const categoryContainer = shell.querySelector('[data-category-preview]');
    if (categoryContainer) {
        const tabs = categoryContainer.querySelectorAll('[data-category-tab]');
        const panels = categoryContainer.querySelectorAll('[data-category-panel]');

        tabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                if (window.Alpine) {
                    return;
                }

                const selected = tab.getAttribute('data-category-tab');
                const target = VALID_CATEGORIES.includes(selected) ? selected : 'all';

                tabs.forEach((item) => {
                    const isActive = item.getAttribute('data-category-tab') === target;
                    item.classList.toggle('is-active', isActive);
                    item.setAttribute('aria-selected', isActive ? 'true' : 'false');
                });

                panels.forEach((panel) => {
                    const match = panel.getAttribute('data-category-panel') === target;
                    panel.classList.toggle('bs-hidden', !match);
                });
            });
        });
    }

    // Hỗ trợ kiểm tra từ khóa rỗng trước khi gửi form tìm kiếm trang chủ
    const searchForm = shell.querySelector('[data-storefront-search]');
    const feedbackBox = shell.querySelector('[data-search-feedback]');
    const feedbackText = shell.querySelector('[data-search-message]');

    if (searchForm && feedbackBox && feedbackText) {
        searchForm.addEventListener('submit', (event) => {
            const input = searchForm.querySelector('input[name="tu-khoa"]');
            const cleaned = String(input ? input.value : '').trim();
            if (cleaned === '') {
                event.preventDefault();
                feedbackText.textContent = 'Vui lòng nhập tên sách, tác giả hoặc mã ISBN cần tra cứu.';
                feedbackBox.classList.remove('bs-hidden');
            }
        });
    }

    // Thư viện ảnh tương tác trên trang Chi tiết Sách (`[data-sf-gallery]`) & Lightbox (`[data-sf-lightbox]`)
    const lightbox = shell.querySelector('[data-sf-lightbox]');
    let openLightboxAt = null;

    if (lightbox) {
        let galleryItems = [];
        try {
            galleryItems = JSON.parse(lightbox.getAttribute('data-gallery-items') || '[]');
        } catch {
            galleryItems = [];
        }

        const lbImg = lightbox.querySelector('[data-sf-lightbox-img]');
        const lbCounter = lightbox.querySelector('[data-sf-lightbox-counter]');
        const lbPrev = lightbox.querySelector('[data-sf-lightbox-prev]');
        const lbNext = lightbox.querySelector('[data-sf-lightbox-next]');
        const lbThumbs = lightbox.querySelectorAll('[data-sf-lightbox-thumb]');
        const lbCloses = lightbox.querySelectorAll('[data-sf-lightbox-close]');
        let currentIndex = 0;
        let lastTriggerEl = null;

        const renderLightboxSlide = (index) => {
            if (!Array.isArray(galleryItems) || galleryItems.length === 0) {
                return;
            }
            const total = galleryItems.length;
            currentIndex = ((index % total) + total) % total;
            const item = galleryItems[currentIndex];
            if (lbImg && item) {
                lbImg.src = item.url;
                lbImg.alt = item.alt || '';
            }
            if (lbCounter) {
                lbCounter.textContent = `${currentIndex + 1} / ${total}`;
            }
            lbThumbs.forEach((thumbBtn) => {
                const idx = Number.parseInt(thumbBtn.getAttribute('data-sf-lightbox-thumb') || '0', 10);
                thumbBtn.setAttribute('aria-pressed', idx === currentIndex ? 'true' : 'false');
            });
        };

        const closeLightbox = () => {
            if (lightbox.classList.contains('bs-hidden')) {
                return;
            }
            lightbox.classList.add('bs-hidden');
            lightbox.setAttribute('aria-hidden', 'true');
            document.body.style.removeProperty('overflow');
            if (lastTriggerEl && typeof lastTriggerEl.focus === 'function') {
                lastTriggerEl.focus();
            }
        };

        openLightboxAt = (index, triggerEl = null) => {
            if (!Array.isArray(galleryItems) || galleryItems.length === 0) {
                return;
            }
            lastTriggerEl = triggerEl;
            renderLightboxSlide(index);
            lightbox.classList.remove('bs-hidden');
            lightbox.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            const closeBtn = lightbox.querySelector('button[data-sf-lightbox-close]');
            if (closeBtn && typeof closeBtn.focus === 'function') {
                closeBtn.focus();
            }
        };

        if (lbPrev) {
            lbPrev.addEventListener('click', () => renderLightboxSlide(currentIndex - 1));
        }
        if (lbNext) {
            lbNext.addEventListener('click', () => renderLightboxSlide(currentIndex + 1));
        }
        lbThumbs.forEach((thumbBtn) => {
            thumbBtn.addEventListener('click', () => {
                const idx = Number.parseInt(thumbBtn.getAttribute('data-sf-lightbox-thumb') || '0', 10);
                renderLightboxSlide(idx);
            });
        });
        lbCloses.forEach((closeEl) => {
            closeEl.addEventListener('click', () => closeLightbox());
        });

        document.addEventListener('keydown', (event) => {
            if (lightbox.classList.contains('bs-hidden')) {
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                closeLightbox();
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                renderLightboxSlide(currentIndex - 1);
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                renderLightboxSlide(currentIndex + 1);
            }
        });
    }

    shell.querySelectorAll('[data-sf-gallery]').forEach((gallery) => {
        const mainImg = gallery.querySelector('[data-sf-main-cover]');
        const mainTrigger = gallery.querySelector('[data-sf-main-cover-trigger]');
        const thumbButtons = gallery.querySelectorAll('[data-sf-thumb-url]');
        const lightboxTriggers = gallery.querySelectorAll('[data-sf-lightbox-open]');

        thumbButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const nextUrl = btn.getAttribute('data-sf-thumb-url');
                const nextAlt = btn.getAttribute('data-sf-thumb-alt');
                const nextIndex = btn.getAttribute('data-sf-thumb-index') || '0';
                if (!nextUrl || !mainImg) {
                    return;
                }
                mainImg.src = nextUrl;
                if (nextAlt) {
                    mainImg.alt = nextAlt;
                }
                gallery.setAttribute('data-sf-active-index', nextIndex);
                if (mainTrigger) {
                    mainTrigger.setAttribute('data-sf-lightbox-open', nextIndex);
                }
                thumbButtons.forEach((b) => {
                    b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
                });
            });
        });

        lightboxTriggers.forEach((trigger) => {
            trigger.addEventListener('click', () => {
                if (typeof openLightboxAt !== 'function') {
                    return;
                }
                const targetIndex = Number.parseInt(trigger.getAttribute('data-sf-lightbox-open') || '0', 10);
                openLightboxAt(Number.isNaN(targetIndex) ? 0 : targetIndex, trigger);
            });
        });
    });

    // Tương tác Yêu thích không tải lại trang & giữ nguyên vị trí cuộn (`form[data-sf-wishlist-form]`)
    const showWishlistToast = (message, isError = false) => {
        let toast = shell.querySelector('[data-sf-toast]');
        if (!toast) {
            toast = document.createElement('div');
            toast.setAttribute('data-sf-toast', 'true');
            toast.setAttribute('role', 'status');
            toast.setAttribute('aria-live', 'polite');
            toast.className = 'bs-sf-toast bs-hidden';
            shell.appendChild(toast);
        }
        toast.textContent = message;
        toast.classList.toggle('is-error', isError);
        toast.classList.remove('bs-hidden');

        if (toast.__hideTimer) {
            clearTimeout(toast.__hideTimer);
        }
        toast.__hideTimer = setTimeout(() => {
            toast.classList.add('bs-hidden');
        }, 2800);
    };

    const syncWishlistFormsForBook = (bookId, favorited) => {
        const matchingForms = shell.querySelectorAll(`form[data-sf-wishlist-form][data-book-id="${bookId}"]`);
        matchingForms.forEach((f) => {
            const title = f.getAttribute('data-book-title') || 'sách';
            const storeUrl = f.getAttribute('data-store-url') || '';
            const destroyUrl = f.getAttribute('data-destroy-url') || '';
            const btn = f.querySelector('[data-sf-wishlist-btn]');
            const icon = f.querySelector('[data-sf-wishlist-icon]');
            const label = f.querySelector('[data-sf-wishlist-label]');

            f.setAttribute('data-favorited', favorited ? 'true' : 'false');
            f.setAttribute('action', favorited ? destroyUrl : storeUrl);

            let methodInput = f.querySelector('input[name="_method"]');
            if (favorited) {
                if (!methodInput) {
                    methodInput = document.createElement('input');
                    methodInput.type = 'hidden';
                    methodInput.name = '_method';
                    f.appendChild(methodInput);
                }
                methodInput.value = 'DELETE';
            } else if (methodInput) {
                methodInput.remove();
            }

            if (btn) {
                btn.classList.toggle('is-favorited', favorited);
                btn.setAttribute('aria-pressed', favorited ? 'true' : 'false');
                btn.setAttribute(
                    'aria-label',
                    favorited ? `Bỏ ${title} khỏi yêu thích` : `Lưu ${title} vào yêu thích`,
                );
                btn.setAttribute(
                    'title',
                    favorited ? 'Đã lưu yêu thích (nhấn để bỏ)' : 'Lưu vào tủ sách yêu thích',
                );
            }
            if (icon) {
                icon.setAttribute('fill', favorited ? 'currentColor' : 'none');
            }
            if (label) {
                label.textContent = favorited ? 'Đã lưu yêu thích' : 'Lưu yêu thích';
            }
        });
    };

    shell.querySelectorAll('form[data-sf-wishlist-form]').forEach((favForm) => {
        favForm.addEventListener('submit', async (event) => {
            if (typeof window.fetch !== 'function') {
                return;
            }
            event.preventDefault();

            if (favForm.dataset.submitting === '1') {
                return;
            }

            const bookId = favForm.getAttribute('data-book-id');
            const currentlyFavorited = favForm.getAttribute('data-favorited') === 'true';
            const nextFavorited = !currentlyFavorited;
            const targetUrl = currentlyFavorited
                ? favForm.getAttribute('data-destroy-url')
                : favForm.getAttribute('data-store-url');
            const csrfInput = favForm.querySelector('input[name="_token"]');
            const csrfMeta = document.querySelector('meta[name="csrf-token"]');
            const csrfToken = (csrfInput && csrfInput.value) || (csrfMeta && csrfMeta.getAttribute('content')) || '';

            if (!targetUrl || !bookId) {
                return;
            }

            favForm.dataset.submitting = '1';
            syncWishlistFormsForBook(bookId, nextFavorited);

            try {
                const response = await window.fetch(targetUrl, {
                    method: currentlyFavorited ? 'DELETE' : 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    credentials: 'same-origin',
                });

                if (response.status === 401) {
                    syncWishlistFormsForBook(bookId, currentlyFavorited);
                    window.location.assign('/login');
                    return;
                }

                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const payload = await response.json();
                const confirmedState = typeof payload.favorited === 'boolean' ? payload.favorited : nextFavorited;
                syncWishlistFormsForBook(bookId, confirmedState);

                if (payload.message) {
                    showWishlistToast(payload.message, false);
                }
            } catch {
                syncWishlistFormsForBook(bookId, currentlyFavorited);
                showWishlistToast('Không thể cập nhật tủ sách yêu thích lúc này. Vui lòng thử lại.', true);
            } finally {
                delete favForm.dataset.submitting;
            }
        });
    });

    // Hộp thoại xác nhận trước khi làm trống giỏ hàng (`form[data-sf-confirm]`)
    shell.querySelectorAll('form[data-sf-confirm]').forEach((confirmForm) => {
        confirmForm.addEventListener('submit', (event) => {
            const msg = confirmForm.getAttribute('data-sf-confirm');
            if (msg && typeof window.confirm === 'function' && !window.confirm(msg)) {
                event.preventDefault();
            }
        });
    });
}
