<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Enums\BookStatus;
use App\Models\Book;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ quản lý Tủ sách Yêu thích (Wishlist / Favorites) của độc giả đã đăng nhập.
 *
 * Luồng xử lý:
 * Storefront\WishlistController -> WishlistService -> Bảng `book_favorites` (hoặc fallback session an toàn nếu chưa chạy migration)
 *
 * Quy tắc nghiệp vụ & bảo mật:
 * - Chỉ cho phép thêm tác phẩm đang phát hành công khai (`status = published`) có ít nhất một phiên bản đang bán (`active`).
 * - Chống trùng lặp tuyệt đối theo cặp `(user_id, book_id)`.
 * - Tự động ẩn các tác phẩm bị gỡ phát hành khỏi danh sách yêu thích công khai.
 */
class WishlistService
{
    /**
     * Thêm một tác phẩm đã phát hành vào danh sách yêu thích của người dùng (idempotent, chống trùng lặp).
     */
    public function add(User $user, Book $book): bool
    {
        if ($book->status !== BookStatus::Published || ! $book->activeEditions()->exists()) {
            abort(404);
        }

        if ($this->hasPersistentTable()) {
            DB::transaction(static function () use ($user, $book): void {
                $exists = DB::table('book_favorites')
                    ->where('user_id', $user->id)
                    ->where('book_id', $book->id)
                    ->exists();

                if (! $exists) {
                    DB::table('book_favorites')->insert([
                        'user_id' => $user->id,
                        'book_id' => $book->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });

            return true;
        }

        $ids = $this->sessionFavoriteIds($user);
        if (! in_array($book->id, $ids, true)) {
            $ids[] = $book->id;
            session()->put($this->sessionKey($user), array_values(array_unique($ids)));
        }

        return true;
    }

    /**
     * Xóa một tác phẩm khỏi danh sách yêu thích của người dùng.
     */
    public function remove(User $user, Book $book): void
    {
        if ($this->hasPersistentTable()) {
            DB::transaction(static function () use ($user, $book): void {
                DB::table('book_favorites')
                    ->where('user_id', $user->id)
                    ->where('book_id', $book->id)
                    ->delete();
            });

            return;
        }

        $ids = array_values(array_filter(
            $this->sessionFavoriteIds($user),
            static fn (int $id): bool => $id !== $book->id,
        ));
        session()->put($this->sessionKey($user), $ids);
    }

    /**
     * Kiểm tra người dùng hiện tại đã lưu tác phẩm này vào yêu thích hay chưa.
     */
    public function isFavorited(?User $user, Book $book): bool
    {
        if ($user === null) {
            return false;
        }

        return in_array($book->id, $this->favoriteBookIds($user), true);
    }

    /**
     * Lấy danh sách ID các tác phẩm yêu thích của người dùng.
     *
     * @return list<int>
     */
    public function favoriteBookIds(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        if ($this->hasPersistentTable()) {
            return DB::table('book_favorites')
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->pluck('book_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        return $this->sessionFavoriteIds($user);
    }

    /**
     * Lấy danh sách đầy đủ các tác phẩm đã phát hành trong tủ sách yêu thích của người dùng (eager loading, không N+1).
     *
     * @return Collection<int, Book>
     */
    public function listFavorites(User $user): Collection
    {
        $ids = $this->favoriteBookIds($user);
        if ($ids === []) {
            return new Collection();
        }

        return Book::query()
            ->published()
            ->whereIn('id', $ids)
            ->whereHas('activeEditions')
            ->with(['publisher', 'categories', 'authors', 'activeEditions'])
            ->get()
            ->sortBy(static fn (Book $b): int => (int) array_search($b->id, $ids, true))
            ->values();
    }

    private function hasPersistentTable(): bool
    {
        return Schema::hasTable('book_favorites');
    }

    private function sessionKey(User $user): string
    {
        return 'storefront.wishlist.user_'.$user->id;
    }

    /**
     * @return list<int>
     */
    private function sessionFavoriteIds(User $user): array
    {
        $raw = (array) session()->get($this->sessionKey($user), []);

        return array_values(array_unique(array_map('intval', array_filter($raw))));
    }
}
