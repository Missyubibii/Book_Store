<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\BookEdition;
use App\Services\Inventory\WarehouseInventoryService;
use App\Support\Formatters;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ Giỏ hàng Phiên làm việc (Session-Based Shopping Cart) cho hiệu sách công khai Book_Store.
 *
 * Luồng xử lý:
 * Storefront\ShoppingCartController -> ShoppingCartService -> Session (`storefront.cart.items`) + SQLite Revalidation
 *
 * Quy tắc bất biến & bảo mật:
 * - Mỗi dòng giỏ hàng định danh chính xác một `BookEdition` (`book_edition_id`), không chỉ theo tên sách.
 * - Tuyệt đối không tin giá bán hoặc tổng tiền gửi từ client; mọi lượt đọc/ghi đều đối chiếu lại trực tiếp với CSDL.
 * - Chỉ chấp nhận phiên bản `active` thuộc tác phẩm `published`.
 * - Đối với sách in (`printed`): kiểm tra `stock_quantity > 0` và không cho phép số lượng vượt quá tồn kho thực tế.
 * - Đối với eBook (`ebook`): giới hạn tối đa 1 bản quyền/tài khoản cho mỗi phiên bản eBook trong một giỏ hàng (chống mua trùng bản quyền).
 * - Mọi phép tính tiền tệ đều thực hiện trên số nguyên VNĐ (`int`), không dùng số thực dấu phẩy động.
 */
class ShoppingCartService
{
    private const SESSION_KEY = 'storefront.cart.items';

    /**
     * Thêm một phiên bản sách vào giỏ hàng (hoặc cộng dồn số lượng nếu đã có), kèm kiểm định tồn kho máy chủ.
     *
     * @throws DomainInvariantException
     */
    public function addEdition(int $editionId, int $quantity = 1): array
    {
        if ($quantity < 1) {
            throw new DomainInvariantException('Số lượng sách thêm vào giỏ phải là số nguyên dương.', 'cart.invalid_quantity', 422);
        }

        /** @var BookEdition|null $edition */
        $edition = BookEdition::query()
            ->with(['book.authors', 'book.publisher'])
            ->find($editionId);

        $this->assertEditionPurchasable($edition);

        $rawItems = $this->rawSessionItems();
        $existingQty = (int) ($rawItems[$edition->id]['quantity'] ?? 0);
        $targetQty = $existingQty + $quantity;

        if ($edition->isEbook()) {
            $targetQty = 1;
        } elseif ($targetQty > (int) $edition->stock_quantity) {
            throw new DomainInvariantException(
                "Phiên bản \"{$edition->edition_label}\" chỉ còn {$edition->stock_quantity} cuốn khả dụng trong kho.",
                'cart.insufficient_stock',
                422,
            );
        }

        $rawItems[$edition->id] = [
            'edition_id' => $edition->id,
            'quantity' => $targetQty,
            'added_at' => $rawItems[$edition->id]['added_at'] ?? now()->toIso8601String(),
        ];

        session()->put(self::SESSION_KEY, $rawItems);

        return $this->getValidatedCart();
    }

    /**
     * Cập nhật số lượng cho một phiên bản sách đã có trong giỏ hàng.
     *
     * @throws DomainInvariantException
     */
    public function updateQuantity(int $editionId, int $quantity): array
    {
        if ($quantity < 1) {
            throw new DomainInvariantException('Số lượng sách tối thiểu là 1 cuốn.', 'cart.invalid_quantity', 422);
        }

        $rawItems = $this->rawSessionItems();
        if (! isset($rawItems[$editionId])) {
            throw new DomainInvariantException('Phiên bản sách này không còn nằm trong giỏ hàng của bạn.', 'cart.item_not_found', 404);
        }

        /** @var BookEdition|null $edition */
        $edition = BookEdition::query()
            ->with(['book.authors', 'book.publisher'])
            ->find($editionId);

        $this->assertEditionPurchasable($edition);

        if ($edition->isEbook() && $quantity > 1) {
            throw new DomainInvariantException(
                'Mỗi phiên bản eBook bản quyền chỉ cần mua 1 bản duy nhất cho tài khoản độc giả.',
                'cart.ebook_single_license',
                422,
            );
        }

        if ($edition->isPrinted() && $quantity > (int) $edition->stock_quantity) {
            throw new DomainInvariantException(
                "Số lượng yêu cầu vượt quá tồn kho hiện có ({$edition->stock_quantity} cuốn) của phiên bản \"{$edition->edition_label}\".",
                'cart.insufficient_stock',
                422,
            );
        }

        $rawItems[$editionId]['quantity'] = $quantity;
        session()->put(self::SESSION_KEY, $rawItems);

        return $this->getValidatedCart();
    }

