<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DevTools\DevToolkitDiagnosticsService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cổng điều khiển dòng lệnh tương tác hợp nhất cho toàn bộ công cụ phát triển và bảo trì Book_Store (`php artisan bookstore:dev`).
 *
 * Luồng xử lý:
 * `php artisan bookstore:dev` -> Kiểm tra cổng `DeveloperToolsGate::isEnabled()` (từ chối tuyệt đối trong Production)
 * -> Hiển thị menu tương tác 100% tiếng Việt (8 phân hệ + Thoát)
 * -> Điều phối trực tiếp tới các lệnh Artisan hiện có (`bookstore:bootstrap-super-admin`, `bookstore:recover-super-admin`,
 *    `bookstore:audit-auth-identities`, `bookstore:setup-google`, `bookstore:ai:doctor`, `bookstore:setup-ai`,
 *    `bookstore:books:auto-fill`, `bookstore:books:repair-media`, `bookstore:catalog:normalize-unicode`,
 *    `bookstore:catalog:verify-portability`) và dịch vụ `DevToolkitDiagnosticsService`.
 *
 * Quy tắc bảo mật:
 * - Không nhân bản nghiệp vụ; mọi lệnh độc lập vẫn chạy bình thường.
 * - Không bao giờ lộ mật khẩu, API key, client secret hay chạy ghi CSDL thật khi chưa có xác nhận tường minh.
 */
class BookStoreDevToolkitCommand extends Command
{
    protected $signature = 'bookstore:dev';

    protected $description = 'Mở trình đơn tương tác tiếng Việt hợp nhất toàn bộ công cụ phát triển và bảo trì Book_Store (chỉ chạy ở môi trường Local Dev).';

    public function handle(DevToolkitDiagnosticsService $diagnostics): int
    {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Công cụ phát triển Book_Store hiện đang bị vô hiệu hóa.');
            if (strtolower((string) config('app.env')) === 'local') {
                $this->line('Để bật tạm thời trong phiên PowerShell cục bộ:');
                $this->line('  $env:BOOKSTORE_DEV_TOOLS_ENABLED="true"; php artisan bookstore:dev');
            }

            return self::FAILURE;
        }

        $mainChoices = [
            '1' => '1. Quản lý tài khoản Super Admin',
            '2' => '2. Quản lý xác minh tài khoản',
            '3' => '3. Kiểm tra đăng nhập Google',
            '4' => '4. Quản lý Gemini AI',
            '5' => '5. Tự động nhập sách',
            '6' => '6. Sửa chữa hình ảnh sách',
            '7' => '7. Kiểm tra và sửa dữ liệu',
            '8' => '8. Sao lưu và kiểm tra cơ sở dữ liệu',
            '0' => '0. Thoát',
        ];

