# Đặc tả Kỹ thuật & Danh sách Kiểm tra Triển khai — Module 3: Customer-Facing Book Storefront

- **Mã phân hệ**: `003-customer-storefront`
- **Trạng thái**: Đang triển khai & Kiểm thử nghiệm thu
- **Cơ sở kiến trúc**: Hiến pháp dự án (`.specify/memory/constitution.md` v1.1.0), `AGENTS.md`, và Danh mục sách Module 2 đã nghiệm thu.

---

## 1. Phạm vi & Ranh giới Phân hệ (Scope & Boundaries)

### Trong phạm vi Module 3
1. **Trang chủ Hiệu sách Công khai (`GET /`)**:
   - Tái sử dụng `Storefront\HomeController` và `resources/views/welcome.blade.php` theo hệ thiết kế **Liquid White** (`#1E4D3B`, `#F5F5F7`, `#FFFFFF`).
   - Hiển thị dữ liệu thật từ CSDL cho các tác phẩm đã phát hành (`status = published`) có ít nhất một phiên bản đang bán (`active`):
     - Thanh tìm kiếm sách nổi bật.
     - Danh mục thể loại sách đang hoạt động (kèm số lượng tác phẩm đã phát hành).
     - Tác phẩm nổi bật (`is_featured = true`).
     - Ấn phẩm mới cập nhật.
   - Bảo toàn trạng thái rỗng trung thực (không bịa sách, không bịa giá/giảm giá/tồn kho/đánh giá) khi kho sách chưa có tác phẩm phát hành.
2. **Khám phá Danh mục, Tìm kiếm, Bộ lọc & Sắp xếp (`GET /sach`)**:
   - Tái sử dụng `Storefront\BookCatalogController@index` kết hợp `FilterStorefrontBooksRequest`.
   - Tìm kiếm theo tiêu đề tiếng Việt (chuẩn NFC) hoặc tiếng Anh, phụ đề, tên tác giả, mã ISBN (`isbn`, `isbn_10`), mã SKU.
   - Lọc theo thể loại cha và thể loại con (chọn thể loại cha tự động bao gồm các thể loại con trực thuộc).
   - Lọc theo ngôn ngữ (`vi`, `en`, `other`), định dạng phiên bản (`printed`, `ebook`), khoảng giá hợp lệ (`gia_tu`, `gia_den` nguyên VNĐ).
   - Sắp xếp theo: Mới cập nhật (`moi_nhat`), Giá thấp đến cao (`gia_thap`), Giá cao đến thấp (`gia_cao`), Tên sách A–Z (`ten_az`), Năm xuất bản (`nam_xb`).
   - Phân trang giữ nguyên toàn bộ tham số lọc (`withQueryString()`).
3. **Trang Chi tiết Tác phẩm & Chọn Phiên bản (`GET /sach/{book:slug}`)**:
   - Tái sử dụng `Storefront\BookCatalogController@show` và `resources/views/storefront/books/show.blade.php`.
   - Thư viện ảnh tương tác (ảnh bìa lớn + dải ảnh thu nhỏ chuyển ảnh mượt bằng Vanilla JS).
   - Hiển thị đầy đủ tác giả, nhà xuất bản, năm xuất bản, ngôn ngữ, thể loại, thẻ mô tả (`#tag`), tóm tắt và mô tả chi tiết.
   - Danh sách phiên bản đang mở bán (`BookEdition`) với lựa chọn phiên bản, thông số (SKU, ISBN, số trang, loại bìa / định dạng tệp eBook), giá bán VNĐ, giá gốc so sánh (chỉ khi có xác thực và lớn hơn giá bán), trạng thái tồn kho trung thực, nút đọc thử PDF công khai (`previewUrl()`), nút Thêm vào giỏ hàng và nút Yêu thích.
   - Sách liên quan cùng thể loại (chỉ lấy sách `published` có phiên bản `active`).
4. **Tủ sách Yêu thích / Wishlist (`/yeu-thich`)**:
   - Dành cho độc giả đã đăng nhập (`auth`, `account.active`); khách vãng lai được chuyển hướng tới `/dang-nhap`.
   - Thêm/bỏ/xem danh sách tác phẩm đã phát hành yêu thích, chống trùng lặp, tự động ẩn nếu sách chuyển về bản nháp.
   - Chuẩn bị migration `2026_11_24_100001_create_book_favorites_table.php` (chờ chủ dự án phê duyệt trước khi chạy trên `database/database.sqlite` thật; dịch vụ `WishlistService` tự động dùng bảng `book_favorites` khi đã migrate và fallback an toàn qua session nếu bảng chưa được áp dụng trên CSDL cục bộ).
5. **Giỏ hàng Phiên làm việc (Session-Based Shopping Cart — `/gio-hang`)**:
   - Lưu trữ trong session (`storefront.cart.items`), định danh chính xác theo **`BookEdition` (`book_edition_id`)**.
   - Các thao tác: Thêm phiên bản vào giỏ (`POST /gio-hang/them`), Xem giỏ hàng (`GET /gio-hang`), Cập nhật số lượng (`PATCH /gio-hang/cap-nhat/{edition}`), Xóa từng dòng (`DELETE /gio-hang/xoa/{edition}`), Làm trống giỏ hàng có xác nhận (`DELETE /gio-hang/lam-trong`).
   - **Tái xác thực máy chủ (Server-Side Revalidation)** trên mọi lượt đọc/ghi:
     - Kiểm tra sách cha `published` và phiên bản `active`.
     - Kiểm tra tồn kho thực tế (`stock_quantity > 0` với sách in; không cho phép đặt vượt tồn kho; eBook giới hạn số lượng `1` bản quyền/đơn).
     - Luôn lấy giá bán nguyên VNĐ (`price_vnd`) trực tiếp từ CSDL, không bao giờ tin giá từ client.
     - Tự động loại bỏ và thông báo nếu phiên bản trong session bị xóa, ngừng bán hoặc hết hàng.