    /**
     * Xóa một dòng phiên bản sách khỏi giỏ hàng.
     */
    public function removeEdition(int $editionId): array
    {
        $rawItems = $this->rawSessionItems();
        unset($rawItems[$editionId]);
        session()->put(self::SESSION_KEY, $rawItems);

        return $this->getValidatedCart();
    }

    /**
     * Xóa có chọn lọc một danh sách phiên bản sách đã đặt mua khỏi giỏ hàng, giữ nguyên các mục chưa chọn.
     *
     * @param array<int, int|string> $editionIds
     * @return array<string, mixed>
     */
    public function removeEditions(array $editionIds): array
    {
        $rawItems = $this->rawSessionItems();

        foreach ($editionIds as $editionId) {
            $id = (int) $editionId;
            if ($id > 0) {
                unset($rawItems[$id]);
            }
        }

        if ($rawItems === []) {
            session()->forget(self::SESSION_KEY);
        } else {
            session()->put(self::SESSION_KEY, $rawItems);
        }

        return $this->getValidatedCart();
    }

    /**
     * Làm trống toàn bộ giỏ hàng hiện tại.
     */
    public function clear(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /**
     * Tái xác thực giỏ hàng và lọc theo tập phiên bản khách chọn để thanh toán, tính phí vận chuyển nguyên VNĐ.
     *
     * @param array<int, int|string>|null $selectedEditionIds
     * @return array<string, mixed>
     */
    public function getValidatedSelection(
        ?array $selectedEditionIds = null,
        string $fulfillmentMethod = 'standard_delivery',
    ): array {
        $cart = $this->getValidatedCart();
        $allLines = (array) ($cart['lines'] ?? []);

        $normalizedSelected = [];
        if ($selectedEditionIds !== null && $selectedEditionIds !== []) {
            foreach ($selectedEditionIds as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $normalizedSelected[$id] = $id;
                }
            }
        }

        $selectedLines = $normalizedSelected === []
            ? $allLines
            : array_values(array_filter(
                $allLines,
                static fn (array $line): bool => isset($normalizedSelected[(int) $line['edition_id']]),
            ));

        $subtotalVnd = 0;
        $totalQuantity = 0;
        $hasEbook = false;
        $hasPrinted = false;

        foreach ($selectedLines as $line) {
            $subtotalVnd += (int) $line['line_subtotal_vnd'];
            $totalQuantity += (int) $line['quantity'];
            if (! empty($line['is_ebook'])) {
                $hasEbook = true;
            } else {
                $hasPrinted = true;
            }
        }

        $discountVnd = 0;
        $shippingFeeVnd = self::calculateShippingFeeVnd(
            $subtotalVnd,
            $hasPrinted,
            $fulfillmentMethod,
        );
        $grandTotalVnd = max(0, $subtotalVnd - $discountVnd + $shippingFeeVnd);
        $freeThresholdVnd = $this->freeShippingThresholdVnd();

        return [
            'lines' => $selectedLines,
            'selected_edition_ids' => array_map(
                static fn (array $line): int => (int) $line['edition_id'],
                $selectedLines,
            ),
            'line_count' => count($selectedLines),
            'total_quantity' => $totalQuantity,
            'subtotal_vnd' => $subtotalVnd,
            'discount_vnd' => $discountVnd,
            'shipping_fee_vnd' => $shippingFeeVnd,
            'grand_total_vnd' => $grandTotalVnd,
            'total_vnd' => $subtotalVnd,
            'free_shipping_threshold_vnd' => $freeThresholdVnd,
            'fulfillment_method' => $fulfillmentMethod,
            'formatted_subtotal' => Formatters::formatVnd($subtotalVnd),
            'formatted_discount' => Formatters::formatVnd($discountVnd),
            'formatted_shipping_fee' => Formatters::formatVnd($shippingFeeVnd),
            'formatted_grand_total' => Formatters::formatVnd($grandTotalVnd),
            'formatted_total' => Formatters::formatVnd($subtotalVnd),
            'formatted_free_shipping_threshold' => Formatters::formatVnd($freeThresholdVnd),
            'has_ebook' => $hasEbook,
            'has_printed' => $hasPrinted,
            'notices' => (array) ($cart['notices'] ?? []),
        ];
    }

