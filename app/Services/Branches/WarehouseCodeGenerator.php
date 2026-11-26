<?php

declare(strict_types=1);

namespace App\Services\Branches;

use App\Models\Branch;
use Illuminate\Validation\ValidationException;

/**
 * Dịch vụ sinh mã kho/chi nhánh bán lẻ tự động theo tỉnh/thành phố (ví dụ: `NA-0001`, `HN-0001`, `HCM-0001`, `DN-0001`).
 *
 * Luồng xử lý:
 * StoreBranchRequest / BranchAdministrationService::createRetailBranch()
 * -> WarehouseCodeGenerator::generateForProvince($provinceCode)
 * -> Kiểm tra mã tỉnh hợp lệ trong `config('vietnam_provinces')`
 * -> Tra cứu số thứ tự lớn nhất hiện có trong cùng giao dịch SQLite `BEGIN IMMEDIATE`
 * -> Sinh mã `{PREFIX}-{0001}` duy nhất, không ghi đè mã kho/chi nhánh cũ.
 */
class WarehouseCodeGenerator
{
    /**
     * Danh sách ánh xạ mã tỉnh/thành phố hợp lệ (`['NA' => 'Nghệ An', ...]`).
     *
     * @return array<string, string>
     */
    public function provinceOptions(): array
    {
        /** @var array<string, string> $map */
        $map = (array) config('vietnam_provinces', []);

        return $map;
    }

    /**
     * Kiểm tra mã tỉnh/thành phố có nằm trong bảng ánh xạ chuẩn hóa hay không.
     */
    public function isValidProvinceCode(?string $provinceCode): bool
    {
        if ($provinceCode === null || trim($provinceCode) === '') {
            return false;
        }

        $normalized = strtoupper(trim($provinceCode));

        return array_key_exists($normalized, $this->provinceOptions());
    }

    /**
     * Sinh mã kho/chi nhánh kế tiếp duy nhất theo tỉnh/thành phố đã xác thực.
     *
     * Phải được gọi bên trong giao dịch nguyên tử (SQLite `BEGIN IMMEDIATE` hoặc khóa tương đương)
     * để tránh xung đột sinh trùng mã khi có nhiều yêu cầu đồng thời.
     *
     * @throws ValidationException
     */
    public function generateForProvince(string $provinceCode): string
    {
        $prefix = strtoupper(trim($provinceCode));

        if (! $this->isValidProvinceCode($prefix)) {
            throw ValidationException::withMessages([
                'province_code' => 'Tỉnh/Thành phố được chọn không hợp lệ để sinh mã kho tự động.',
            ]);
        }

        $existingCodes = Branch::query()
            ->whereRaw('UPPER(code) LIKE ?', [$prefix.'-%'])
            ->pluck('code')
            ->all();

        $maxSequence = 0;
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d+)$/i';
        $taken = [];

        foreach ($existingCodes as $code) {
            $upper = strtoupper((string) $code);
            $taken[$upper] = true;
            if (preg_match($pattern, $upper, $matches) === 1) {
                $seq = (int) $matches[1];
                if ($seq > $maxSequence) {
                    $maxSequence = $seq;
                }
            }
        }

        $next = $maxSequence + 1;

        while (true) {
            $candidate = sprintf('%s-%04d', $prefix, $next);
            if (! isset($taken[$candidate]) && ! Branch::query()->whereRaw('UPPER(code) = ?', [$candidate])->exists()) {
                return $candidate;
            }
            $next++;
        }
    }
}
