<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DevTools\DevToolkitDiagnosticsService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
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
            '5' => '5. Nhập sách hàng loạt — Python & AI',
            '6' => '6. Kiểm duyệt & phát hành sách hàng loạt',
            '7' => '7. Sửa chữa hình ảnh sách',
            '8' => '8. Kiểm tra và sửa dữ liệu',
            '9' => '9. Sao lưu và kiểm tra cơ sở dữ liệu',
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
                    $this->launchPythonBulkBookImporter();
                } elseif (str_starts_with($selected, '6.')) {
                    $this->call('bookstore:books:bulk-publish');
                } elseif (str_starts_with($selected, '7.')) {
                    $this->handleBookMediaRepairMenu();
                } elseif (str_starts_with($selected, '8.')) {
                    $this->handleCatalogMaintenanceMenu();
                } elseif (str_starts_with($selected, '9.')) {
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
     * 5. Phân hệ Nhập sách hàng loạt chính thức duy nhất — khởi chạy trực tiếp CLI Python (`tools/book_importer`).
     */
    private function launchPythonBulkBookImporter(): void
    {
        $toolDir = base_path('tools/book_importer');
        $venvPython = PHP_OS_FAMILY === 'Windows'
            ? $toolDir.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'Scripts'.DIRECTORY_SEPARATOR.'python.exe'
            : $toolDir.DIRECTORY_SEPARATOR.'.venv'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'python';
        $pythonBin = is_file($venvPython) ? $venvPython : (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');

        $modeChoice = (string) $this->choice('Nhập sách hàng loạt — Python & AI', [
            '1. Bắt đầu đợt nghiên cứu & nhập sách mới',
            '2. Tiếp tục từ checkpoint gần nhất (--resume)',
            '3. Chạy thử xem trước không ghi CSDL (--dry-run)',
            '0. Quay lại',
        ], '1. Bắt đầu đợt nghiên cứu & nhập sách mới');

        if (str_starts_with($modeChoice, '0.')) {
            return;
        }

        $cmd = [$pythonBin, '-u', '-m', 'book_importer'];
        if (str_starts_with($modeChoice, '2.')) {
            $cmd[] = '--resume';
        } elseif (str_starts_with($modeChoice, '3.')) {
            $cmd[] = '--dry-run';
        }

        $env = array_merge($_ENV, [
            'PYTHONPATH' => $toolDir,
            'PYTHONUNBUFFERED' => '1',
            'APP_ENV' => (string) config('app.env', 'local'),
            'BOOKSTORE_DEV_TOOLS_ENABLED' => DeveloperToolsGate::isEnabled() ? 'true' : 'false',
        ]);

        $process = new Process($cmd, base_path(), $env);
        $process->setTimeout(null);
        $process->setIdleTimeout(null);

        if (Process::isTtySupported()) {
            $process->setTty(true);
            $process->run();
        } else {
            $process->run(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });
        }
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