### Ngoài phạm vi Module 3 (Không triển khai sớm)
- Không triển khai thanh toán, đặt hàng (Checkout / Order / Payment — thuộc Module 4).
- Không triển khai quản lý kho FIFO, phiếu nhập/xuất kho, nhà cung cấp hay gợi ý AI.

---

## 2. Danh sách Kiểm tra Triển khai (Implementation Checklist)

- [x] **Phase 1**: Kiểm toán mã nguồn storefront hiện có và lập đặc tả Module 3 (`specs/003-customer-storefront/spec.md`).
- [x] **Phase 2**: Hoàn thiện Trang chủ (`HomeController`, `welcome.blade.php`), thẻ sách dùng chung (`<x-storefront.book-card>`) và bộ lọc Danh mục công khai (`FilterStorefrontBooksRequest`, `BookCatalogController@index`, `storefront/books/index.blade.php`).
- [x] **Phase 3**: Hoàn thiện Trang chi tiết sách (`storefront/books/show.blade.php`, gallery Vanilla JS, chọn phiên bản, kiểm tra tồn kho, thêm vào giỏ, yêu thích, sách liên quan).
- [x] **Phase 4**: Triển khai Tủ sách Yêu thích (`WishlistService`, `WishlistController`, `storefront/wishlist/index.blade.php`, migration `book_favorites`).
- [x] **Phase 5**: Triển khai Giỏ hàng Session (`ShoppingCartService`, `ShoppingCartController`, `AddCartItemRequest`, `UpdateCartItemRequest`, `storefront/cart/index.blade.php`, đồng bộ badge & popover trên `layouts/storefront.blade.php`).
- [x] **Phase 6**: Kiểm thử PHPUnit toàn diện (`StorefrontModule3Test`), hồi quy toàn hệ thống, build Vite sản xuất và rà soát responsive `320px–1920px+` / `200% zoom`.

---

## 3. Quy tắc Nghiệp vụ Bắt buộc cho Bộ sưu tập Sách Thông minh (Module 3 Extension — Rules A–G)

- **Rule A — Không tự động làm mới**: Không bao giờ tự làm mới thành viên hoặc thứ tự bộ sưu tập khi tạo/phát hành sách mới, khi khởi động ứng dụng hoặc khi tải trang; không dùng scheduler/queue/job nền.
- **Rule B — Làm mới luôn tạo đề xuất chờ duyệt**: Nhấn **"Làm mới bộ sưu tập"** chỉ tính toán lại sách đủ điều kiện, hiển thị đối chiếu thêm mới / gỡ bỏ / đổi thứ tự, lưu `BookCollectionProposal` (`pending`) và thông báo tiếng Việt — không thay đổi danh sách đang lưu.
- **Rule C — Chỉ áp dụng khi Phê duyệt**: Chỉ khi quản trị viên nhấn **"Phê duyệt & Áp dụng"** mới cập nhật danh sách và thứ tự trong một giao dịch nguyên tử kèm `AuditLog`, bảo toàn sách ghim (`is_pinned`) và sách loại trừ (`is_excluded`).
- **Rule D — Không thay đổi âm thầm bộ sưu tập đã phát hành**: Mọi đề xuất AI hay làm mới quy tắc đều là đề xuất chờ duyệt, không bao giờ tự sửa đổi bộ sưu tập đang công khai.
- **Rule E — Sách bản nháp biến mất ngay lập tức trên cửa hàng**: Khi một sách (kể cả sách đã ghim) chuyển sang `draft`, nó lập tức bị ẩn trên mọi trang công khai (`/`, `/bo-suu-tap/{slug}`, `/tac-gia/{slug}`, `/nha-xuat-ban/{slug}`, `/sach`, `/sach/{slug}`), nhưng vẫn giữ nguyên bản ghi thành viên, thứ tự và trạng thái ghim trong quản trị kèm cảnh báo tiếng Việt rõ ràng; khi phát hành lại sẽ tự động hiển thị đúng vị trí đã duyệt trước đó mà không tạo đề xuất mới.
- **Rule F — Phủ sóng AuditLog đầy đủ**: Ghi nhận 1 bản ghi `AuditLog` chính xác cho mọi thao tác tạo, sửa, đổi thành viên, sắp xếp, tạo đề xuất, phê duyệt/từ chối, đổi trạng thái, ghim/loại trừ, xóa/lưu trữ — không trùng lặp, không ghi sai sự thật, không rò rỉ bí mật.
- **Rule G — Kiến trúc hiện hữu duy nhất**: Tái sử dụng `Book::published()`, `activeEditions()`, `CatalogPolicy`, `AuditLog`, `GeminiModelRouter` và `<x-storefront.book-card>`.
