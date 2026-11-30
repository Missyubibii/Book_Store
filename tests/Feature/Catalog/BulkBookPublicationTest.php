<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BulkBookPublicationService;
use App\Services\CatalogImport\PythonManifestImportService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp cô lập cho Kiểm duyệt & Phát hành Sách Hàng loạt sau nhập liệu.
 */
class BulkBookPublicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    private function createSuperAdmin(): User
    {
        /** @var User $admin */
        $admin = User::factory()->create([
            'name' => 'Quản trị viên Phát hành',
            'email' => 'publish-admin@bookstore.local',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $admin->id,
            'role_id' => $role->id,
        ]);

        return $admin;
    }

    private function createCustomer(): User
    {
        /** @var User $customer */
        $customer = User::factory()->create([
            'name' => 'Khách hàng Thường',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        return $customer;
    }

    public function test_batch_scoping_eligibility_idempotent_bulk_publish_audit_log_and_storefront_visibility(): void
    {
        $admin = $this->createSuperAdmin();

        // 1. Sách đủ điều kiện hiển thị & mua (có bìa, phiên bản active, giá > 0, tồn kho = 5) — thuộc đợt bulk_20261127
        $eligibleBuyable = Book::query()->create([
            'title' => 'Sách Đủ Điều Kiện Mua',
            'slug' => 'sach-du-dieu-kien-mua',
            'cover_path' => 'books/1-demo/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
            'import_metadata' => ['import_batch_id' => 'bulk_20261127'],
        ]);
        BookEdition::query()->create([
            'book_id' => $eligibleBuyable->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'BS-BP-001',
            'price_vnd' => 125000,
            'stock_quantity' => 5,
            'status' => EditionStatus::Active->value,
        ]);

        // 2. Sách đủ điều kiện hiển thị nhưng tồn kho = 0 (tách bạch display_eligible vs purchase_eligible)
        $eligibleDisplayOnly = Book::query()->create([
            'title' => 'Sách Chỉ Đủ Điều Kiện Hiển Thị',
            'slug' => 'sach-chi-du-dieu-kien-hien-thi',
            'cover_path' => 'books/2-demo/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
            'import_metadata' => ['import_batch_id' => 'bulk_20261127'],
        ]);
        BookEdition::query()->create([
            'book_id' => $eligibleDisplayOnly->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'BS-BP-002',
            'price_vnd' => 95000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active->value,
        ]);

        // 3. Sách bị chặn vì thiếu phiên bản đang bán & thiếu ảnh bìa chính
        $blockedBook = Book::query()->create([
            'title' => 'Sách Thiếu Điều Kiện Bắt Buộc',
            'slug' => 'sach-thieu-dieu-kien',
            'cover_path' => null,
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
            'import_metadata' => ['import_batch_id' => 'bulk_20261127'],
        ]);

        // 4. Sách bản nháp ngoài đợt nhập (KHÔNG bao giờ bị tự động phát hành)
        $unrelatedDraft = Book::query()->create([
            'title' => 'Bản Nháp Ngoài Đợt Nhập',
            'slug' => 'ban-nhap-ngoai-dot-nhap',
            'cover_path' => 'books/4-demo/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
        ]);
        BookEdition::query()->create([
            'book_id' => $unrelatedDraft->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'BS-BP-004',
            'price_vnd' => 110000,
            'stock_quantity' => 3,
            'status' => EditionStatus::Active->value,
        ]);

        // Lưu checkpoint đợt nhập
        Storage::disk('local')->put(PythonManifestImportService::CHECKPOINT_PATH, json_encode([
            'batch_id' => 'bulk_20261127',
            'updated_at' => now()->toIso8601String(),
            'completed_imports' => [
                ['book_id' => $eligibleBuyable->id],
                ['book_id' => $eligibleDisplayOnly->id],
                ['book_id' => $blockedBook->id],
            ],
        ]));

        /** @var BulkBookPublicationService $service */
        $service = app(BulkBookPublicationService::class);

        $batches = $service->listAvailableBatches();
        $this->assertNotEmpty($batches);
        $this->assertSame('bulk_20261127', $batches[0]['batch_id']);
        $this->assertNotContains($unrelatedDraft->id, $batches[0]['book_ids']);

        // Kiểm tra tách bạch display_eligible vs purchase_eligible
        $evalDisplayOnly = $service->evaluateBookEligibility($eligibleDisplayOnly->fresh(['authors', 'publisher', 'editions']), 'bulk_20261127');
        $this->assertTrue($evalDisplayOnly['display_eligible']);
        $this->assertFalse($evalDisplayOnly['purchase_eligible']);

        $evalBlocked = $service->evaluateBookEligibility($blockedBook->fresh(['authors', 'publisher', 'editions']), 'bulk_20261127');
        $this->assertFalse($evalBlocked['display_eligible']);
        $this->assertNotEmpty($evalBlocked['blocked_reasons']);

        // Phát hành hàng loạt đợt bulk_20261127
        $progressLines = [];
        $summary = $service->publishSelectedBooks(
            actor: $admin,
            bookIds: $batches[0]['book_ids'],
            batchId: 'bulk_20261127',
            onProgress: static function (string $line) use (&$progressLines): void {
                $progressLines[] = $line;
            },
        );

        $this->assertSame(3, $summary['total_selected']);
        $this->assertSame(2, $summary['published_count']);
        $this->assertSame(0, $summary['already_published_count']);
        $this->assertSame(1, $summary['blocked_count']);
        $this->assertSame(1, $summary['remaining_drafts_count']);
        $this->assertNotEmpty($progressLines);

        $this->assertSame(BookStatus::Published, $eligibleBuyable->fresh()->status);
        $this->assertSame(BookStatus::Published, $eligibleDisplayOnly->fresh()->status);
        $this->assertSame(BookStatus::Draft, $blockedBook->fresh()->status);
        // Sách bản nháp ngoài đợt nhập hoàn toàn không bị đụng tới
        $this->assertSame(BookStatus::Draft, $unrelatedDraft->fresh()->status);

        // Kiểm tra AuditLog ghi đúng actor, trạng thái cũ/mới và import_batch_id
        $auditLogs = AuditLog::query()
            ->where('action', AuditAction::BookStatusChanged->value)
            ->get();
        $this->assertCount(2, $auditLogs);
        $firstAudit = $auditLogs->firstWhere('subject_id', $eligibleBuyable->id);
        $this->assertNotNull($firstAudit);
        $this->assertSame($admin->id, $firstAudit->actor_id);
        $this->assertSame('draft', $firstAudit->old_values['status'] ?? null);
        $this->assertSame('published', $firstAudit->new_values['status'] ?? null);
        $this->assertSame('bulk_20261127', $firstAudit->new_values['import_batch_id'] ?? null);

        // Chạy lặp lại (idempotency): bỏ qua 2 sách đã phát hành và KHÔNG tạo AuditLog trùng
        $repeatSummary = $service->publishSelectedBooks($admin, $batches[0]['book_ids'], 'bulk_20261127');
        $this->assertSame(0, $repeatSummary['published_count']);
        $this->assertSame(2, $repeatSummary['already_published_count']);
        $this->assertSame(1, $repeatSummary['blocked_count']);
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::BookStatusChanged->value)->count());

        // Kiểm tra hiển thị trên Storefront công khai: chỉ hiện 2 sách đã phát hành, ẩn sách bị chặn & bản nháp ngoài đợt
        $this->get(route('storefront.books.index'))
            ->assertOk()
            ->assertSee($eligibleBuyable->title)
            ->assertSee($eligibleDisplayOnly->title)
            ->assertDontSee($blockedBook->title)
            ->assertDontSee($unrelatedDraft->title);
    }

    public function test_unauthorized_user_cannot_bulk_publish_via_service_or_admin_http_route(): void
    {
        $customer = $this->createCustomer();
        $book = Book::query()->create([
            'title' => 'Sách Bảo Vệ Quyền',
            'slug' => 'sach-bao-ve-quyen',
            'cover_path' => 'books/9-demo/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
        ]);

        // 1. Tầng Service ném AuthorizationException
        $this->expectException(AuthorizationException::class);
        try {
            app(BulkBookPublicationService::class)->publishSelectedBooks($customer, [$book->id]);
        } finally {
            // 2. Tuyến HTTP quản trị trả 403 Forbidden
            $this->actingAs($customer)
                ->post(route('admin.books.bulk-publish'), ['book_ids' => [$book->id]])
                ->assertForbidden();

            $this->assertSame(BookStatus::Draft, $book->fresh()->status);
        }
    }

    public function test_admin_web_bulk_publish_endpoint_and_cli_command_work_for_super_admin(): void
    {
        $admin = $this->createSuperAdmin();
        config(['app.env' => 'local', 'bookstore.dev_tools_enabled' => true]);

        $bookA = Book::query()->create([
            'title' => 'Sách Phát Hành Qua Web',
            'slug' => 'sach-phat-hanh-qua-web',
            'cover_path' => 'books/10-web/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
        ]);
        BookEdition::query()->create([
            'book_id' => $bookA->id,
            'format' => BookFormat::Ebook->value,
            'edition_label' => 'eBook PDF',
            'sku' => 'BS-WEB-01',
            'price_vnd' => 79000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active->value,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.books.bulk-publish'), ['book_ids' => [$bookA->id]])
            ->assertRedirect(route('admin.books.index'))
            ->assertSessionHas('success');

        $this->assertSame(BookStatus::Published, $bookA->fresh()->status);

        // Kiểm tra lệnh CLI `bookstore:books:bulk-publish --books=... --yes`
        $bookB = Book::query()->create([
            'title' => 'Sách Phát Hành Qua CLI',
            'slug' => 'sach-phat-hanh-qua-cli',
            'cover_path' => 'books/11-cli/images/cover.jpg',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
        ]);
        BookEdition::query()->create([
            'book_id' => $bookB->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa cứng',
            'sku' => 'BS-CLI-01',
            'price_vnd' => 150000,
            'stock_quantity' => 4,
            'status' => EditionStatus::Active->value,
        ]);

        $this->artisan('bookstore:books:bulk-publish', [
            '--books' => (string) $bookB->id,
            '--admin-email' => $admin->email,
            '--yes' => true,
        ])
            ->expectsOutputToContain('[THÀNH CÔNG] Đã phát hành.')
            ->assertSuccessful();

        $this->assertSame(BookStatus::Published, $bookB->fresh()->status);
    }
}
