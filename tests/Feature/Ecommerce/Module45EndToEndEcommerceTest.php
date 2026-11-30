<?php

declare(strict_types=1);

namespace Tests\Feature\Ecommerce;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\FulfillmentMethod;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StaffAccessStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusUpdatedNotification;
use App\Services\Orders\OrderService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp toàn luồng cho phân hệ Thương mại điện tử:
 * Giỏ hàng, Đặt hàng COD, Vòng đời Đơn hàng, Tồn kho nguyên tử, Thanh toán COD,
 * Doanh thu thực thu trên Dashboard, Bảo mật IDOR/RBAC và Nhật ký kiểm toán.
 */
class Module45EndToEndEcommerceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Cấp cao',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $superAdminRole = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $superAdminRole->id,
        ]);

        return $user;
    }

    private function createCustomer(string $name = 'Nguyễn Văn Độc Giả'): User
    {
        return User::factory()->create([
            'name' => $name,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @return array{book: Book, edition: BookEdition}
     */
    private function createCatalogProduct(
        string $title,
        int $priceVnd,
        int $stockQuantity,
        BookStatus $bookStatus = BookStatus::Published,
        EditionStatus $editionStatus = EditionStatus::Active,
        BookFormat $format = BookFormat::Printed,
        string $editionLabel = 'Bìa mềm',
    ): array {
        $category = BookCategory::query()->firstOrCreate(
            ['slug' => 'van-hoc-kiem-thu'],
            ['name' => 'Văn học Kiểm thử', 'is_active' => true, 'sort_order' => 1]
        );
        $publisher = Publisher::query()->firstOrCreate(
            ['slug' => 'nxb-kiem-thu'],
            ['name' => 'NXB Kiểm thử', 'is_active' => true]
        );

        $slug = Str::slug($title).'-'.Str::lower(Str::random(5));
        $book = Book::query()->create([
            'title' => $title,
            'slug' => $slug,
            'primary_category_id' => $category->id,
            'publisher_id' => $publisher->id,
            'language' => 'vi',
            'status' => $bookStatus,
        ]);

        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => $format,
            'edition_label' => $editionLabel,
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $stockQuantity,
            'status' => $editionStatus,
        ]);

        return ['book' => $book, 'edition' => $edition];
    }

    public function test_full_end_to_end_cod_ecommerce_flow_and_dashboard_revenue(): void
    {
        Notification::fake();

        $admin = $this->createSuperAdmin();
        $customer = $this->createCustomer('Trần Thị Minh');

        $productA = $this->createCatalogProduct('Nhà Giả Kim', 100000, 10);
        $productB = $this->createCatalogProduct('Đắc Nhân Tâm', 80000, 5);
        $productC = $this->createCatalogProduct('Sách Không Chọn Mua', 90000, 4);

        // 1. Thêm 3 sản phẩm vào giỏ và điều chỉnh số lượng sản phẩm A thành 2
        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $productA['edition']->id,
                'quantity' => 1,
            ])->assertRedirect();

        $this->actingAs($customer)
            ->patch(route('storefront.cart.update', $productA['edition']), [
                'quantity' => 2,
            ])->assertRedirect(route('storefront.cart.index'));

        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $productB['edition']->id,
                'quantity' => 1,
            ])->assertRedirect();

        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $productC['edition']->id,
                'quantity' => 1,
            ])->assertRedirect();

        // 2. Truy cập trang thanh toán chỉ chọn A và B (tạm tính 2*100.000 + 80.000 = 280.000 < 300.000 => phí ship 30.000, tổng 310.000)
        $this->actingAs($customer)
            ->get(route('storefront.checkout.index', [
                'selected' => [$productA['edition']->id, $productB['edition']->id],
            ]))
            ->assertOk()
            ->assertSee('Nhà Giả Kim')
            ->assertSee('Đắc Nhân Tâm')
            ->assertViewHas('selection', function (array $selection) use ($productA, $productB, $productC): bool {
                $ids = array_map(static fn (array $line): int => (int) $line['edition_id'], $selection['lines']);

                return count($ids) === 2
                    && in_array($productA['edition']->id, $ids, true)
                    && in_array($productB['edition']->id, $ids, true)
                    && ! in_array($productC['edition']->id, $ids, true);
            });

        $privateAddress = 'Số 123 Đường Bí Mật, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh';
        $idempotencyKey = (string) Str::uuid();

        $checkoutResponse = $this->actingAs($customer)
            ->post(route('storefront.checkout.store'), [
                'recipient_name' => 'Trần Thị Minh',
                'recipient_phone' => '0912345678',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => $privateAddress,
                'delivery_note' => 'Giao giờ hành chính',
                'payment_method' => PaymentMethod::Cod->value,
                'selected_edition_ids' => [$productA['edition']->id, $productB['edition']->id],
                'idempotency_key' => $idempotencyKey,
                // Dữ liệu giả mạo từ phía client phải bị bỏ qua hoàn toàn
                'subtotal_vnd' => 1,
                'shipping_fee_vnd' => 0,
                'grand_total_vnd' => 1,
            ]);

        $order = Order::query()->with(['items', 'payments'])->firstOrFail();
        $checkoutResponse->assertRedirect(route('storefront.checkout.confirmation', ['orderCode' => $order->order_code]));

        // Kiểm tra tính toán tài chính chính xác trên máy chủ
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(280000, $order->subtotal_vnd);
        $this->assertSame(30000, $order->shipping_fee_vnd);
        $this->assertSame(310000, $order->grand_total_vnd);
        $this->assertSame(OrderStatus::PendingConfirmation, $order->status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertNotNull($order->stock_deducted_at);
        $this->assertNull($order->stock_restored_at);

        // Kiểm tra trừ kho chính xác: A: 10 -> 8, B: 5 -> 4, C: giữ nguyên 4
        $this->assertSame(8, $productA['edition']->fresh()->stock_quantity);
        $this->assertSame(4, $productB['edition']->fresh()->stock_quantity);
        $this->assertSame(4, $productC['edition']->fresh()->stock_quantity);

        // Kiểm tra giỏ hàng: chỉ gỡ A và B, giữ nguyên C
        $cartResponse = $this->actingAs($customer)->get(route('storefront.cart.index'));
        $cartResponse->assertOk()
            ->assertSee('Sách Không Chọn Mua')
            ->assertDontSee('Nhà Giả Kim');

        // Kiểm tra thanh toán COD ban đầu là unpaid
        $payment = $order->payments->first();
        $this->assertNotNull($payment);
        $this->assertSame(PaymentMethod::Cod, $payment->method);
        $this->assertSame(PaymentStatus::Unpaid, $payment->status);
        $this->assertSame(310000, $payment->expected_amount_vnd);
        $this->assertSame(0, $payment->paid_amount_vnd);

        Notification::assertSentTo($customer, OrderPlacedNotification::class);

        // 3. Khách hàng xem trang xác nhận, danh sách đơn hàng và chi tiết đơn hàng
        $this->actingAs($customer)
            ->get(route('storefront.checkout.confirmation', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee($order->order_code);

        $this->actingAs($customer)
            ->get(route('storefront.orders.index'))
            ->assertOk()
            ->assertSee($order->order_code);

        $this->actingAs($customer)
            ->get(route('storefront.orders.show', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee($order->order_code)
            ->assertSee('Nhà Giả Kim');

        // 4. Trước khi thu COD: Dashboard phải tách bạch COD chờ thu (310.000 ₫) và Doanh thu đã thu (0 ₫)
        $summaryBeforePay = app(OrderService::class)->getCommercialSummary();
        $this->assertSame(310000, $summaryBeforePay['gross_order_value_vnd']);
        $this->assertSame(310000, $summaryBeforePay['unpaid_cod_value_vnd']);
        $this->assertSame(0, $summaryBeforePay['collected_revenue_vnd']);

        // 5. Quản trị viên vận hành toàn bộ vòng đời đơn hàng: confirm -> process -> ship -> deliver -> confirmCod -> complete
        $this->actingAs($admin)->get(route('admin.orders.index'))->assertOk()->assertSee($order->order_code);
        $this->actingAs($admin)->get(route('admin.orders.show', $order))->assertOk()->assertSee($order->order_code);

        $this->actingAs($admin)->post(route('admin.orders.confirm', $order), ['note' => 'Đã xác nhận tồn kho'])->assertRedirect();
        $this->assertSame(OrderStatus::Confirmed, $order->fresh()->status);

        $this->actingAs($admin)->post(route('admin.orders.process', $order), ['note' => 'Đang đóng gói'])->assertRedirect();
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);

        $this->actingAs($admin)->post(route('admin.orders.ship', $order), ['note' => 'Đã giao vận chuyển'])->assertRedirect();
        $this->assertSame(OrderStatus::Shipping, $order->fresh()->status);

        $this->actingAs($admin)->post(route('admin.orders.deliver', $order), ['note' => 'Đã giao tận tay'])->assertRedirect();
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);

        // Không được hoàn tất khi chưa xác nhận thu tiền COD
        $this->actingAs($admin)
            ->post(route('admin.orders.complete', $order))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);

        // Xác nhận thu tiền COD
        $this->actingAs($admin)
            ->post(route('admin.orders.confirm-cod', $order), [
                'collected_amount_vnd' => 310000,
                'collection_reference' => 'COD-REC-001',
                'note' => 'Shipper đã nộp đủ tiền mặt',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(310000, $payment->fresh()->paid_amount_vnd);
        $this->assertSame('COD-REC-001', $payment->fresh()->collection_reference);

        // Hoàn tất đơn hàng sau khi đã thu COD
        $this->actingAs($admin)
            ->post(route('admin.orders.complete', $order), ['note' => 'Hoàn tất đối soát'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertNotNull($order->fresh()->completed_at);

        // Tồn kho tuyệt đối không bị trừ lần hai trong suốt quá trình vận hành
        $this->assertSame(8, $productA['edition']->fresh()->stock_quantity);
        $this->assertSame(4, $productB['edition']->fresh()->stock_quantity);
        $this->assertSame(2, InventoryMovement::query()->where('order_id', $order->id)->count());

        // Dashboard phản ánh doanh thu thực thu chính xác
        $summaryAfterPay = app(OrderService::class)->getCommercialSummary();
        $this->assertSame(310000, $summaryAfterPay['collected_revenue_vnd']);
        $this->assertSame(0, $summaryAfterPay['unpaid_cod_value_vnd']);
        $this->assertSame(1, $summaryAfterPay['completed_orders']);

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Tổng quan Thương mại &amp; Doanh thu COD', false)
            ->assertSee('310.000 ₫');

        // Kiểm tra AuditLog: đầy đủ, không trùng lặp và KHÔNG chứa địa chỉ giao hàng chi tiết
        $auditLogs = AuditLog::query()
            ->where('subject_type', Order::class)
            ->where('subject_id', $order->id)
            ->get();

        $this->assertSame(1, $auditLogs->where('action', AuditAction::OrderCreated)->count());
        $this->assertSame(1, $auditLogs->where('action', AuditAction::OrderConfirmed)->count());
        $this->assertSame(1, $auditLogs->where('action', AuditAction::PaymentConfirmed)->count());
        $this->assertSame(4, $auditLogs->where('action', AuditAction::OrderStatusChanged)->count());

        foreach ($auditLogs as $log) {
            $serialized = json_encode([$log->old_values, $log->new_values, $log->reason], JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString($privateAddress, (string) $serialized);
        }

        Notification::assertSentTo($customer, OrderStatusUpdatedNotification::class);
    }

    public function test_duplicate_submission_idempotency_creates_single_order_and_deducts_stock_once(): void
    {
        Notification::fake();

        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Sách Idempotency', 150000, 10);
        $idempotencyKey = (string) Str::uuid();

        $orderService = app(OrderService::class);
        $lines = [['edition_id' => $product['edition']->id, 'quantity' => 3]];
        $payload = [
            'recipient_name' => 'Khách Kiểm Thử',
            'recipient_phone' => '0987654321',
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'shipping_address' => '45 Lê Lợi, Quận 1, TP. HCM',
            'payment_method' => PaymentMethod::Cod->value,
            'idempotency_key' => $idempotencyKey,
        ];

        $firstOrder = $orderService->placeOrder($customer, $lines, $payload);
        $secondOrder = $orderService->placeOrder($customer, $lines, $payload);

        $this->assertSame($firstOrder->id, $secondOrder->id);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(7, $product['edition']->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('order_id', $firstOrder->id)->count());
    }

    public function test_customer_and_admin_cancellations_restore_stock_exactly_once_and_reject_invalid_transitions(): void
    {
        Notification::fake();

        $admin = $this->createSuperAdmin();
        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Sách Hủy Đơn', 120000, 10);
        $orderService = app(OrderService::class);

        // 1. Khách hàng hủy đơn đang pending_confirmation -> hoàn kho đúng 1 lần
        $customerOrder = $orderService->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 4]],
            [
                'recipient_name' => 'Khách Hủy',
                'recipient_phone' => '0911223344',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '10 Nguyễn Huệ, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertSame(6, $product['edition']->fresh()->stock_quantity);

        $this->actingAs($customer)
            ->post(route('storefront.orders.cancel', ['orderCode' => $customerOrder->order_code]), [
                'cancel_reason' => 'Đặt nhầm số lượng',
            ])
            ->assertRedirect(route('storefront.orders.show', ['orderCode' => $customerOrder->order_code]))
            ->assertSessionHas('success');

        $customerOrder->refresh();
        $this->assertSame(OrderStatus::Cancelled, $customerOrder->status);
        $this->assertSame(PaymentStatus::Cancelled, $customerOrder->payment_status);
        $this->assertNotNull($customerOrder->stock_restored_at);
        $this->assertSame(10, $product['edition']->fresh()->stock_quantity);

        // Hủy lặp lại không được hoàn kho lần thứ hai
        $this->actingAs($customer)
            ->post(route('storefront.orders.cancel', ['orderCode' => $customerOrder->order_code]))
            ->assertForbidden();
        $this->assertSame(10, $product['edition']->fresh()->stock_quantity);
        $this->assertSame(
            1,
            InventoryMovement::query()
                ->where('order_id', $customerOrder->id)
                ->where('movement_type', InventoryMovementType::OrderCancellationRestore->value)
                ->count()
        );

        // Chuyển trạng thái không hợp lệ: cancelled -> completed bị từ chối
        $this->actingAs($admin)
            ->post(route('admin.orders.complete', $customerOrder))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame(OrderStatus::Cancelled, $customerOrder->fresh()->status);

        // 2. Admin hủy đơn đang confirmed -> hoàn kho đúng 1 lần; hủy lặp bị từ chối
        $adminCancelOrder = $orderService->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 3]],
            [
                'recipient_name' => 'Khách Bị Hủy',
                'recipient_phone' => '0911223355',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '20 Hai Bà Trưng, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertSame(7, $product['edition']->fresh()->stock_quantity);
        $orderService->confirmOrder($admin, $adminCancelOrder);

        $this->actingAs($admin)
            ->post(route('admin.orders.cancel', $adminCancelOrder), ['reason' => 'Khách yêu cầu hủy qua điện thoại'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(10, $product['edition']->fresh()->stock_quantity);

        // Admin hủy lặp lại không hoàn kho lần 2
        $this->actingAs($admin)
            ->post(route('admin.orders.cancel', $adminCancelOrder), ['reason' => 'Thử hủy lần 2'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(10, $product['edition']->fresh()->stock_quantity);
    }

    public function test_repeated_cod_confirmation_is_idempotent_with_no_duplicate_audit_or_stock_change(): void
    {
        Notification::fake();

        $admin = $this->createSuperAdmin();
        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Sách COD Lũy Đẳng', 200000, 5);

        $orderService = app(OrderService::class);
        $order = $orderService->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 2]],
            [
                'recipient_name' => 'Khách COD',
                'recipient_phone' => '0909123456',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '99 Pasteur, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertSame(3, $product['edition']->fresh()->stock_quantity);

        $orderService->confirmOrder($admin, $order);
        $orderService->markProcessing($admin, $order->fresh());
        $orderService->markShipping($admin, $order->fresh());
        $orderService->markDelivered($admin, $order->fresh());

        $first = $orderService->confirmCodPayment($admin, $order->fresh(), 400000, 'COD-01', 'Thu lần 1');
        $second = $orderService->confirmCodPayment($admin, $order->fresh(), 400000, 'COD-01', 'Thu lần 2');

        $this->assertFalse($first['already_paid']);
        $this->assertTrue($second['already_paid']);
        $this->assertSame(3, $product['edition']->fresh()->stock_quantity);
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('subject_type', Order::class)
                ->where('subject_id', $order->id)
                ->where('action', AuditAction::PaymentConfirmed->value)
                ->count()
        );
    }

    public function test_overselling_prevention_rejects_second_request_for_last_unit_without_negative_stock(): void
    {
        Notification::fake();

        $customer1 = $this->createCustomer('Khách 1');
        $customer2 = $this->createCustomer('Khách 2');
        $product = $this->createCatalogProduct('Sách Hiếm Cuối Cùng', 180000, 1);

        $orderService = app(OrderService::class);

        $order1 = $orderService->placeOrder(
            $customer1,
            [['edition_id' => $product['edition']->id, 'quantity' => 1]],
            [
                'recipient_name' => 'Khách 1',
                'recipient_phone' => '0901111111',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '1 Đồng Khởi, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertSame(0, $product['edition']->fresh()->stock_quantity);
        $this->assertSame(1, Order::query()->count());

        $this->expectException(DomainInvariantException::class);
        $this->expectExceptionCode(422);

        try {
            $orderService->placeOrder(
                $customer2,
                [['edition_id' => $product['edition']->id, 'quantity' => 1]],
                [
                    'recipient_name' => 'Khách 2',
                    'recipient_phone' => '0902222222',
                    'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                    'shipping_address' => '2 Đồng Khởi, TP. HCM',
                    'payment_method' => PaymentMethod::Cod->value,
                    'idempotency_key' => (string) Str::uuid(),
                ],
            );
        } finally {
            $this->assertSame(0, $product['edition']->fresh()->stock_quantity);
            $this->assertSame(1, Order::query()->count());
            $this->assertSame($order1->id, Order::query()->first()->id);
        }
    }

    public function test_historical_order_item_snapshot_is_immutable_after_catalog_edits_and_unpublishing(): void
    {
        Notification::fake();

        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Tên Sách Gốc 2026', 145000, 5, BookStatus::Published, EditionStatus::Active, BookFormat::Printed, 'Bìa cứng bản đầu');

        $order = app(OrderService::class)->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 2]],
            [
                'recipient_name' => 'Khách Snapshot',
                'recipient_phone' => '0903333333',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '55 Điện Biên Phủ, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        // Chỉnh sửa tên sách, đổi giá bán và ngừng phát hành sau khi đặt hàng
        $product['book']->update([
            'title' => 'Tên Sách Đã Đổi Hoàn Toàn',
            'status' => BookStatus::Archived,
        ]);
        $product['edition']->update([
            'edition_label' => 'Phiên bản mới giá gấp đôi',
            'price_vnd' => 999000,
            'status' => EditionStatus::Inactive,
        ]);

        $item = $order->items()->firstOrFail();
        $this->assertSame('Tên Sách Gốc 2026', $item->book_title_snapshot);
        $this->assertSame('Bìa cứng bản đầu', $item->edition_label_snapshot);
        $this->assertSame(145000, $item->unit_price_vnd);
        $this->assertSame(290000, $item->line_total_vnd);

        $this->actingAs($customer)
            ->get(route('storefront.orders.show', ['orderCode' => $order->order_code]))
            ->assertOk()
            ->assertSee('Tên Sách Gốc 2026')
            ->assertDontSee('Tên Sách Đã Đổi Hoàn Toàn');
    }

    public function test_security_idor_and_rbac_isolation_enforced(): void
    {
        Notification::fake();

        $customerA = $this->createCustomer('Khách A');
        $customerB = $this->createCustomer('Khách B');
        $product = $this->createCatalogProduct('Sách Bảo Mật', 130000, 5);

        $orderA = app(OrderService::class)->placeOrder(
            $customerA,
            [['edition_id' => $product['edition']->id, 'quantity' => 1]],
            [
                'recipient_name' => 'Khách A',
                'recipient_phone' => '0904444444',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '100 Cách Mạng Tháng 8, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        // Khách B không thể xem trang xác nhận, chi tiết, hoặc hủy đơn hàng của Khách A (403)
        $this->actingAs($customerB)
            ->get(route('storefront.checkout.confirmation', ['orderCode' => $orderA->order_code]))
            ->assertForbidden();

        $this->actingAs($customerB)
            ->get(route('storefront.orders.show', ['orderCode' => $orderA->order_code]))
            ->assertForbidden();

        $this->actingAs($customerB)
            ->post(route('storefront.orders.cancel', ['orderCode' => $orderA->order_code]))
            ->assertForbidden();

        // Khách hàng thường không thể truy cập quản trị đơn hàng hoặc xác nhận COD (403)
        $this->actingAs($customerA)
            ->get(route('admin.orders.index'))
            ->assertForbidden();

        $this->actingAs($customerA)
            ->post(route('admin.orders.confirm-cod', $orderA))
            ->assertForbidden();

        // Khách chưa đăng nhập bị chuyển hướng về đăng nhập
        auth()->logout();
        $this->get(route('storefront.checkout.index'))->assertRedirect(route('login'));
        $this->get(route('storefront.orders.index'))->assertRedirect(route('login'));
    }

    public function test_notification_transport_failure_does_not_rollback_committed_order_or_stock(): void
    {
        Notification::shouldReceive('send')
            ->andThrow(new \RuntimeException('SMTP connection refused'));

        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Sách Bền Vững Mail', 160000, 6);

        $order = app(OrderService::class)->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 2]],
            [
                'recipient_name' => 'Khách Bền Vững',
                'recipient_phone' => '0905555555',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '77 Võ Văn Tần, TP. HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_code' => $order->order_code]);
        $this->assertDatabaseHas('payments', ['order_id' => $order->id, 'status' => PaymentStatus::Unpaid->value]);
        $this->assertSame(4, $product['edition']->fresh()->stock_quantity);
    }

    public function test_unpublished_book_inactive_edition_out_of_stock_and_invalid_quantity_are_rejected(): void
    {
        Notification::fake();

        $customer = $this->createCustomer();
        $orderService = app(OrderService::class);

        $draftProduct = $this->createCatalogProduct('Sách Nháp', 100000, 5, BookStatus::Draft, EditionStatus::Active);
        $inactiveProduct = $this->createCatalogProduct('Sách Tạm Ngừng', 100000, 5, BookStatus::Published, EditionStatus::Inactive);
        $outOfStockProduct = $this->createCatalogProduct('Sách Hết Hàng', 100000, 0, BookStatus::Published, EditionStatus::Active);
        $activeProduct = $this->createCatalogProduct('Sách Hợp Lệ', 100000, 5, BookStatus::Published, EditionStatus::Active);

        $basePayload = [
            'recipient_name' => 'Khách Kiểm Định',
            'recipient_phone' => '0906666666',
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'shipping_address' => '88 Nguyễn Trãi, TP. HCM',
            'payment_method' => PaymentMethod::Cod->value,
        ];

        $cases = [
            [['edition_id' => $draftProduct['edition']->id, 'quantity' => 1]],
            [['edition_id' => $inactiveProduct['edition']->id, 'quantity' => 1]],
            [['edition_id' => $outOfStockProduct['edition']->id, 'quantity' => 1]],
            [['edition_id' => $activeProduct['edition']->id, 'quantity' => 0]],
        ];

        foreach ($cases as $lines) {
            try {
                $orderService->placeOrder($customer, $lines, array_merge($basePayload, [
                    'idempotency_key' => (string) Str::uuid(),
                ]));
                $this->fail('Kỳ vọng ném DomainInvariantException cho sản phẩm/số lượng không hợp lệ.');
            } catch (DomainInvariantException $exception) {
                $this->assertSame(422, $exception->getCode());
            }
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, $activeProduct['edition']->fresh()->stock_quantity);
    }

    public function test_branch_pickup_has_zero_shipping_fee(): void
    {
        Notification::fake();

        $customer = $this->createCustomer();
        $product = $this->createCatalogProduct('Sách Nhận Chi Nhánh', 120000, 5);
        $branch = Branch::query()->create([
            'code' => 'BR-Q1-TEST',
            'name' => 'Book_Store Quận 1',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
            'address' => '12 Nguyễn Huệ, Quận 1, TP. HCM',
        ]);

        if (\Illuminate\Support\Facades\Schema::hasTable('inventory_lots')) {
            \App\Models\InventoryLot::query()->create([
                'lot_code' => 'LOT-PICKUP-Q1',
                'book_edition_id' => $product['edition']->id,
                'branch_id' => $branch->id,
                'origin_type' => \App\Enums\InventoryLotOrigin::Procurement->value,
                'original_quantity' => 5,
                'remaining_quantity' => 5,
                'reserved_quantity' => 0,
                'unit_cost_vnd' => 70000,
                'acquired_at' => now()->subDay(),
            ]);
        }

        $order = app(OrderService::class)->placeOrder(
            $customer,
            [['edition_id' => $product['edition']->id, 'quantity' => 1]],
            [
                'recipient_name' => 'Khách Nhận Chi Nhánh',
                'recipient_phone' => '0907777777',
                'fulfillment_method' => FulfillmentMethod::BranchPickup->value,
                'pickup_branch_id' => $branch->id,
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );

        $this->assertSame(FulfillmentMethod::BranchPickup, $order->fulfillment_method);
        $this->assertSame(0, $order->shipping_fee_vnd);
        $this->assertSame(120000, $order->grand_total_vnd);
        $this->assertSame($branch->id, $order->pickup_branch_id);
        $this->assertSame('Book_Store Quận 1', $order->pickup_branch_name_snapshot);
    }
}
