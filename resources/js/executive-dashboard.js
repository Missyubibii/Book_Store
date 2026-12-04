/**
 * Tương tác Vanilla JS cho Bảng điều khiển Điều hành Quản trị (`/quan-tri`).
 *
 * Flow:
 * User Interaction (Đổi chi nhánh, chuyển tab biểu đồ, di chuột/chạm mốc dữ liệu SVG)
 * -> initExecutiveDashboardUi(root)
 * -> Auto-submit form lọc chi nhánh / chuyển panel biểu đồ / hiển thị tooltip số liệu thực.
 */
export const initExecutiveDashboardUi = (root = document) => {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }

    // 1. Tự động gửi biểu mẫu khi chọn phạm vi chi nhánh (giữ nguyên bộ lọc ngày hiện tại)
    root.querySelectorAll('[data-exec-auto-submit]').forEach((select) => {
        if (select.dataset.bsExecBound === '1') {
            return;
        }
        select.dataset.bsExecBound = '1';

        select.addEventListener('change', () => {
            const form = select.closest('form');
            if (form) {
                form.submit();
            }
        });
    });

    // 2. Chuyển đổi tab biểu đồ xu hướng (Doanh thu & Hoàn tất <-> Lợi nhuận gộp & Giá vốn FIFO)
    root.querySelectorAll('[data-exec-chart-tabs]').forEach((container) => {
        if (container.dataset.bsExecBound === '1') {
            return;
        }
        container.dataset.bsExecBound = '1';

        const tabs = Array.from(container.querySelectorAll('[data-exec-tab-target]'));
        const section = container.closest('[data-exec-chart-section]') || root;
        const panels = Array.from(section.querySelectorAll('[data-exec-tab-panel]'));

        tabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                const target = tab.getAttribute('data-exec-tab-target');
                if (!target) {
                    return;
                }

                tabs.forEach((btn) => {
                    const isActive = btn === tab;
                    btn.classList.toggle('is-active', isActive);
                    btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
                });

                panels.forEach((panel) => {
                    const isMatch = panel.getAttribute('data-exec-tab-panel') === target;
                    panel.hidden = !isMatch;
                });
            });
        });
    });

    // 3. Tooltip tương tác cho các điểm / cột dữ liệu trên biểu đồ SVG thuần
    root.querySelectorAll('[data-exec-chart-stage]').forEach((stage) => {
        if (stage.dataset.bsExecBound === '1') {
            return;
        }
        stage.dataset.bsExecBound = '1';

        const tooltip = stage.querySelector('[data-exec-chart-tooltip]');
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
                const strong = document.createElement('div');
                strong.style.fontWeight = '700';
                strong.textContent = title;
                tooltip.appendChild(strong);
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

        stage.querySelectorAll('[data-exec-chart-point]').forEach((pointEl) => {
            pointEl.addEventListener('mouseenter', () => showTooltip(pointEl));
            pointEl.addEventListener('focus', () => showTooltip(pointEl));
            pointEl.addEventListener('click', () => showTooltip(pointEl));
            pointEl.addEventListener('mouseleave', hideTooltip);
            pointEl.addEventListener('blur', hideTooltip);
        });
    });
};
