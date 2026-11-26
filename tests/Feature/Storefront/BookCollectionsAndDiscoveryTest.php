<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchAssignmentStatus;
use App\Enums\CollectionPlacement;
use App\Enums\CollectionProposalStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectionType;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookCollection;
use App\Models\BookCollectionItem;
use App\Models\BookCollectionProposal;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCollectionService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp toàn diện cho Bộ sưu tập sách thông minh, Trang khám phá Tác giả / Nhà xuất bản
 * và quản trị kiểm toán hệ thống.
 */
class BookCollectionsAndDiscoveryTest extends TestCase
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
        /** @var User $admin */
        $admin = User::factory()->create([
            'name' => 'Quản trị viên Bộ sưu tập',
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

    private function createBranchStaff(): User
    {
        /** @var User $staff */
        $staff = User::factory()->create([
            'name' => 'Nhân viên Chi nhánh',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $branch = Branch::query()->firstOrFail();
        BranchAssignment::query()->create([
            'user_id' => $staff->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active->value,
        ]);

        $branchRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $staff->id,
            'branch_id' => $branch->id,
            'role_id' => $branchRole->id,
        ]);

        return $staff;
    }

    private function createCustomer(): User
    {
        /** @var User $customer */
        $customer = User::factory()->create([
            'name' => 'Độc giả Kiểm thử',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        return $customer;
    }

    /**
     * Tạo tác phẩm sách kèm phiên bản (tùy chọn phát hành và có phiên bản đang bán).
     *
     * @param  array<string, mixed>  $bookOverrides
     * @param  array<string, mixed>  $editionOverrides
     */
    private function createBookWithEdition(
        User $actor,
        array $bookOverrides = [],
        array $editionOverrides = [],
        ?Author $author = null,
        ?Publisher $publisher = null,
        ?BookCategory $category = null,
        bool $withEdition = true,
    ): Book {
        static $seq = 1;
        $idx = $seq++;

        /** @var Book $book */
        $book = Book::query()->create(array_merge([
            'title' => "Tác phẩm kiểm thử {$idx}",
            'slug' => "tac-pham-kiem-thu-{$idx}",
            'status' => BookStatus::Published->value,
            'language_code' => 'vi',
            'publication_year' => 2025,
            'publisher_id' => $publisher?->id,
            'is_featured' => false,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ], $bookOverrides));

        if ($author !== null) {
            $book->authors()->attach($author->id);
        }

        if ($category !== null) {
            $book->categories()->attach($category->id);
        }

        if ($withEdition) {
            BookEdition::query()->create(array_merge([
                'book_id' => $book->id,
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bìa mềm tiêu chuẩn',
                'sku' => "BS-COL-{$idx}",
                'price_vnd' => 120000 + ($idx * 10000),
                'stock_quantity' => 10,
                'status' => EditionStatus::Active->value,
            ], $editionOverrides));
        }

        return $book->fresh(['authors', 'publisher', 'categories', 'activeEditions']);
    }

    public function test_super_admin_full_lifecycle_of_manual_collection_and_audit_logs(): void
    {
        $admin = $this->createSuperAdmin();
        $book = $this->createBookWithEdition($admin, ['title' => 'Đất Rừng Phương Nam', 'slug' => 'dat-rung-phuong-nam']);

        // 1. Tạo mới bộ sưu tập thủ công (draft)
        $storeResponse = $this->actingAs($admin)->post(route('admin.collections.store'), [
            'title' => 'Văn học Việt Nam kinh điển',
            'description' => 'Tuyển tập các tác phẩm văn học tiêu biểu.',
            'type' => CollectionType::Manual->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
            'display_priority' => 10,
            'max_items' => 8,
            'refresh_policy' => 'manual_review',
        ]);

        $collection = BookCollection::query()->where('title', 'Văn học Việt Nam kinh điển')->firstOrFail();
        $storeResponse->assertRedirect(route('admin.collections.show', $collection));
        $this->assertSame(CollectionStatus::Draft, $collection->status);

        // 2. Thêm sách vào bộ sưu tập
        $this->actingAs($admin)
            ->post(route('admin.collections.items.store', $collection), [
                'book_id' => $book->id,
                'rationale' => 'Tác phẩm mở màn tiêu biểu',
            ])
            ->assertRedirect(route('admin.collections.show', $collection));

        $this->assertDatabaseHas('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $book->id,
            'is_excluded' => false,
        ]);

        // 3. Chuyển vòng đời: draft -> pending_review -> published -> hidden -> archived
        foreach ([
            CollectionStatus::PendingReview,
            CollectionStatus::Published,
            CollectionStatus::Hidden,
            CollectionStatus::Archived,
        ] as $nextStatus) {
            $this->actingAs($admin)
                ->patch(route('admin.collections.status.update', $collection), [
                    'status' => $nextStatus->value,
                    'reason' => "Chuyển sang {$nextStatus->value}",
                ])
                ->assertRedirect(route('admin.collections.show', $collection));

            $this->assertSame($nextStatus, $collection->fresh()->status);
        }

        // 4. Cập nhật thông tin bộ sưu tập
        $this->actingAs($admin)
            ->put(route('admin.collections.update', $collection), [
                'title' => 'Văn học Việt Nam tuyển chọn',
                'slug' => $collection->slug,
                'description' => 'Mô tả đã cập nhật',
                'type' => CollectionType::Manual->value,
                'placement' => CollectionPlacement::All->value,
                'display_priority' => 5,
                'max_items' => 10,
                'refresh_policy' => 'manual_review',
            ])
            ->assertRedirect(route('admin.collections.show', $collection));

        $this->assertSame('Văn học Việt Nam tuyển chọn', $collection->fresh()->title);

        // 5. Xóa bộ sưu tập (không xóa sách gốc)
        $collectionId = $collection->id;
        $this->actingAs($admin)
            ->delete(route('admin.collections.destroy', $collection))
            ->assertRedirect(route('admin.collections.index'));

        $this->assertDatabaseMissing('book_collections', ['id' => $collectionId]);
        $this->assertDatabaseHas('books', ['id' => $book->id]);

        // Kiểm tra AuditLog đầy đủ, đúng hành động, không trùng lặp và không chứa bí mật
        $logs = AuditLog::query()
            ->where('subject_type', BookCollection::class)
            ->where('subject_id', $collectionId)
            ->orderBy('id')
            ->get();

        $this->assertSame(1, $logs->where('action', AuditAction::CollectionCreated)->count());
        $this->assertSame(1, $logs->where('action', AuditAction::CollectionItemsUpdated)->count());
        $this->assertSame(4, $logs->where('action', AuditAction::CollectionStatusChanged)->count());
        $this->assertSame(1, $logs->where('action', AuditAction::CollectionUpdated)->count());
        $this->assertSame(1, $logs->where('action', AuditAction::CollectionDeleted)->count());

        $updateLog = $logs->firstWhere('action', AuditAction::CollectionUpdated);
        $this->assertSame('Văn học Việt Nam kinh điển', $updateLog->old_values['title']);
        $this->assertSame('Văn học Việt Nam tuyển chọn', $updateLog->new_values['title']);

        foreach ($logs as $log) {
            $serialized = json_encode([$log->old_values, $log->new_values, $log->reason]);
            $this->assertStringNotContainsString('password', strtolower((string) $serialized));
            $this->assertStringNotContainsString('api_key', strtolower((string) $serialized));
        }
    }

    public function test_unauthorized_users_are_blocked_from_admin_collection_routes(): void
    {
        $admin = $this->createSuperAdmin();
        $customer = $this->createCustomer();
        $branchStaff = $this->createBranchStaff();

        $collection = app(BookCollectionService::class)->createCollection($admin, [
            'title' => 'Bộ sưu tập bảo vệ quyền',
            'type' => CollectionType::Manual->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
        ]);

        // Khách chưa đăng nhập -> 302 về trang đăng nhập
        $this->get(route('admin.collections.index'))->assertRedirect(route('login'));
        $this->post(route('admin.collections.store'), ['title' => 'Test'])->assertRedirect(route('login'));

        // Khách hàng thường -> 403
        $this->actingAs($customer)->get(route('admin.collections.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.collections.show', $collection))->assertForbidden();
        $this->actingAs($customer)->delete(route('admin.collections.destroy', $collection))->assertForbidden();

        // Nhân viên chi nhánh (không phải Super Admin) -> 403
        $this->actingAs($branchStaff)->get(route('admin.collections.index'))->assertForbidden();
        $this->actingAs($branchStaff)->post(route('admin.collections.store'), [
            'title' => 'Không được phép',
            'type' => CollectionType::Manual->value,
            'placement' => CollectionPlacement::Homepage->value,
        ])->assertForbidden();
    }

    public function test_rule_based_refresh_preserves_pinned_and_never_restores_excluded_books(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $pinnedBook = $this->createBookWithEdition($admin, ['title' => 'Sách Ghim Cố Định', 'slug' => 'sach-ghim-co-dinh', 'language_code' => 'en']);
        $excludedBook = $this->createBookWithEdition($admin, ['title' => 'Sách Bị Loại Trừ', 'slug' => 'sach-bi-loai-tru', 'language_code' => 'vi']);
        $matchedBook = $this->createBookWithEdition($admin, ['title' => 'Sách Khớp Quy Tắc', 'slug' => 'sach-khop-quy-tac', 'language_code' => 'vi']);

        $collection = $service->createCollection($admin, [
            'title' => 'Tuyển chọn Tiếng Việt theo quy tắc',
            'type' => CollectionType::RuleBased->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Catalog->value,
            'max_items' => 8,
            'refresh_policy' => 'manual_review',
            'rule_config' => [
                'preset' => 'topic',
                'language_code' => 'vi',
            ],
        ]);

        // Ghim 1 sách tiếng Anh (vẫn phải được giữ lại sau refresh) và loại trừ 1 sách tiếng Việt (không bao giờ được khôi phục)
        $service->addBook($admin, $collection, $pinnedBook);
        $service->togglePin($admin, $collection, $pinnedBook);

        $service->addBook($admin, $collection, $excludedBook);
        $service->toggleExclude($admin, $collection, $excludedBook);

        // Rule B: Nhấn Làm mới bộ sưu tập LUÔN tạo đề xuất chờ duyệt, chưa sửa danh sách đang lưu
        $this->actingAs($admin)
            ->post(route('admin.collections.refresh', $collection))
            ->assertRedirect(route('admin.collections.show', $collection));

        $proposal = BookCollectionProposal::query()
            ->where('book_collection_id', $collection->id)
            ->where('status', CollectionProposalStatus::Pending->value)
            ->firstOrFail();

        $this->assertContains($pinnedBook->id, $proposal->proposed_book_ids);
        $this->assertSame($pinnedBook->id, $proposal->proposed_book_ids[0]);
        $this->assertContains($matchedBook->id, $proposal->proposed_book_ids);
        $this->assertNotContains($excludedBook->id, $proposal->proposed_book_ids);

        // Trước khi phê duyệt, sách mới khớp quy tắc chưa tự động ghi vào book_collection_items
        $this->assertDatabaseMissing('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $matchedBook->id,
        ]);

        // Rule C: Phê duyệt & Áp dụng đề xuất -> cập nhật danh sách, bảo toàn ghim và loại trừ
        $this->actingAs($admin)
            ->post(route('admin.collections.proposals.approve', [$collection, $proposal]))
            ->assertRedirect(route('admin.collections.show', $collection));

        $visibleIds = BookCollectionItem::query()
            ->where('book_collection_id', $collection->id)
            ->where('is_excluded', false)
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->pluck('book_id')
            ->all();

        $this->assertContains($pinnedBook->id, $visibleIds);
        $this->assertSame($pinnedBook->id, $visibleIds[0]);
        $this->assertContains($matchedBook->id, $visibleIds);
        $this->assertNotContains($excludedBook->id, $visibleIds);

        // Bản ghi loại trừ vẫn giữ nguyên cờ is_excluded = true
        $this->assertDatabaseHas('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $excludedBook->id,
            'is_excluded' => true,
        ]);
    }

    public function test_bestsellers_rule_honestly_returns_empty_and_personalized_does_not_fabricate(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);
        $this->createBookWithEdition($admin, ['title' => 'Sách Hợp Lệ 1', 'slug' => 'sach-hop-le-1']);

        $bestsellers = $service->createCollection($admin, [
            'title' => 'Sách bán chạy nhất',
            'type' => CollectionType::RuleBased->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
            'rule_config' => ['preset' => 'bestsellers'],
        ]);

        $bestsellerPreview = $service->previewBooks($bestsellers);
        $this->assertCount(0, $bestsellerPreview);

        $bestsellerRefresh = $service->refreshRuleBasedCollection($admin, $bestsellers);
        $this->assertSame('empty_notice', $bestsellerRefresh['mode']);
        $this->assertNotNull($bestsellerRefresh['notice']);
        $this->assertStringContainsString('đơn hàng', mb_strtolower((string) $bestsellerRefresh['notice']));
        $this->assertSame(0, $bestsellers->items()->count());

        $personalized = $service->createCollection($admin, [
            'title' => 'Gợi ý đọc sách',
            'type' => CollectionType::RuleBased->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
            'rule_config' => ['preset' => 'personalized'],
        ]);

        $personalizedRefresh = $service->refreshRuleBasedCollection($admin, $personalized);
        $this->assertNotNull($personalizedRefresh['notice']);
        $this->assertStringContainsString('cá nhân hóa', mb_strtolower((string) $personalizedRefresh['notice']));
    }

    public function test_published_collection_with_manual_review_creates_proposal_and_supports_approve_and_reject(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $liveBook = $this->createBookWithEdition($admin, ['title' => 'Sách Đang Hiển Thị', 'slug' => 'sach-dang-hien-thi', 'is_featured' => false]);
        $newFeaturedBook = $this->createBookWithEdition($admin, ['title' => 'Sách Nổi Bật Mới', 'slug' => 'sach-noi-bat-moi', 'is_featured' => true]);

        $collection = $service->createCollection($admin, [
            'title' => 'Sách nổi bật trang chủ',
            'type' => CollectionType::RuleBased->value,
            'status' => CollectionStatus::Published->value,
            'placement' => CollectionPlacement::Homepage->value,
            'refresh_policy' => 'manual_review',
            'rule_config' => ['preset' => 'featured_only'],
        ]);
        $service->addBook($admin, $collection, $liveBook);

        // Refresh trên bộ sưu tập đã published + manual_review -> tạo proposal chờ duyệt, KHÔNG ghi đè danh sách live
        $this->actingAs($admin)
            ->post(route('admin.collections.refresh', $collection))
            ->assertRedirect(route('admin.collections.show', $collection));

        $proposal = BookCollectionProposal::query()
            ->where('book_collection_id', $collection->id)
            ->where('status', CollectionProposalStatus::Pending->value)
            ->firstOrFail();

        $this->assertContains($newFeaturedBook->id, $proposal->proposed_book_ids);
        // Live items vẫn chưa bị ghi đè
        $this->assertDatabaseHas('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $liveBook->id,
        ]);
        $this->assertDatabaseMissing('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $newFeaturedBook->id,
        ]);

        // Từ chối đề xuất đầu tiên
        $this->actingAs($admin)
            ->post(route('admin.collections.proposals.reject', [$collection, $proposal]), [
                'review_notes' => 'Chưa phù hợp đợt truyền thông này',
            ])
            ->assertRedirect(route('admin.collections.show', $collection));

        $this->assertSame(CollectionProposalStatus::Rejected, $proposal->fresh()->status);
        $this->assertDatabaseMissing('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $newFeaturedBook->id,
        ]);

        // Tạo lại đề xuất và phê duyệt
        $this->actingAs($admin)->post(route('admin.collections.refresh', $collection));
        $proposal2 = BookCollectionProposal::query()
            ->where('book_collection_id', $collection->id)
            ->where('status', CollectionProposalStatus::Pending->value)
            ->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.collections.proposals.approve', [$collection, $proposal2]), [
                'review_notes' => 'Đã kiểm duyệt danh sách',
            ])
            ->assertRedirect(route('admin.collections.show', $collection));

        $this->assertSame(CollectionProposalStatus::Approved, $proposal2->fresh()->status);
        $this->assertDatabaseHas('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $newFeaturedBook->id,
        ]);

        $this->assertSame(
            2,
            AuditLog::query()
                ->where('action', AuditAction::CollectionProposalReviewed->value)
                ->where('subject_type', BookCollection::class)
                ->where('subject_id', $collection->id)
                ->count()
        );
    }

    public function test_ai_proposal_reuses_gemini_router_validates_book_ids_never_auto_publishes_and_handles_failure(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $realBook = $this->createBookWithEdition($admin, ['title' => 'Lập Trình Hệ Thống Thực Chiến', 'slug' => 'lap-trinh-he-thong']);

        $collection = $service->createCollection($admin, [
            'title' => 'Tủ sách Công nghệ AI đề xuất',
            'type' => CollectionType::AiProposed->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
        ]);

        // Cấu hình giả lập Gemini API key & Http::fake() cho cả discovery (/models) và generateContent
        config([
            'ai.gemini.api_key' => 'test-gemini-key-secret-value',
            'ai.gemini.preferred_model' => 'gemini-2.5-flash',
            'ai.gemini.selection_mode' => 'manual',
            'ai.gemini.max_retries' => 0,
            'ai.gemini.max_fallbacks' => 0,
        ]);

        $fakeJsonResponse = json_encode([
            'proposed_title' => 'Tủ sách Công nghệ Tuyển chọn',
            'proposed_description' => 'Bộ sưu tập sách kỹ thuật phần mềm dành cho kỹ sư.',
            'proposed_theme' => 'Công nghệ phần mềm',
            'rationale' => 'Các đầu sách phù hợp chủ đề kỹ thuật.',
            'items' => [
                ['book_id' => $realBook->id, 'rationale' => 'Đúng chủ đề hệ thống'],
                ['book_id' => 999999, 'rationale' => 'Mã sách giả không tồn tại trong CSDL'],
            ],
        ], JSON_THROW_ON_ERROR);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/*:generateContent*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => $fakeJsonResponse],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models*' => Http::response([
                'models' => [
                    [
                        'name' => 'models/gemini-2.5-flash',
                        'displayName' => 'Gemini 2.5 Flash',
                        'supportedGenerationMethods' => ['generateContent'],
                        'inputTokenLimit' => 1000000,
                        'outputTokenLimit' => 8192,
                    ],
                ],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.collections.ai-propose', $collection), [
                'theme_hint' => 'Công nghệ phần mềm',
            ])
            ->assertRedirect(route('admin.collections.show', $collection))
            ->assertSessionHas('success');

        // Đề xuất ở trạng thái pending, chỉ chứa ID sách thật (đã lọc bỏ 999999), bộ sưu tập KHÔNG tự phát hành
        $proposal = BookCollectionProposal::query()
            ->where('book_collection_id', $collection->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(CollectionProposalStatus::Pending, $proposal->status);
        $this->assertSame([$realBook->id], $proposal->proposed_book_ids);
        $this->assertSame(CollectionStatus::Draft, $collection->fresh()->status);

        // Kiểm tra AuditLog không rò rỉ API key
        $aiAudit = AuditLog::query()
            ->where('action', AuditAction::CollectionProposalGenerated->value)
            ->where('subject_type', BookCollection::class)
            ->where('subject_id', $collection->id)
            ->firstOrFail();
        $this->assertStringNotContainsString(
            'test-gemini-key-secret-value',
            json_encode([$aiAudit->old_values, $aiAudit->new_values, $aiAudit->reason]) ?: ''
        );

        // Kiểm tra xử lý lỗi thân thiện khi Gemini không khả dụng (không có API key)
        config(['ai.gemini.api_key' => '']);

        $this->actingAs($admin)
            ->from(route('admin.collections.show', $collection))
            ->post(route('admin.collections.ai-propose', $collection))
            ->assertRedirect(route('admin.collections.show', $collection))
            ->assertSessionHas('error');

        $this->assertSame('failed', $collection->fresh()->generation_status);
    }

    public function test_transaction_rollback_leaves_zero_false_audit_log_rows(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);
        $initialAuditCount = AuditLog::query()->count();

        // Vi phạm bất biến: tạo bộ sưu tập AI trực tiếp ở trạng thái published -> ném DomainInvariantException
        try {
            $service->createCollection($admin, [
                'title' => 'AI Tự Phát Hành Trái Quy Định',
                'type' => CollectionType::AiProposed->value,
                'status' => CollectionStatus::Published->value,
                'placement' => CollectionPlacement::Homepage->value,
            ]);
            $this->fail('Kỳ vọng ném DomainInvariantException khi cố tạo bộ sưu tập AI ở trạng thái published.');
        } catch (DomainInvariantException) {
            // Đúng kỳ vọng
        }

        $this->assertSame($initialAuditCount, AuditLog::query()->count());

        // Mô phỏng rollback tường minh bao quanh lời gọi service
        try {
            DB::transaction(function () use ($service, $admin): void {
                $service->createCollection($admin, [
                    'title' => 'Bộ sưu tập sẽ rollback',
                    'type' => CollectionType::Manual->value,
                    'status' => CollectionStatus::Draft->value,
                    'placement' => CollectionPlacement::Homepage->value,
                ]);
                throw new \RuntimeException('Simulated failure for rollback verification');
            });
        } catch (\RuntimeException) {
            // Đúng kỳ vọng
        }

        $this->assertSame($initialAuditCount, AuditLog::query()->count());
        $this->assertDatabaseMissing('book_collections', ['title' => 'Bộ sưu tập sẽ rollback']);
    }

    public function test_public_collection_route_returns_200_only_for_published_and_404_for_other_statuses(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);
        $book = $this->createBookWithEdition($admin, ['title' => 'Sách Trong Bộ Sưu Tập Công Khai', 'slug' => 'sach-trong-bo-suu-tap']);

        foreach (CollectionStatus::cases() as $status) {
            $collection = $service->createCollection($admin, [
                'title' => "Bộ sưu tập {$status->value}",
                'slug' => "bo-suu-tap-{$status->value}",
                'type' => CollectionType::Manual->value,
                'status' => $status->value,
                'placement' => CollectionPlacement::Homepage->value,
            ]);
            $service->addBook($admin, $collection, $book);

            $response = $this->get(route('storefront.collections.show', $collection->slug));

            if ($status === CollectionStatus::Published) {
                $response->assertOk()
                    ->assertSee($collection->title)
                    ->assertSee($book->title);
            } else {
                $response->assertNotFound();
            }
        }
    }

    public function test_public_author_and_publisher_discovery_pages_enforce_visibility_honesty_and_filters(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $authorWithoutBio = Author::query()->create([
            'name' => 'Nguyễn Nhật Ánh',
            'slug' => 'nguyen-nhat-anh',
            'nationality' => 'Việt Nam',
            'bio' => null,
            'is_active' => true,
        ]);

        $publisherWithoutDesc = Publisher::query()->create([
            'name' => 'NXB Trẻ',
            'slug' => 'nxb-tre',
            'address' => '161B Lý Chính Thắng, TP.HCM',
            'website' => 'https://nxbtre.com.vn',
            'description' => null,
            'is_active' => true,
        ]);

        $publishedPrinted = $this->createBookWithEdition(
            $admin,
            ['title' => 'Mắt Biếc', 'slug' => 'mat-biec', 'status' => BookStatus::Published->value, 'language_code' => 'vi'],
            ['format' => BookFormat::Printed->value, 'price_vnd' => 110000],
            $authorWithoutBio,
            $publisherWithoutDesc,
        );
        $publishedEbook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Cho Tôi Xin Một Vé Đi Tuổi Thơ', 'slug' => 'cho-toi-xin-mot-ve', 'status' => BookStatus::Published->value, 'language_code' => 'vi'],
            ['format' => BookFormat::Ebook->value, 'price_vnd' => 75000],
            $authorWithoutBio,
            $publisherWithoutDesc,
        );
        $draftBook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Bản Nháp Bí Mật Không Được Lộ', 'slug' => 'ban-nhap-bi-mat', 'status' => BookStatus::Draft->value],
            [],
            $authorWithoutBio,
            $publisherWithoutDesc,
        );
        $noEditionBook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Sách Chưa Có Phiên Bản Bán', 'slug' => 'sach-chua-co-phien-ban', 'status' => BookStatus::Published->value],
            [],
            $authorWithoutBio,
            $publisherWithoutDesc,
            null,
            false,
        );

        $publishedCollection = $service->createCollection($admin, [
            'title' => 'Ký ức tuổi thơ Việt Nam',
            'slug' => 'ky-uc-tuoi-tho-viet-nam',
            'type' => CollectionType::Manual->value,
            'status' => CollectionStatus::Published->value,
            'placement' => CollectionPlacement::AuthorPublisher->value,
        ]);
        $service->addBook($admin, $publishedCollection, $publishedPrinted);

        // Trang tác giả: hiện đúng 2 sách phát hành có phiên bản, ẩn bản nháp & sách không phiên bản, hiện bộ sưu tập liên quan
        $this->get(route('storefront.authors.show', $authorWithoutBio))
            ->assertOk()
            ->assertSee('Nguyễn Nhật Ánh')
            ->assertSee($publishedPrinted->title)
            ->assertSee($publishedEbook->title)
            ->assertDontSee($draftBook->title)
            ->assertDontSee($noEditionBook->title)
            ->assertSee($publishedCollection->title);

        // Bộ lọc theo định dạng eBook trên trang tác giả
        $this->get(route('storefront.authors.show', ['author' => $authorWithoutBio, 'dinh_dang' => 'ebook']))
            ->assertOk()
            ->assertSee($publishedEbook->title)
            ->assertViewHas('books', static fn ($paginator): bool => $paginator->total() === 1
                && (int) $paginator->first()->id === $publishedEbook->id);

        // Trang nhà xuất bản: hiện đúng sách phát hành, link website hợp lệ, tìm kiếm & bộ sưu tập liên quan
        $this->get(route('storefront.publishers.show', $publisherWithoutDesc))
            ->assertOk()
            ->assertSee('NXB Trẻ')
            ->assertSee('https://nxbtre.com.vn')
            ->assertSee($publishedPrinted->title)
            ->assertDontSee($draftBook->title)
            ->assertDontSee($noEditionBook->title)
            ->assertSee($publishedCollection->title);

        // Bộ lọc tìm kiếm trên trang nhà xuất bản
        $this->get(route('storefront.publishers.show', ['publisher' => $publisherWithoutDesc, 'tu-khoa' => 'Mắt Biếc']))
            ->assertOk()
            ->assertSee($publishedPrinted->title)
            ->assertDontSee($publishedEbook->title);
    }

    public function test_homepage_and_book_detail_integrate_published_collections_and_clickable_discovery_links(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $author = Author::query()->create([
            'name' => 'Nam Cao',
            'slug' => 'nam-cao',
            'is_active' => true,
        ]);
        $publisher = Publisher::query()->create([
            'name' => 'NXB Văn Học',
            'slug' => 'nxb-van-hoc',
            'is_active' => true,
        ]);

        $book = $this->createBookWithEdition(
            $admin,
            ['title' => 'Chí Phèo', 'slug' => 'chi-pheo'],
            [],
            $author,
            $publisher,
        );

        $publishedHomepageCollection = $service->createCollection($admin, [
            'title' => 'Tuyển tập Hiện thực Phê phán',
            'slug' => 'tuyen-tap-hien-thuc-phe-phan',
            'type' => CollectionType::Manual->value,
            'status' => CollectionStatus::Published->value,
            'placement' => CollectionPlacement::Homepage->value,
        ]);
        $service->addBook($admin, $publishedHomepageCollection, $book);

        $draftHomepageCollection = $service->createCollection($admin, [
            'title' => 'Bộ sưu tập Nháp Không Hiện Trang Chủ',
            'slug' => 'bo-suu-tap-nhap-khong-hien',
            'type' => CollectionType::Manual->value,
            'status' => CollectionStatus::Draft->value,
            'placement' => CollectionPlacement::Homepage->value,
        ]);
        $service->addBook($admin, $draftHomepageCollection, $book);

        // Trang chủ hiển thị bộ sưu tập đã phát hành cho Homepage và ẩn bộ sưu tập nháp
        $this->get(route('home'))
            ->assertOk()
            ->assertSee($publishedHomepageCollection->title)
            ->assertSee(route('storefront.collections.show', $publishedHomepageCollection->slug))
            ->assertDontSee($draftHomepageCollection->title);

        // Trang chi tiết sách có liên kết nhấp được tới Tác giả, Nhà xuất bản và Bộ sưu tập đã phát hành
        $this->get(route('storefront.books.show', $book))
            ->assertOk()
            ->assertSee(route('storefront.authors.show', $author))
            ->assertSee(route('storefront.publishers.show', $publisher))
            ->assertSee($publishedHomepageCollection->title)
            ->assertSee(route('storefront.collections.show', $publishedHomepageCollection->slug))
            ->assertDontSee($draftHomepageCollection->title);
    }

    public function test_owner_approved_rules_no_auto_refresh_and_pinned_draft_book_visibility(): void
    {
        $admin = $this->createSuperAdmin();
        $service = app(BookCollectionService::class);

        $author = Author::query()->create(['name' => 'Tô Hoài', 'slug' => 'to-hoai']);
        $publisher = Publisher::query()->create(['name' => 'NXB Kim Đồng', 'slug' => 'nxb-kim-dong']);

        $pinnedBook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Dế Mèn Phiêu Lưu Ký', 'slug' => 'de-men-phieu-luu-ky'],
            [],
            $author,
            $publisher,
        );
        $secondBook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Vợ Chồng A Phủ', 'slug' => 'vo-chong-a-phu'],
            [],
            $author,
            $publisher,
        );

        $collection = $service->createCollection($admin, [
            'title' => 'Tuyển tập Văn học Thiếu nhi',
            'slug' => 'tuyen-tap-van-hoc-thieu-nhi',
            'type' => CollectionType::RuleBased->value,
            'status' => CollectionStatus::Published->value,
            'placement' => CollectionPlacement::Homepage->value,
            'rule_config' => ['preset' => 'new_arrivals'],
        ]);

        $service->addBook($admin, $collection, $pinnedBook);
        $service->togglePin($admin, $collection, $pinnedBook);
        $service->addBook($admin, $collection, $secondBook);

        // Rule A: Tạo & phát hành một sách mới KHÔNG tự động thay đổi danh sách hoặc thứ tự bộ sưu tập hiện có
        $brandNewBook = $this->createBookWithEdition(
            $admin,
            ['title' => 'Sách Mới Phát Hành Sau', 'slug' => 'sach-moi-phat-hanh-sau'],
            [],
            $author,
            $publisher,
        );

        $this->assertSame(
            [$pinnedBook->id, $secondBook->id],
            $collection->visibleItems()->pluck('book_id')->map(static fn ($id): int => (int) $id)->all()
        );
        $this->assertSame(0, $collection->pendingProposals()->count());

        // Rule E: Chuyển sách ĐANG GHIM từ published -> draft
        $pinnedBook->update(['status' => BookStatus::Draft->value]);

        // 1. Lập tức biến mất khỏi MỌI trang công khai (Trang chủ, Bộ sưu tập, Tác giả, NXB, Danh mục, Chi tiết sách)
        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee($pinnedBook->title)
            ->assertSee($secondBook->title);

        $this->get(route('storefront.collections.show', $collection->slug))
            ->assertOk()
            ->assertDontSee($pinnedBook->title)
            ->assertSee($secondBook->title);

        $this->get(route('storefront.authors.show', $author))
            ->assertOk()
            ->assertDontSee($pinnedBook->title)
            ->assertSee($secondBook->title);

        $this->get(route('storefront.publishers.show', $publisher))
            ->assertOk()
            ->assertDontSee($pinnedBook->title)
            ->assertSee($secondBook->title);

        $this->get(route('storefront.books.index', ['search' => $pinnedBook->title]))
            ->assertOk()
            ->assertSee('Chưa có đầu sách phù hợp')
            ->assertDontSee(route('storefront.books.show', $pinnedBook));

        $this->get(route('storefront.books.show', $pinnedBook))
            ->assertNotFound();

        // 2. Trong quản trị: vẫn giữ nguyên bản ghi thành viên, trạng thái ghim, thứ tự và hiển thị cảnh báo tiếng Việt
        $this->assertDatabaseHas('book_collection_items', [
            'book_collection_id' => $collection->id,
            'book_id' => $pinnedBook->id,
            'is_pinned' => true,
            'is_excluded' => false,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.collections.show', $collection))
            ->assertOk()
            ->assertSee($pinnedBook->title)
            ->assertSee('Không đủ điều kiện hiển thị công khai')
            ->assertSee('Tuyển chọn thông minh &amp; Làm mới danh sách', false)
            ->assertSee('Thông tin chi tiết &amp; Trạng thái phát hành', false)
            ->assertDontSee('&amp;amp;', false);

        // 3. Khôi phục lại trạng thái published -> tự động hiển thị đúng vị trí đã duyệt mà KHÔNG tạo đề xuất mới
        $pinnedBook->update(['status' => BookStatus::Published->value]);
        $this->assertSame(0, $collection->pendingProposals()->count());

        $this->get(route('storefront.collections.show', $collection->slug))
            ->assertOk()
            ->assertSee($pinnedBook->title)
            ->assertSee($secondBook->title);

        // Xác nhận sách mới chỉ được đưa vào sau khi quản trị viên chủ động Làm mới -> Phê duyệt
        $this->actingAs($admin)
            ->post(route('admin.collections.refresh', $collection))
            ->assertRedirect(route('admin.collections.show', $collection));

        $proposal = $collection->pendingProposals()->latest('id')->firstOrFail();
        $this->assertContains($brandNewBook->id, $proposal->proposed_book_ids);
        $this->assertSame($pinnedBook->id, $proposal->proposed_book_ids[0]);
    }
}
