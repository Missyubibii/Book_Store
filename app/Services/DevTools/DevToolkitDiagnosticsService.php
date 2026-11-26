<?php

declare(strict_types=1);

namespace App\Services\DevTools;

use App\Enums\RoleScope;
use App\Models\Book;
use App\Models\Branch;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ chẩn đoán chỉ đọc và sao lưu SQLite xác thực phục vụ công cụ phát triển hợp nhất (`php artisan bookstore:dev`).
 *
 * Bảo mật & Toàn vẹn:
 * - Tuyệt đối không tiết lộ mật khẩu, password hash, client secret, API key, token hay chuỗi kết nối nhạy cảm.
 * - Không tự đánh dấu tài khoản đã xác minh email (chỉ gửi lại thông báo xác minh chuẩn của Laravel).
 * - Không tự chạy migration, không bao giờ chạy `migrate:fresh`, `migrate:refresh` hay `db:wipe`.
 */
class DevToolkitDiagnosticsService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Liệt kê các tài khoản Super Admin hiện có kèm trạng thái hoạt động, xác minh và vai trò (chỉ đọc, không lộ bí mật).
     *
     * @return list<array{
     *     id: int,
     *     name: string,
     *     email: string,
     *     account_status: string,
     *     staff_access_status: string,
     *     email_verified: bool,
     *     is_effective_super_admin: bool,
     *     global_roles: list<string>
     * }>
     */
    public function inspectSuperAdmins(): array
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('roles') || ! Schema::hasTable('user_roles')) {
            return [];
        }

        $users = User::query()
            ->whereHas('roles', static function ($q): void {
                $q->where('code', 'super_admin')
                    ->where('scope', RoleScope::Global->value);
            })
            ->with('roles')
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($users as $user) {
            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'account_status' => $user->account_status?->label() ?? '—',
                'staff_access_status' => $user->staff_access_status?->label() ?? '—',
                'email_verified' => $user->hasVerifiedEmail(),
                'is_effective_super_admin' => $this->authorization->isEffectiveSuperAdmin($user),
                'global_roles' => $user->roles->pluck('name')->values()->all(),
            ];
        }

        return $rows;
    }

    /**
     * Chẩn đoán tình trạng xác minh email, tuyến đường xác minh và cấu hình Mail (không lộ mật khẩu SMTP).
     *
     * @return array{
     *     total_users: int,
     *     verified_users: int,
     *     unverified_users: int,
     *     routes: array<string, bool>,
     *     mail: array{mailer: string, host: string, port: string, from_address: string, credentials_configured: bool}
     * }
     */
    public function inspectAccountVerification(): array
    {
        $total = Schema::hasTable('users') ? User::query()->count() : 0;
        $verified = Schema::hasTable('users') ? User::query()->whereNotNull('email_verified_at')->count() : 0;

        $mailer = (string) config('mail.default', 'log');
        $host = (string) config("mail.mailers.{$mailer}.host", '');
        $port = (string) config("mail.mailers.{$mailer}.port", '');
        $username = (string) config("mail.mailers.{$mailer}.username", '');
        $password = (string) config("mail.mailers.{$mailer}.password", '');

        return [
            'total_users' => $total,
            'verified_users' => $verified,
            'unverified_users' => max(0, $total - $verified),
            'routes' => [
                'verification.notice' => Route::has('verification.notice'),
                'verification.verify' => Route::has('verification.verify'),
                'verification.send' => Route::has('verification.send'),
            ],
            'mail' => [
                'mailer' => $mailer,
                'host' => $host !== '' ? $host : '(Không áp dụng / cục bộ)',
                'port' => $port !== '' ? $port : '—',
                'from_address' => (string) config('mail.from.address', '—'),
                'credentials_configured' => $username !== '' && $password !== '',
            ],
        ];
    }

    /**
     * Gửi lại email xác minh chuẩn qua cơ chế thông báo sẵn có của ứng dụng (không tự đánh dấu đã xác minh).
     *
     * @return array{ok: bool, message: string}
     */
    public function resendVerificationEmail(string $email): array
    {
        $normalized = Str::lower(trim($email));
        if ($normalized === '' || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Địa chỉ email không hợp lệ.'];
        }

        $user = User::query()->where('email', $normalized)->first();
        if ($user === null) {
            return ['ok' => false, 'message' => "Không tìm thấy tài khoản nào với email \"{$normalized}\"."];
        }

        if ($user->hasVerifiedEmail()) {
            return ['ok' => false, 'message' => "Tài khoản \"{$normalized}\" đã được xác minh email trước đó."];
        }

        $user->sendEmailVerificationNotification();

        return ['ok' => true, 'message' => "Đã gửi lại email xác minh cho tài khoản \"{$normalized}\" qua kênh Mail cấu hình."];
    }

    /**
     * Chẩn đoán cấu hình Google OAuth, tuyến đường callback và thống kê liên kết tài khoản (không lộ secret/token).
     *
     * @return array{
     *     enabled: bool,
     *     client_id_configured: bool,
     *     client_secret_configured: bool,
     *     redirect_uri: string,
     *     routes: array<string, bool>,
     *     linked_accounts: int,
     *     google_only_accounts: int
     * }
     */
    public function inspectGoogleOAuth(): array
    {
        $clientId = trim((string) config('services.google.client_id', ''));
        $clientSecret = trim((string) config('services.google.client_secret', ''));
        $redirectUri = trim((string) config('services.google.redirect', ''));

        $linked = 0;
        $googleOnly = 0;
        if (Schema::hasTable('user_external_identities')) {
            $linked = (int) DB::table('user_external_identities')
                ->where('provider', 'google')
                ->count();
            $googleOnly = (int) User::query()
                ->whereNull('password')
                ->whereHas('externalIdentities', static fn ($q) => $q->where('provider', 'google'))
                ->count();
        }

        return [
            'enabled' => (bool) config('services.google.enabled', false),
            'client_id_configured' => $clientId !== '',
            'client_secret_configured' => $clientSecret !== '',
            'redirect_uri' => $redirectUri !== '' ? $redirectUri : '(Chưa cấu hình)',
            'routes' => [
                'auth.google.redirect' => Route::has('auth.google.redirect'),
                'auth.google.callback' => Route::has('auth.google.callback'),
            ],
            'linked_accounts' => $linked,
            'google_only_accounts' => $googleOnly,
        ];
    }

    /**
     * Kiểm tra chỉ đọc kết nối SQLite, tính toàn vẹn (`PRAGMA integrity_check`, `foreign_key_check`), migration và số liệu bảng chính.
     *
     * @return array{
     *     driver: string,
     *     database: string,
     *     integrity_check: string,
     *     foreign_key_errors: int,
     *     migrations_ran: int,
     *     counts: array<string, int>
     * }
     */
    public function inspectSqliteDatabase(): array
    {
        $driver = DB::connection()->getDriverName();
        $dbPath = $driver === 'sqlite'
            ? (string) config('database.connections.sqlite.database')
            : (string) config('database.default');

        $integrity = 'N/A';
        $fkErrors = 0;
        if ($driver === 'sqlite') {
            $res = DB::selectOne('PRAGMA integrity_check');
            $integrity = is_object($res) ? (string) (array_values((array) $res)[0] ?? 'unknown') : 'unknown';
            $fkErrors = count(DB::select('PRAGMA foreign_key_check'));
        }

        $migrationsRan = Schema::hasTable('migrations') ? (int) DB::table('migrations')->count() : 0;

        $counts = [];
        foreach (['users', 'branches', 'roles', 'permissions', 'audit_logs', 'books', 'book_editions', 'book_images'] as $table) {
            if (Schema::hasTable($table)) {
                $counts[$table] = (int) DB::table($table)->count();
            }
        }

        return [
            'driver' => $driver,
            'database' => $dbPath === ':memory:' ? ':memory:' : basename($dbPath),
            'integrity_check' => $integrity,
            'foreign_key_errors' => $fkErrors,
            'migrations_ran' => $migrationsRan,
            'counts' => $counts,
        ];
    }

    /**
     * Tạo bản sao lưu SQLite có dấu thời gian bằng `VACUUM INTO` và xác minh tính toàn vẹn ngay trên tệp sao lưu.
     *
     * @return array{ok: bool, path: ?string, size_bytes: int, integrity: string, fk_errors: int, message: string}
     */
    public function createVerifiedSqliteBackup(?string $backupDirectory = null, ?string $connectionName = null): array
    {
        $conn = $connectionName !== null ? DB::connection($connectionName) : DB::connection();
        if ($conn->getDriverName() !== 'sqlite') {
            return [
                'ok' => false,
                'path' => null,
                'size_bytes' => 0,
                'integrity' => 'N/A',
                'fk_errors' => 0,
                'message' => 'Chức năng sao lưu trực tiếp chỉ hỗ trợ kết nối SQLite.',
            ];
        }

        $dbPath = (string) $conn->getDatabaseName();
        if ($dbPath === ':memory:') {
            return [
                'ok' => false,
                'path' => null,
                'size_bytes' => 0,
                'integrity' => 'N/A',
                'fk_errors' => 0,
                'message' => 'Không thể sao lưu cơ sở dữ liệu SQLite `:memory:`.',
            ];
        }

        $dir = $backupDirectory ?? storage_path('app/private/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $filename = 'bookstore_backup_'.now()->format('Ymd_His').'.sqlite';
        $fullPath = rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$filename;
        $escaped = str_replace("'", "''", $fullPath);

        $conn->statement("VACUUM INTO '{$escaped}'");

        $pdo = new \PDO('sqlite:'.$fullPath);
        $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
        $fkErrors = count($pdo->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_ASSOC));
        $pdo = null;

        $size = is_file($fullPath) ? (int) filesize($fullPath) : 0;

        if ($integrity !== 'ok' || $fkErrors > 0) {
            return [
                'ok' => false,
                'path' => $fullPath,
                'size_bytes' => $size,
                'integrity' => $integrity,
                'fk_errors' => $fkErrors,
                'message' => "Bản sao lưu không đạt kiểm tra toàn vẹn (integrity={$integrity}, fk_errors={$fkErrors}).",
            ];
        }

        return [
            'ok' => true,
            'path' => $fullPath,
            'size_bytes' => $size,
            'integrity' => $integrity,
            'fk_errors' => $fkErrors,
            'message' => "Đã tạo bản sao lưu SQLite hợp lệ: {$filename} (".number_format($size, 0, ',', '.').' bytes).',
        ];
    }

    /**
     * Liệt kê các tệp sao lưu SQLite hiện có trong thư mục sao lưu nội bộ.
     *
     * @return list<array{name: string, size_bytes: int, modified_at: string}>
     */
    public function listSqliteBackups(?string $backupDirectory = null): array
    {
        $dir = $backupDirectory ?? storage_path('app/private/backups');
        if (! is_dir($dir)) {
            return [];
        }

        $files = glob(rtrim($dir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.sqlite') ?: [];
        rsort($files);

        $rows = [];
        foreach (array_slice($files, 0, 20) as $file) {
            $rows[] = [
                'name' => basename($file),
                'size_bytes' => (int) filesize($file),
                'modified_at' => date('d/m/Y H:i:s', (int) filemtime($file)),
            ];
        }

        return $rows;
    }
}