    /**
     * Tái xác thực toàn bộ giỏ hàng với CSDL SQLite, loại bỏ các mục hết hiệu lực và tính tổng tiền nguyên VNĐ.
     *
     * @return array{
     *     lines: list<array{
     *         edition_id: int,
     *         book_id: int,
     *         book_title: string,
     *         book_slug: string,
     *         cover_url: ?string,
     *         authors_label: string,
     *         edition_label: string,
     *         format_value: string,
     *         format_label: string,
     *         is_ebook: bool,
     *         sku: string,
     *         isbn: ?string,
     *         unit_price_vnd: int,
     *         formatted_unit_price: string,
     *         quantity: int,
     *         max_quantity: int,
     *         available_stock: ?int,
     *         line_subtotal_vnd: int,
     *         formatted_line_subtotal: string
     *     }>,
     *     line_count: int,
     *     total_quantity: int,
     *     subtotal_vnd: int,
     *     total_vnd: int,
     *     formatted_subtotal: string,
     *     formatted_total: string,
     *     has_ebook: bool,
     *     has_printed: bool,
     *     notices: list<string>
     * }
     */
    public function getValidatedCart(): array
    {
        $rawItems = $this->rawSessionItems();
        if ($rawItems === []) {
            return $this->emptyCartPayload();
        }

        $editionIds = array_map('intval', array_keys($rawItems));
        $editions = BookEdition::query()
            ->with(['book.authors', 'book.publisher'])
            ->whereIn('id', $editionIds)
            ->get()
            ->keyBy('id');

        $cleanedSession = [];
        $lines = [];
        $notices = [];
        $subtotalVnd = 0;
        $totalQuantity = 0;
        $hasEbook = false;
        $hasPrinted = false;

        foreach ($rawItems as $editionId => $rawLine) {
            $id = (int) $editionId;
            /** @var BookEdition|null $edition */
            $edition = $editions->get($id);

            if (
                $edition === null
                || $edition->status !== EditionStatus::Active
                || $edition->book === null
                || $edition->book->status !== BookStatus::Published
            ) {
                $notices[] = 'Một phiên bản sách không còn mở bán đã được tự động gỡ khỏi giỏ hàng.';
                continue;
            }

            if ($edition->format === BookFormat::Ebook || $edition->isEbook()) {
                $notices[] = 'Phiên bản sách điện tử (eBook) đã được tạm gỡ khỏi giỏ hàng vì Book_Store hiện chỉ hỗ trợ đặt mua sách in vật lý.';
                continue;
            }

            if ($edition->isPrinted() && (int) $edition->stock_quantity <= 0) {
                $notices[] = "Phiên bản \"{$edition->book->title} — {$edition->edition_label}\" hiện đã hết hàng nên được tạm gỡ khỏi giỏ.";
                continue;
            }

            $requestedQty = max(1, (int) ($rawLine['quantity'] ?? 1));
            $maxQty = $edition->isEbook() ? 1 : max(1, (int) $edition->stock_quantity);
            $effectiveQty = min($requestedQty, $maxQty);

            if ($effectiveQty < $requestedQty) {
                $notices[] = "Số lượng của \"{$edition->book->title} ({$edition->edition_label})\" đã được điều chỉnh về mức khả dụng tối đa ({$effectiveQty}).";
            }

            $unitPriceVnd = max(0, (int) $edition->price_vnd);
            $lineSubtotalVnd = $unitPriceVnd * $effectiveQty;
            $subtotalVnd += $lineSubtotalVnd;
            $totalQuantity += $effectiveQty;

            if ($edition->isEbook()) {
                $hasEbook = true;
            } else {
                $hasPrinted = true;
            }

            $cleanedSession[$id] = [
                'edition_id' => $id,
                'quantity' => $effectiveQty,
                'added_at' => (string) ($rawLine['added_at'] ?? now()->toIso8601String()),
            ];

            $lines[] = [
                'edition_id' => $edition->id,
                'book_id' => $edition->book->id,
                'book_title' => $edition->book->title,
                'book_slug' => $edition->book->slug,
                'cover_url' => $edition->book->coverUrl(),
                'authors_label' => $edition->book->authors->isNotEmpty()
                    ? $edition->book->authors->pluck('name')->implode(', ')
                    : 'Book_Store',
                'edition_label' => $edition->edition_label,
                'format_value' => $edition->format->value,
                'format_label' => $edition->format->label(),
                'is_ebook' => $edition->isEbook(),
                'sku' => $edition->sku,
                'isbn' => $edition->isbn,
                'unit_price_vnd' => $unitPriceVnd,
                'formatted_unit_price' => Formatters::formatVnd($unitPriceVnd),
                'quantity' => $effectiveQty,
                'max_quantity' => $maxQty,
                'available_stock' => $edition->isPrinted() ? (int) $edition->stock_quantity : null,
                'line_subtotal_vnd' => $lineSubtotalVnd,
                'formatted_line_subtotal' => Formatters::formatVnd($lineSubtotalVnd),
            ];
        }

        if ($cleanedSession !== $rawItems) {
            if ($cleanedSession === []) {
                session()->forget(self::SESSION_KEY);
            } else {
                session()->put(self::SESSION_KEY, $cleanedSession);
            }
        }

        $discountVnd = 0;
        $shippingFeeVnd = self::calculateShippingFeeVnd(
            $subtotalVnd,
            $hasPrinted,
            'standard_delivery',
        );
        $grandTotalVnd = max(0, $subtotalVnd - $discountVnd + $shippingFeeVnd);
        $freeThresholdVnd = $this->freeShippingThresholdVnd();

        return [
            'lines' => $lines,
            'line_count' => count($lines),
            'total_quantity' => $totalQuantity,
            'subtotal_vnd' => $subtotalVnd,
            'discount_vnd' => $discountVnd,
            'shipping_fee_vnd' => $shippingFeeVnd,
            'grand_total_vnd' => $grandTotalVnd,
            'total_vnd' => $subtotalVnd,
            'free_shipping_threshold_vnd' => $freeThresholdVnd,
            'formatted_subtotal' => Formatters::formatVnd($subtotalVnd),
            'formatted_discount' => Formatters::formatVnd($discountVnd),
            'formatted_shipping_fee' => Formatters::formatVnd($shippingFeeVnd),
            'formatted_grand_total' => Formatters::formatVnd($grandTotalVnd),
            'formatted_total' => Formatters::formatVnd($subtotalVnd),
            'formatted_free_shipping_threshold' => Formatters::formatVnd($freeThresholdVnd),
            'has_ebook' => $hasEbook,
            'has_printed' => $hasPrinted,
            'notices' => array_values(array_unique($notices)),
        ];
    }

