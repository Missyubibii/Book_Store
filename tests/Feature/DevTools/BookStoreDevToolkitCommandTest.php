<?php

declare(strict_types=1);

namespace Tests\Feature\DevTools;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\DevTools\DevToolkitDiagnosticsService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện cổng dòng lệnh tương tác hợp nhất `php artisan bookstore:dev`:
 * cô lập Dev/Prod, điều hướng menu an toàn, bảo mật không lộ secret, xác nhận trước thao tác,
 * chẩn đoán Super Admin/Xác minh/Google OAuth/SQLite và sao lưu SQLite xác thực.
 */
class BookStoreDevToolkitCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
        ]);

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin Kiểm Thử',
            'email' => 'admin-dev@bookstore.local',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create(['user_id' => $this->superAdmin->id, 'role_id' => $role->id]);
    }

    public function test_production_and_disabled_local_block_unified_command_without_leaking_secrets(): void
    {
        // 1. Production luôn từ chối ngay cả khi cờ dev bị bật nhầm
        config(['app.env' => 'production', 'bookstore.dev_tools_enabled' => true]);
        $this->artisan('bookstore:dev')
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->doesntExpectOutputToContain('BOOKSTORE_DEV_TOOLS_ENABLED')
            ->assertFailed();

        // 2. Local khi tắt cờ dev: từ chối và hướng dẫn bật tạm thời trong PowerShell
        config(['app.env' => 'local', 'bookstore.dev_tools_enabled' => false]);
        $this->artisan('bookstore:dev')
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->expectsOutputToContain('BOOKSTORE_DEV_TOOLS_ENABLED="true"')
            ->assertFailed();
    }

    public function test_menu_navigation_read_only_diagnostics_and_privacy_redaction(): void
    {
        config([
            'services.google.enabled' => true,
            'services.google.client_id' => 'google-client-id-123',
            'services.google.client_secret' => 'SUPER_SECRET_GOOGLE_VALUE_XYZ',
            'mail.mailers.smtp.username' => 'mailer@example.com',
            'mail.mailers.smtp.password' => 'SUPER_SECRET_SMTP_PASS_999',
            'mail.default' => 'smtp',
        ]);

        $mainChoices = [
            '1. Quản lý tài khoản Super Admin',
            '2. Quản lý xác minh tài khoản',
            '3. Kiểm tra đăng nhập Google',
            '4. Quản lý Gemini AI',
            '5. Nhập sách hàng loạt — Python & AI',
            '6. Kiểm duyệt & phát hành sách hàng loạt',
            '7. Sửa chữa hình ảnh sách',
            '8. Kiểm tra và sửa dữ liệu',
            '9. Sao lưu và kiểm tra cơ sở dữ liệu',
            '0. Thoát',
        ];

        $this->artisan('bookstore:dev')
            // 1. Kiểm tra Super Admin (chỉ đọc)
            ->expectsChoice('Chọn phân hệ cần thao tác', '1. Quản lý tài khoản Super Admin', $mainChoices)
            ->expectsChoice('Quản lý tài khoản Super Admin', '1. Xem danh sách & trạng thái Super Admin (Chỉ đọc)', [
                '1. Xem danh sách & trạng thái Super Admin (Chỉ đọc)',
                '2. Khởi tạo Super Admin đầu tiên (bookstore:bootstrap-super-admin)',
                '3. Khôi phục mật khẩu Super Admin an toàn (bookstore:recover-super-admin)',
                '4. Kiểm toán định danh xác thực (bookstore:audit-auth-identities)',
                '0. Quay lại',
            ])
            ->expectsOutputToContain('admin-dev@bookstore.local')
            // 2. Kiểm tra Google OAuth (không được lộ GOOGLE_CLIENT_SECRET)
            ->expectsChoice('Chọn phân hệ cần thao tác', '3. Kiểm tra đăng nhập Google', $mainChoices)
            ->expectsChoice('Kiểm tra đăng nhập Google', '1. Chẩn đoán cấu hình OAuth, tuyến đường & tài khoản liên kết (Chỉ đọc)', [
                '1. Chẩn đoán cấu hình OAuth, tuyến đường & tài khoản liên kết (Chỉ đọc)',
                '2. Mở trình thiết lập Gmail SMTP & Google OAuth (bookstore:setup-google)',
                '0. Quay lại',
            ])
            ->expectsOutputToContain('Đã cấu hình (ẩn giá trị)')
            ->doesntExpectOutputToContain('SUPER_SECRET_GOOGLE_VALUE_XYZ')
            ->doesntExpectOutputToContain('SUPER_SECRET_SMTP_PASS_999')
            // 3. Thoát an toàn không thay đổi dữ liệu
            ->expectsChoice('Chọn phân hệ cần thao tác', '0. Thoát', $mainChoices)
            ->expectsOutputToContain('Đã thoát công cụ phát triển Book_Store.')
            ->assertSuccessful();
    }

    public function test_verification_resend_uses_native_notification_and_never_auto_verifies(): void
    {
        Notification::fake();

        $unverified = User::factory()->create([
            'email' => 'unverified-user@bookstore.local',
            'email_verified_at' => null,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $res = app(DevToolkitDiagnosticsService::class)->resendVerificationEmail($unverified->email);
        $this->assertTrue($res['ok']);
        Notification::assertSentTo($unverified, VerifyEmail::class);
        // Tuyệt đối không tự đánh dấu đã xác minh
        $this->assertNull($unverified->refresh()->email_verified_at);
    }

    public function test_import_menu_has_single_python_importer_entry_and_allows_back_navigation(): void
    {
        $mainChoices = [
            '1. Quản lý tài khoản Super Admin',
            '2. Quản lý xác minh tài khoản',
            '3. Kiểm tra đăng nhập Google',
            '4. Quản lý Gemini AI',
            '5. Nhập sách hàng loạt — Python & AI',
            '6. Kiểm duyệt & phát hành sách hàng loạt',
            '7. Sửa chữa hình ảnh sách',
            '8. Kiểm tra và sửa dữ liệu',
            '9. Sao lưu và kiểm tra cơ sở dữ liệu',
            '0. Thoát',
        ];

        $this->artisan('bookstore:dev')
            ->expectsChoice('Chọn phân hệ cần thao tác', '5. Nhập sách hàng loạt — Python & AI', $mainChoices)
            ->expectsChoice('Nhập sách hàng loạt — Python & AI', '0. Quay lại', [
                '1. Bắt đầu đợt nghiên cứu & nhập sách mới',
                '2. Tiếp tục từ checkpoint gần nhất (--resume)',
                '3. Chạy thử xem trước không ghi CSDL (--dry-run)',
                '0. Quay lại',
            ])
            ->expectsChoice('Chọn phân hệ cần thao tác', '0. Thoát', $mainChoices)
            ->assertSuccessful();
    }

    public function test_verified_sqlite_backup_and_listing_work_on_isolated_file(): void
    {
        $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bs_dev_backup_test_'.uniqid();
        $tmpDb = $tmpDir.DIRECTORY_SEPARATOR.'isolated.sqlite';
        $backupDir = $tmpDir.DIRECTORY_SEPARATOR.'backups';
        mkdir($backupDir, 0777, true);

        $pdo = new \PDO('sqlite:'.$tmpDb);
        $pdo->exec('CREATE TABLE sample_items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $pdo->exec("INSERT INTO sample_items (name) VALUES ('Book_Store OK')");
        $pdo = null;

        config([
            'database.connections.sqlite_backup_isolated' => [
                'driver' => 'sqlite',
                'database' => $tmpDb,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        try {
            $service = app(DevToolkitDiagnosticsService::class);
            $backup = $service->createVerifiedSqliteBackup($backupDir, 'sqlite_backup_isolated');

            $this->assertTrue($backup['ok']);
            $this->assertSame('ok', $backup['integrity']);
            $this->assertSame(0, $backup['fk_errors']);
            $this->assertNotNull($backup['path']);
            $this->assertFileExists((string) $backup['path']);

            $listed = $service->listSqliteBackups($backupDir);
            $this->assertCount(1, $listed);
            $this->assertStringStartsWith('bookstore_backup_', $listed[0]['name']);
        } finally {
            \Illuminate\Support\Facades\DB::purge('sqlite_backup_isolated');

            foreach (glob($backupDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($backupDir);
            @unlink($tmpDb);
            @rmdir($tmpDir);
        }
    }
}