        while (true) {
            $this->newLine();
            $this->line('======================================================================');
            $this->info('  BOOK_STORE — CÔNG CỤ PHÁT TRIỂN');
            $this->line('======================================================================');

            $selected = (string) $this->choice('Chọn phân hệ cần thao tác', array_values($mainChoices), '0. Thoát');

            if (str_starts_with($selected, '0.')) {
                $this->info('Đã thoát công cụ phát triển Book_Store.');

                return self::SUCCESS;
            }

            try {
                if (str_starts_with($selected, '1.')) {
                    $this->handleSuperAdminMenu($diagnostics);
                } elseif (str_starts_with($selected, '2.')) {
                    $this->handleVerificationMenu($diagnostics);
                } elseif (str_starts_with($selected, '3.')) {
                    $this->handleGoogleOAuthMenu($diagnostics);
                } elseif (str_starts_with($selected, '4.')) {
                    $this->handleGeminiAiMenu();
                } elseif (str_starts_with($selected, '5.')) {
                    $this->handleBookImportMenu();
                } elseif (str_starts_with($selected, '6.')) {
                    $this->handleBookMediaRepairMenu();
                } elseif (str_starts_with($selected, '7.')) {
                    $this->handleCatalogMaintenanceMenu();
                } elseif (str_starts_with($selected, '8.')) {
                    $this->handleDatabaseMenu($diagnostics);
                }
            } catch (Throwable $exception) {
                $this->error('Thao tác gặp lỗi: '.$exception->getMessage());
            }
        }
    }

    /**
     * 1. Phân hệ Quản lý tài khoản Super Admin (bảo toàn RBAC & chống xóa Super Admin cuối cùng).
     */
    private function handleSuperAdminMenu(DevToolkitDiagnosticsService $diagnostics): void
    {
        $action = (string) $this->choice('Quản lý tài khoản Super Admin', [
            '1. Xem danh sách & trạng thái Super Admin (Chỉ đọc)',
            '2. Khởi tạo Super Admin đầu tiên (bookstore:bootstrap-super-admin)',
            '3. Khôi phục mật khẩu Super Admin an toàn (bookstore:recover-super-admin)',
            '4. Kiểm toán định danh xác thực (bookstore:audit-auth-identities)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $admins = $diagnostics->inspectSuperAdmins();
            if ($admins === []) {
                $this->warn('Chưa có tài khoản Super Admin nào trong hệ thống.');

                return;
            }
            $this->table(
                ['ID', 'Họ tên', 'Email', 'Trạng thái TK', 'Nhân sự', 'Email xác minh', 'Hiệu lực'],
                array_map(static fn (array $a): array => [
                    '#'.$a['id'],
                    $a['name'],
                    $a['email'],
                    $a['account_status'],
                    $a['staff_access_status'],
                    $a['email_verified'] ? 'Đã xác minh' : 'Chưa xác minh',
                    $a['is_effective_super_admin'] ? 'Hiệu lực' : 'Không hiệu lực',
                ], $admins),
            );
        } elseif (str_starts_with($action, '2.')) {
            if ($this->confirm('Mở trình khởi tạo Super Admin đầu tiên (chỉ chạy khi hệ thống chưa có Super Admin)?', false)) {
                $this->call('bookstore:bootstrap-super-admin');
            }
        } elseif (str_starts_with($action, '3.')) {
            $this->warn('Lưu ý bảo mật: Yêu cầu tệp mã một lần storage/framework/super_admin_recovery.token.');
            if ($this->confirm('Tiếp tục quy trình khôi phục mật khẩu Super Admin?', false)) {
                $this->call('bookstore:recover-super-admin');
            }
        } elseif (str_starts_with($action, '4.')) {
            $this->call('bookstore:audit-auth-identities');
        }
    }

    /**
     * 2. Phân hệ Quản lý xác minh tài khoản (không bao giờ tự đánh dấu đã xác minh để vượt qua luồng chuẩn).
     */
    private function handleVerificationMenu(DevToolkitDiagnosticsService $diagnostics): void
    {
        $action = (string) $this->choice('Quản lý xác minh tài khoản', [
            '1. Kiểm tra trạng thái xác minh & cấu hình Mail (Chỉ đọc)',
            '2. Gửi lại email xác minh cho một tài khoản (Thao tác gửi Mail)',
            '3. Kiểm toán định danh tài khoản (Chỉ đọc)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $info = $diagnostics->inspectAccountVerification();
            $this->table(
                ['Hạng mục', 'Giá trị'],
                [
                    ['Tổng số tài khoản', (string) $info['total_users']],
                    ['Đã xác minh email', (string) $info['verified_users']],
                    ['Chưa xác minh email', (string) $info['unverified_users']],
                    ['Tuyến đường xác minh (notice / verify / send)', implode(' / ', array_map(static fn (bool $ok): string => $ok ? 'OK' : 'Thiếu', $info['routes']))],
                    ['Kênh gửi Mail (MAIL_MAILER)', $info['mail']['mailer']],
                    ['Máy chủ SMTP', $info['mail']['host'].':'.$info['mail']['port']],
                    ['Email gửi đi (MAIL_FROM_ADDRESS)', $info['mail']['from_address']],
                    ['Thông tin đăng nhập SMTP', $info['mail']['credentials_configured'] ? 'Đã cấu hình (đã che bí mật)' : 'Chưa cấu hình'],
                ],
            );
        } elseif (str_starts_with($action, '2.')) {
            $email = trim((string) $this->ask('Nhập địa chỉ email tài khoản cần gửi lại liên kết xác minh'));
            if ($email === '') {
                $this->warn('Đã hủy thao tác do bỏ trống email.');

                return;
            }
            if ($this->confirm("Xác nhận gửi lại email xác minh tới \"{$email}\" qua hệ thống Mail hiện tại?", false)) {
                $res = $diagnostics->resendVerificationEmail($email);
                $res['ok'] ? $this->info($res['message']) : $this->error($res['message']);
            }
        } elseif (str_starts_with($action, '3.')) {
            $this->call('bookstore:audit-auth-identities');
        }
    }

    /**
     * 3. Phân hệ Kiểm tra đăng nhập Google OAuth (không lộ client secret / token).
     */
    private function handleGoogleOAuthMenu(DevToolkitDiagnosticsService $diagnostics): void
    {
        $action = (string) $this->choice('Kiểm tra đăng nhập Google', [
            '1. Chẩn đoán cấu hình OAuth, tuyến đường & tài khoản liên kết (Chỉ đọc)',
            '2. Mở trình thiết lập Gmail SMTP & Google OAuth (bookstore:setup-google)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $info = $diagnostics->inspectGoogleOAuth();
            $this->table(
                ['Hạng mục Google OAuth', 'Trạng thái'],
                [
                    ['Kích hoạt Google OAuth', $info['enabled'] ? 'Đang bật' : 'Đang tắt'],
                    ['GOOGLE_CLIENT_ID', $info['client_id_configured'] ? 'Đã cấu hình' : 'Chưa cấu hình'],
                    ['GOOGLE_CLIENT_SECRET', $info['client_secret_configured'] ? 'Đã cấu hình (ẩn giá trị)' : 'Chưa cấu hình'],
                    ['Redirect URI', $info['redirect_uri']],
                    ['Tuyến đường (redirect / callback)', ($info['routes']['auth.google.redirect'] ? 'OK' : 'Thiếu').' / '.($info['routes']['auth.google.callback'] ? 'OK' : 'Thiếu')],
                    ['Tài khoản đã liên kết Google (theo sub ổn định)', (string) $info['linked_accounts']],
                    ['Tài khoản đăng nhập thuần Google', (string) $info['google_only_accounts']],
                ],
            );
        } elseif (str_starts_with($action, '2.')) {
            if ($this->confirm('Mở trình cấu hình tương tác Google OAuth & Gmail SMTP?', false)) {
                $this->call('bookstore:setup-google');
            }
        }
    }

    /**
     * 4. Phân hệ Quản lý Gemini AI (tái sử dụng `bookstore:ai:doctor` và `bookstore:setup-ai`, không lộ API key).
     */
    private function handleGeminiAiMenu(): void
    {
        $action = (string) $this->choice('Quản lý Gemini AI', [
            '1. Chẩn đoán kết nối, khám phá mô hình & kiểm tra fallback (bookstore:ai:doctor)',
            '2. Mở trình thiết lập mô hình Gemini AI (bookstore:setup-ai)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $this->call('bookstore:ai:doctor');
        } elseif (str_starts_with($action, '2.')) {
            if ($this->confirm('Mở trình thiết lập cấu hình Gemini AI tương tác?', false)) {
                $this->call('bookstore:setup-ai');
            }
        }
    }

    /**
     * 5. Phân hệ Tự động nhập sách (pipeline Plan-First -> Nghiên cứu sâu -> Cổng 5 ảnh -> Bản nháp).
     */
    private function handleBookImportMenu(): void
    {
        $actionChoice = (string) $this->choice('Tự động nhập sách (Plan-First)', [
            '1. Xem trước danh sách ứng viên (Phase A — không ghi CSDL)',
            '2. Bắt đầu nhập sách thực tế (Nghiên cứu sâu -> Cổng chất lượng ảnh -> Bản nháp)',
            '3. Tiếp tục đợt nhập bị gián đoạn từ checkpoint (--resume)',
            '4. Chạy thử toàn quy trình (DRY-RUN)',
            '0. Quay lại',
        ], '1. Xem trước danh sách ứng viên (Phase A — không ghi CSDL)');

        if (str_starts_with($actionChoice, '0.')) {
            return;
        }

        $planOnly = str_starts_with($actionChoice, '1.');
        $resume = str_starts_with($actionChoice, '3.');
        $dryRun = str_starts_with($actionChoice, '4.');

        $countChoice = (string) $this->choice('Chọn số lượng sách mới mục tiêu', [
            '1', '5', '10', '25', '50', '150', 'Nhập số tùy chỉnh (1..150)', 'Quay lại',
        ], '5');

        if ($countChoice === 'Quay lại') {
            return;
        }

        $limit = $countChoice === 'Nhập số tùy chỉnh (1..150)'
            ? (int) $this->ask('Nhập số lượng sách (1..150)', '5')
            : (int) $countChoice;

        if ($limit < 1 || $limit > 150) {
            $this->error('Số lượng sách phải nằm trong khoảng từ 1 đến 150.');

            return;
        }

        $langChoice = (string) $this->choice('Chọn ngôn ngữ sách thu thập', [
            'Tất cả (Tiếng Việt và Tiếng Anh)',
            'Chỉ Tiếng Việt (vi)',
            'Chỉ Tiếng Anh (en)',
        ], 'Tất cả (Tiếng Việt và Tiếng Anh)');
        $langCode = str_contains($langChoice, '(vi)') ? 'vi' : (str_contains($langChoice, '(en)') ? 'en' : 'all');

        $profileChoice = (string) $this->choice('Chọn hồ sơ chất lượng hình ảnh', [
            'Chặt chẽ — tối thiểu 5 ảnh thật khác biệt (Mặc định)',
            'Linh hoạt — tối thiểu 1 ảnh bìa thật',
        ], 'Chặt chẽ — tối thiểu 5 ảnh thật khác biệt (Mặc định)');
        $profileCode = str_starts_with($profileChoice, 'Chặt chẽ') ? 'strict' : 'relaxed';

        $aiChoice = (string) $this->choice('Làm giàu mô tả bằng Gemini AI?', ['Tắt (Khuyến nghị, nhanh & ổn định)', 'Bật'], 'Tắt (Khuyến nghị, nhanh & ổn định)');
        $withoutAi = str_starts_with($aiChoice, 'Tắt');

        $this->newLine();
        $this->info('THÔNG TIN ĐỢT NHẬP (PLAN-FIRST)');
        $this->line("  Hành động: {$actionChoice}");
        $this->line("  Số lượng mục tiêu: {$limit} sách");
        $this->line("  Ngôn ngữ: {$langChoice}");
        $this->line("  Hồ sơ ảnh: {$profileChoice}");
        $this->line('  Gemini: '.($withoutAi ? 'Tắt' : 'Bật'));
        $this->line('  Trạng thái lưu: '.($planOnly || $dryRun ? 'Không ghi CSDL' : 'Bản nháp (tồn kho ban đầu = 0)'));
        $this->newLine();

        if (! $this->confirm('Xác nhận thực thi với cấu hình trên?', false)) {
            $this->warn('Đã hủy đợt nhập sách.');

            return;
        }

        $params = [
            '--limit' => $limit,
            '--lang' => $langCode,
            '--profile' => $profileCode,
        ];
        if ($withoutAi) {
            $params['--without-ai'] = true;
        }
        if ($planOnly) {
            $params['--plan-only'] = true;
        }
        if ($dryRun) {
            $params['--dry-run'] = true;
        }
        if ($resume) {
            $params['--resume'] = true;
        }

        $this->call('bookstore:books:auto-fill', $params);
    }

    /**
     * 6. Phân hệ Sửa chữa hình ảnh sách (tái sử dụng `bookstore:books:repair-media`, mặc định DRY-RUN).
     */
    private function handleBookMediaRepairMenu(): void
    {
        $scopeChoice = (string) $this->choice('Sửa chữa hình ảnh sách', [
            '1. Kiểm tra / sửa ảnh cho một sách theo ID',
            '2. Quét và sửa ảnh cho các sách đang thiếu ảnh bìa',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($scopeChoice, '0.')) {
            return;
        }

        $params = [];
        if (str_starts_with($scopeChoice, '1.')) {
            $bookId = (int) $this->ask('Nhập ID sách cần kiểm tra/sửa ảnh', '1');
            if ($bookId <= 0) {
                $this->error('ID sách phải là số nguyên dương.');

                return;
            }
            $params['--book'] = $bookId;
        } else {
            $params['--missing'] = true;
            $limit = max(1, min(150, (int) $this->ask('Số lượng sách tối đa cần quét (1..150)', '10')));
            $params['--limit'] = $limit;
            if ($this->confirm('Tiếp tục từ điểm dừng (--resume)?', false)) {
                $params['--resume'] = true;
            }
        }

        $modeChoice = (string) $this->choice('Chọn chế độ', [
            'Chạy thử xem trước (DRY-RUN)',
            'Áp dụng tải và gắn ảnh thực tế (--apply)',
        ], 'Chạy thử xem trước (DRY-RUN)');

        $apply = str_starts_with($modeChoice, 'Áp dụng');
        if ($apply) {
            if (! $this->confirm('Xác nhận tải ảnh thật và cập nhật thư viện ảnh vào CSDL?', false)) {
                $this->warn('Đã hủy thao tác sửa chữa hình ảnh.');

                return;
            }
            $params['--apply'] = true;
        } else {
            $params['--dry-run'] = true;
        }

        $this->call('bookstore:books:repair-media', $params);
    }

    /**
     * 7. Phân hệ Kiểm tra và sửa dữ liệu danh mục (tái sử dụng `verify-portability` & `normalize-unicode`).
     */
    private function handleCatalogMaintenanceMenu(): void
    {
        $action = (string) $this->choice('Kiểm tra và sửa dữ liệu danh mục', [
            '1. Kiểm tra tính di động, tệp ảnh/PDF và chuẩn Unicode (Chỉ đọc)',
            '2. Xem trước chuẩn hóa tiếng Việt Unicode NFC (DRY-RUN)',
            '3. Áp dụng chuẩn hóa Unicode NFC (Tự sao lưu SQLite trước khi sửa)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $this->call('bookstore:catalog:verify-portability');
        } elseif (str_starts_with($action, '2.')) {
            $this->call('bookstore:catalog:normalize-unicode');
        } elseif (str_starts_with($action, '3.')) {
            if ($this->confirm('Xác nhận chạy chuẩn hóa Unicode NFC thực tế (sẽ tự tạo bản sao lưu SQLite trước khi ghi)?', false)) {
                $this->call('bookstore:catalog:normalize-unicode', ['--apply' => true]);
            }
        }
    }

    /**
     * 8. Phân hệ Sao lưu và kiểm tra cơ sở dữ liệu SQLite (không bao giờ tự chạy migration hay lệnh xóa dữ liệu).
     */
    private function handleDatabaseMenu(DevToolkitDiagnosticsService $diagnostics): void
    {
        $action = (string) $this->choice('Sao lưu và kiểm tra cơ sở dữ liệu', [
            '1. Kiểm tra kết nối, PRAGMA integrity_check, khóa ngoại & số liệu bảng (Chỉ đọc)',
            '2. Xem trạng thái migration hiện tại (Chỉ đọc)',
            '3. Tạo bản sao lưu SQLite mới có xác minh toàn vẹn',
            '4. Xem danh sách các bản sao lưu hiện có (Chỉ đọc)',
            '0. Quay lại',
        ], '0. Quay lại');

        if (str_starts_with($action, '1.')) {
            $info = $diagnostics->inspectSqliteDatabase();
            $rows = [
                ['Trình điều khiển / CSDL', "{$info['driver']} ({$info['database']})"],
                ['PRAGMA integrity_check', $info['integrity_check']],
                ['PRAGMA foreign_key_check', $info['foreign_key_errors'] === 0 ? '0 lỗi' : $info['foreign_key_errors'].' lỗi'],
                ['Số migration đã chạy', (string) $info['migrations_ran']],
            ];
            foreach ($info['counts'] as $tbl => $cnt) {
                $rows[] = ["Số bản ghi bảng `{$tbl}`", (string) $cnt];
            }
            $this->table(['Hạng mục CSDL', 'Kết quả'], $rows);
        } elseif (str_starts_with($action, '2.')) {
            $this->call('migrate:status');
        } elseif (str_starts_with($action, '3.')) {
            if ($this->confirm('Xác nhận tạo bản sao lưu SQLite mới vào storage/app/private/backups/?', true)) {
                $backup = $diagnostics->createVerifiedSqliteBackup();
                $backup['ok'] ? $this->info($backup['message']) : $this->error($backup['message']);
            }
        } elseif (str_starts_with($action, '4.')) {
            $backups = $diagnostics->listSqliteBackups();
            if ($backups === []) {
                $this->warn('Chưa có bản sao lưu SQLite nào trong storage/app/private/backups/.');

                return;
            }
            $this->table(
                ['Tên tệp sao lưu', 'Dung lượng (bytes)', 'Thời gian tạo'],
                array_map(static fn (array $b): array => [
                    $b['name'],
                    number_format($b['size_bytes'], 0, ',', '.'),
                    $b['modified_at'],
                ], $backups),
            );
        }
    }
}