    /**
     * Tóm tắt giỏ hàng gọn phục vụ hiển thị badge và popover trên thanh điều hướng storefront.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return $this->getValidatedCart();
    }

    /**
     * Kiểm tra phiên bản sách đủ điều kiện mua công khai (chỉ hỗ trợ sách in vật lý trong phạm vi hiện tại).
     *
     * @throws DomainInvariantException
     */
    private function assertEditionPurchasable(?BookEdition $edition, ?int $branchId = null, int $requiredQty = 1): void
    {
        if (
            $edition === null
            || $edition->status !== EditionStatus::Active
            || $edition->book === null
            || $edition->book->status !== BookStatus::Published
        ) {
            throw new DomainInvariantException(
                'Phiên bản sách này hiện không mở bán hoặc chưa được phát hành.',
                'cart.edition_unavailable',
                422,
            );
        }

        if ($edition->format === BookFormat::Ebook || $edition->isEbook()) {
            throw new DomainInvariantException(
                'Tính năng mua và giao sách điện tử (eBook) đang tạm hoãn triển khai. Hiện tại Book_Store chỉ hỗ trợ đặt mua sách in vật lý.',
                'cart.ebook_temporarily_disabled',
                422,
            );
        }

        if ($edition->isPrinted() && (int) $edition->stock_quantity <= 0) {
            throw new DomainInvariantException(
                "Phiên bản sách in \"{$edition->edition_label}\" hiện đang tạm hết hàng (tồn kho = 0).",
                'cart.out_of_stock',
                422,
            );
        }

        if ($branchId !== null && $edition->isPrinted()) {
            $availableAtBranch = $this->getBranchAvailableQuantity($edition->id, $branchId);
            if ($availableAtBranch !== null && $availableAtBranch < max(1, $requiredQty)) {
                throw new DomainInvariantException(
                    "Chi nhánh đã chọn chỉ còn {$availableAtBranch} cuốn khả dụng cho phiên bản \"{$edition->edition_label}\".",
                    'cart.branch_insufficient_stock',
                    422,
                );
            }
        }
    }

