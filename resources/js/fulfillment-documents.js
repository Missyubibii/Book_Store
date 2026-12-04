/**
 * Tương tác phía trình duyệt cho phân hệ Vận đơn giao hàng & Hóa đơn thương mại nội bộ.
 *
 * Luồng tương tác:
 * - Click `[data-invoice-print]` -> gọi `window.print()` để mở hộp thoại in chuẩn A4.
 * - Truy cập trang hóa đơn với `?print=1` (`[data-invoice-document][data-auto-print="true"]`) -> tự động kích hoạt hộp thoại in một lần.
 * - Nhập số lượng bán lại / hư hỏng trong `[data-return-receipt-form]` -> cập nhật tổng kiểm đếm trực quan và cảnh báo vượt hạn mức trước khi mở modal xác nhận.
 *
 * @param {Document|HTMLElement} root Vùng DOM cần khởi tạo.
 * @returns {void}
 */
export const initFulfillmentDocumentsUi = (root = document) => {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return;
    }

    // 1. Nút in hóa đơn thương mại nội bộ chuẩn A4
    root.querySelectorAll('[data-invoice-print]').forEach((button) => {
        if (button.dataset.bsFdPrintBound === '1') {
            return;
        }
        button.dataset.bsFdPrintBound = '1';

        button.addEventListener('click', () => {
            window.print();
        });
    });

    // 2. Tự động mở hộp thoại in một lần khi mở hóa đơn với tham số ?print=1
    const autoPrintDoc = root.querySelector('[data-invoice-document][data-auto-print="true"]');
    if (autoPrintDoc && autoPrintDoc.dataset.bsFdAutoPrinted !== '1') {
        autoPrintDoc.dataset.bsFdAutoPrinted = '1';
        window.requestAnimationFrame(() => {
            window.print();
        });
    }

    // 3. Kiểm tra tổng số lượng hàng hoàn (bán lại + hư hỏng) trên biểu mẫu tiếp nhận hoàn kho
    root.querySelectorAll('[data-return-receipt-form]').forEach((form) => {
        if (form.dataset.bsFdReturnBound === '1') {
            return;
        }
        form.dataset.bsFdReturnBound = '1';

        const sellableInput = form.querySelector('[data-return-sellable]');
        const damagedInput = form.querySelector('[data-return-damaged]');
        const counterEl = form.querySelector('[data-return-counter]');
        const maxQty = Math.max(0, Number(form.getAttribute('data-max-returnable-qty') || '0'));

        if (!sellableInput || !damagedInput || !counterEl) {
            return;
        }

        const syncCounter = () => {
            const sellable = Math.max(0, Number.parseInt(sellableInput.value || '0', 10) || 0);
            const damaged = Math.max(0, Number.parseInt(damagedInput.value || '0', 10) || 0);
            const total = sellable + damaged;

            let message = `Tổng tiếp nhận: ${total} / ${maxQty} cuốn có thể hoàn (bán lại: ${sellable}, hư hỏng: ${damaged}).`;
            let isInvalid = false;

            if (total <= 0) {
                message = 'Tổng số lượng bán lại và hư hỏng phải lớn hơn 0.';
                isInvalid = true;
            } else if (maxQty > 0 && total > maxQty) {
                message = `Tổng tiếp nhận (${total} cuốn) vượt quá giới hạn còn có thể hoàn (${maxQty} cuốn).`;
                isInvalid = true;
            }

            counterEl.textContent = message;
            counterEl.classList.toggle('is-invalid', isInvalid);

            if (isInvalid) {
                sellableInput.setCustomValidity(message);
            } else {
                sellableInput.setCustomValidity('');
            }
        };

        sellableInput.addEventListener('input', syncCounter);
        damagedInput.addEventListener('input', syncCounter);
        syncCounter();
    });
};
