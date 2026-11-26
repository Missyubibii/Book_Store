<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Nhà xuất bản phát hành tác phẩm sách.
 *
 * Quy tắc nghiệp vụ:
 * - Nhà xuất bản là đơn vị xuất bản nội dung, tách biệt hoàn toàn với nhà cung cấp hàng hóa và chi nhánh Book_Store.
 */
class Publisher extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'website',
        'address',
        'description',
    ];

    /**
     * Danh sách tác phẩm thuộc nhà xuất bản này.
     */
    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }
}