    /**
     * Kiểm tra tồn kho khả dụng tại một chi nhánh cụ thể cho danh sách dòng giỏ hàng (nhận tại quầy).
     * Tuyệt đối không tính tồn kho chưa phân bổ (`branch_id = null`) hoặc hàng đang điều chuyển.
     *
     * @param  array<int, array<string, mixed>>  $lines
     *
     * @throws DomainInvariantException
     */
    public function assertBranchPickupAvailability(array $lines, int $branchId): void
    {
        if (! Schema::hasTable('inventory_lots') || ! class_exists(WarehouseInventoryService::class)) {
            return;
        }

        /** @var WarehouseInventoryService $warehouse */
        $warehouse = app(WarehouseInventoryService::class);

        foreach ($lines as $line) {
            $editionId = (int) ($line['edition_id'] ?? $line['book_edition_id'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);
            if ($editionId <= 0 || $quantity < 1) {
                continue;
            }

            $available = $warehouse->getEditionAvailability($editionId, $branchId);
            if ($available < $quantity) {
                $title = (string) ($line['book_title'] ?? "Phiên bản #{$editionId}");
                throw new DomainInvariantException(
                    "Chi nhánh nhận hàng đã chọn chỉ còn {$available} cuốn khả dụng cho \"{$title}\" (yêu cầu {$quantity} cuốn).",
                    'cart.branch_insufficient_stock',
                    422,
                );
            }
        }
    }

    /**
     * Tra cứu số lượng khả dụng tại một chi nhánh cụ thể thông qua `WarehouseInventoryService`.
     * Trả về `null` nếu bảng `inventory_lots` chưa tồn tại.
     */
    public function getBranchAvailableQuantity(int $editionId, int $branchId): ?int
    {
        if (! Schema::hasTable('inventory_lots') || ! class_exists(WarehouseInventoryService::class)) {
            return null;
        }

        /** @var WarehouseInventoryService $warehouse */
        $warehouse = app(WarehouseInventoryService::class);

        return $warehouse->getEditionAvailability($editionId, $branchId);
    }

    /**
     * @return array<int, array{edition_id: int, quantity: int, added_at?: string}>
     */
    private function rawSessionItems(): array
    {
        $raw = session()->get(self::SESSION_KEY, []);
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];
        foreach ($raw as $key => $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['edition_id'] ?? $key);
            $qty = (int) ($item['quantity'] ?? 0);
            if ($id > 0 && $qty > 0) {
                $normalized[$id] = [
                    'edition_id' => $id,
                    'quantity' => $qty,
                    'added_at' => (string) ($item['added_at'] ?? ''),
                ];
            }
        }

        return $normalized;
    }

    /**
     * Tính phí vận chuyển tiêu chuẩn nguyên VNĐ dựa trên cấu hình hệ thống (nguồn chân lý duy nhất cho giỏ hàng & đơn hàng).
     * - Nhận tại chi nhánh (`branch_pickup`) hoặc đơn không có sách in (`!$hasPrinted`): 0 ₫.
     * - Khi `free_shipping_threshold_vnd > 0` và tạm tính >= ngưỡng miễn phí vận chuyển: 0 ₫.
     */
    public static function calculateShippingFeeVnd(
        int $subtotalVnd,
        bool $hasPrinted,
        string $fulfillmentMethod = 'standard_delivery',
    ): int {
        if ($fulfillmentMethod === 'branch_pickup' || ! $hasPrinted) {
            return 0;
        }

        $freeThreshold = max(0, (int) config('bookstore.checkout.free_shipping_threshold_vnd', 300000));
        if ($freeThreshold > 0 && $subtotalVnd >= $freeThreshold) {
            return 0;
        }

        return max(0, (int) config('bookstore.checkout.standard_shipping_fee_vnd', 30000));
    }

    private function freeShippingThresholdVnd(): int
    {
        return max(0, (int) config('bookstore.checkout.free_shipping_threshold_vnd', 300000));
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCartPayload(): array
    {
        $freeThresholdVnd = $this->freeShippingThresholdVnd();

        return [
            'lines' => [],
            'line_count' => 0,
            'total_quantity' => 0,
            'subtotal_vnd' => 0,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 0,
            'total_vnd' => 0,
            'free_shipping_threshold_vnd' => $freeThresholdVnd,
            'formatted_subtotal' => Formatters::formatVnd(0),
            'formatted_discount' => Formatters::formatVnd(0),
            'formatted_shipping_fee' => Formatters::formatVnd(0),
            'formatted_grand_total' => Formatters::formatVnd(0),
            'formatted_total' => Formatters::formatVnd(0),
            'formatted_free_shipping_threshold' => Formatters::formatVnd($freeThresholdVnd),
            'has_ebook' => false,
            'has_printed' => false,
            'notices' => [],
        ];
    }
}
