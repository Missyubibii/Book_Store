<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Publisher;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeder dữ liệu mẫu trình diễn (Demonstration Data) cho phân hệ Danh mục sách.
 *
 * Phân loại dữ liệu:
 * - Dữ liệu trình diễn minh họa (Demonstration Data) — chỉ chạy thủ công khi chủ dự án phê duyệt:
 *   `php artisan db:seed --class=CatalogDemoSeeder`
 * - KHÔNG được gọi tự động từ `DatabaseSeeder` và KHÔNG chứa nội dung có bản quyền hay tệp eBook trái phép.
 * - Đảm bảo tính idempotent (chạy lại nhiều lần không tạo bản ghi trùng lặp).
 */
class CatalogDemoSeeder extends Seeder
{
    /**
     * Khởi tạo bộ dữ liệu mẫu gồm thể loại, tác giả, nhà xuất bản và 7 tác phẩm (6 phát hành + 1 bản nháp).
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $categories = $this->seedCategories();
            $authors = $this->seedAuthors();
            $publishers = $this->seedPublishers();
            $this->seedBooksAndEditions($categories, $authors, $publishers);
        });
    }

    /**
     * Khởi tạo cây thể loại mẫu (gồm cả quan hệ cha-con).
     *
     * @return array<string, BookCategory>
     */
    private function seedCategories(): array
    {
        $vanHoc = BookCategory::query()->updateOrCreate(
            ['slug' => 'van-hoc'],
            [
                'name' => 'Văn học',
                'parent_id' => null,
                'description' => 'Tuyển tập tản văn, truyện ngắn và tiểu thuyết dành cho độc giả Việt Nam.',
                'is_active' => true,
                'sort_order' => 1,
            ],
        );

        $vanHocVn = BookCategory::query()->updateOrCreate(
            ['slug' => 'van-hoc-viet-nam'],
            [
                'name' => 'Văn học Việt Nam',
                'parent_id' => $vanHoc->id,
                'description' => 'Các tác phẩm văn học sáng tác bởi tác giả Việt Nam.',
                'is_active' => true,
                'sort_order' => 2,
            ],
        );

        $kinhTe = BookCategory::query()->updateOrCreate(
            ['slug' => 'kinh-te-quan-tri'],
            [
                'name' => 'Kinh tế & Quản trị',
                'parent_id' => null,
                'description' => 'Kiến thức quản trị doanh nghiệp, vận hành bán lẻ và chuỗi cung ứng.',
                'is_active' => true,
                'sort_order' => 3,
            ],
        );

        $congNghe = BookCategory::query()->updateOrCreate(
            ['slug' => 'cong-nghe-thong-tin'],
            [
                'name' => 'Công nghệ thông tin',
                'parent_id' => null,
                'description' => 'Sách kỹ thuật phần mềm, cơ sở dữ liệu và kiến trúc hệ thống web.',
                'is_active' => true,
                'sort_order' => 4,
            ],
        );

        $kyNang = BookCategory::query()->updateOrCreate(
            ['slug' => 'ky-nang-song'],
            [
                'name' => 'Kỹ năng sống',
                'parent_id' => null,
                'description' => 'Phương pháp làm việc hiệu quả, tư duy tối giản và phát triển bản thân.',
                'is_active' => true,
                'sort_order' => 5,
            ],
        );

        $lichSu = BookCategory::query()->updateOrCreate(
            ['slug' => 'lich-su-van-hoa'],
            [
                'name' => 'Lịch sử & Văn hóa',
                'parent_id' => null,
                'description' => 'Nghiên cứu lịch sử, địa chí và di sản văn hóa vùng miền.',
                'is_active' => true,
                'sort_order' => 6,
            ],
        );

        $thieuNhi = BookCategory::query()->updateOrCreate(
            ['slug' => 'thieu-nhi'],
            [
                'name' => 'Thiếu nhi',
                'parent_id' => null,
                'description' => 'Truyện tranh giáo dục và truyện kể nuôi dưỡng trí tưởng tượng cho trẻ em.',
                'is_active' => true,
                'sort_order' => 7,
            ],
        );

        return [
            'van-hoc' => $vanHoc,
            'van-hoc-viet-nam' => $vanHocVn,
            'kinh-te-quan-tri' => $kinhTe,
            'cong-nghe-thong-tin' => $congNghe,
            'ky-nang-song' => $kyNang,
            'lich-su-van-hoa' => $lichSu,
            'thieu-nhi' => $thieuNhi,
        ];
    }

    /**
     * Khởi tạo danh sách tác giả mẫu phục vụ trình diễn.
     *
     * @return array<string, Author>
     */
    private function seedAuthors(): array
    {
        $definitions = [
            'minh-khue-demo' => ['name' => 'Trần Minh Khuê', 'nationality' => 'Việt Nam', 'bio' => 'Tác giả tản văn đô thị và ghi chép văn hóa (hồ sơ trình diễn).'],
            'hoang-nam-demo' => ['name' => 'Lê Hoàng Nam', 'nationality' => 'Việt Nam', 'bio' => 'Kỹ sư kiến trúc phần mềm và giảng viên phát triển ứng dụng web (hồ sơ trình diễn).'],
            'thanh-tam-demo' => ['name' => 'Nguyễn Thanh Tâm', 'nationality' => 'Việt Nam', 'bio' => 'Chuyên gia tư vấn vận hành bán lẻ đa chi nhánh (hồ sơ trình diễn).'],
            'gia-bao-demo' => ['name' => 'Phạm Gia Bảo', 'nationality' => 'Việt Nam', 'bio' => 'Tác giả sách kỹ năng sống và phương pháp tổ chức công việc (hồ sơ trình diễn).'],
            'phuong-thao-demo' => ['name' => 'Vũ Phương Thảo', 'nationality' => 'Việt Nam', 'bio' => 'Nhà nghiên cứu văn hóa di sản miền Trung (hồ sơ trình diễn).'],
            'an-nhien-demo' => ['name' => 'Đỗ An Nhiên', 'nationality' => 'Việt Nam', 'bio' => 'Tác giả truyện thiếu nhi và sách tương tác gia đình (hồ sơ trình diễn).'],
        ];

        $result = [];
        foreach ($definitions as $slug => $data) {
            $result[$slug] = Author::query()->updateOrCreate(['slug' => $slug], $data);
        }

        return $result;
    }

    /**
     * Khởi tạo danh sách nhà xuất bản mẫu (tách biệt với nhà cung cấp và chi nhánh).
     *
     * @return array<string, Publisher>
     */
    private function seedPublishers(): array
    {
        $definitions = [
            'nxb-van-hoc-demo' => [
                'name' => 'NXB Văn Học Trình Diễn',
                'website' => 'https://example.com/nxb-van-hoc',
                'address' => 'Quận Hoàn Kiếm, Hà Nội',
                'description' => 'Đơn vị xuất bản các đầu sách văn học và nghiên cứu văn hóa (dữ liệu mẫu).',
            ],
            'nxb-tri-thuc-so-demo' => [
                'name' => 'NXB Tri Thức Số Trình Diễn',
                'website' => 'https://example.com/nxb-tri-thuc-so',
                'address' => 'Quận 3, TP. Hồ Chí Minh',
                'description' => 'Đơn vị chuyên xuất bản sách công nghệ thông tin và quản trị hiện đại (dữ liệu mẫu).',
            ],
            'nxb-tuoi-tho-demo' => [
                'name' => 'NXB Tuổi Thơ Trình Diễn',
                'website' => 'https://example.com/nxb-tuoi-tho',
                'address' => 'Quận Hải Châu, Đà Nẵng',
                'description' => 'Đơn vị xuất bản ấn phẩm thiếu nhi và kỹ năng gia đình (dữ liệu mẫu).',
            ],
        ];

        $result = [];
        foreach ($definitions as $slug => $data) {
            $result[$slug] = Publisher::query()->updateOrCreate(['slug' => $slug], $data);
        }

        return $result;
    }

    /**
     * Khởi tạo 7 tác phẩm mẫu cùng các phiên bản Sách in và eBook tương ứng.
     *
     * @param  array<string, BookCategory>  $categories
     * @param  array<string, Author>  $authors
     * @param  array<string, Publisher>  $publishers
     */
    private function seedBooksAndEditions(array $categories, array $authors, array $publishers): void
    {
        $catalog = [
            [
                'slug' => 'ky-uc-pho-co-ha-noi',
                'title' => 'Ký Ức Phố Cổ Hà Nội',
                'subtitle' => 'Tập tản văn bốn mùa (Bản trình diễn)',
                'publisher' => 'nxb-van-hoc-demo',
                'publication_year' => 2025,
                'status' => BookStatus::Published,
                'is_featured' => true,
                'categories' => ['van-hoc', 'van-hoc-viet-nam'],
                'authors' => ['minh-khue-demo'],
                'summary' => 'Những trang viết nhẹ nhàng ghi lại nhịp sống, hương vị và nét kiến trúc thân quen qua từng góc phố cũ.',
                'description' => 'Tác phẩm trình diễn mô phỏng danh mục sách văn học Việt Nam, hỗ trợ đồng thời phiên bản sách in bìa mềm và phiên bản eBook PDF bản quyền.',
                'editions' => [
                    [
                        'sku' => 'DEMO-PHOCO-PRINT',
                        'isbn' => '978-604-99-0001-1',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa mềm tiêu chuẩn',
                        'price_vnd' => 118000,
                        'compare_at_price_vnd' => 135000,
                        'page_count' => 264,
                        'weight_grams' => 310,
                        'dimensions' => '13 x 20.5 cm',
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Active,
                    ],
                    [
                        'sku' => 'DEMO-PHOCO-EBOOK',
                        'isbn' => null,
                        'format' => BookFormat::Ebook,
                        'edition_label' => 'eBook PDF Bản quyền',
                        'price_vnd' => 59000,
                        'compare_at_price_vnd' => null,
                        'page_count' => 264,
                        'ebook_file_format' => 'PDF',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'kien-truc-phan-mem-hien-dai-voi-laravel',
                'title' => 'Kiến Trúc Phần Mềm Hiện Đại Với Laravel',
                'subtitle' => 'Thực hành thiết kế dịch vụ, phân quyền và kiểm thử tự động',
                'publisher' => 'nxb-tri-thuc-so-demo',
                'publication_year' => 2026,
                'status' => BookStatus::Published,
                'is_featured' => true,
                'categories' => ['cong-nghe-thong-tin'],
                'authors' => ['hoang-nam-demo'],
                'summary' => 'Hướng dẫn xây dựng hệ thống thương mại điện tử đa chi nhánh bền vững, dễ bảo trì với PHP 8.3 và Laravel 12.',
                'description' => 'Tài liệu mẫu thuộc nhóm Công nghệ thông tin minh họa đa định dạng Sách in bìa cứng và eBook EPUB.',
                'editions' => [
                    [
                        'sku' => 'DEMO-LARAVEL-PRINT',
                        'isbn' => '978-604-99-0002-8',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa cứng khổ lớn',
                        'price_vnd' => 245000,
                        'compare_at_price_vnd' => 280000,
                        'page_count' => 420,
                        'weight_grams' => 620,
                        'dimensions' => '16 x 24 cm',
                        'cover_type' => 'Bìa cứng',
                        'status' => EditionStatus::Active,
                    ],
                    [
                        'sku' => 'DEMO-LARAVEL-EBOOK',
                        'isbn' => null,
                        'format' => BookFormat::Ebook,
                        'edition_label' => 'eBook EPUB Kỹ thuật',
                        'price_vnd' => 129000,
                        'compare_at_price_vnd' => 150000,
                        'page_count' => 420,
                        'ebook_file_format' => 'EPUB',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'quan-tri-chuoi-cung-ung-va-kho-van-ban-le',
                'title' => 'Quản Trị Chuỗi Cung Ứng & Kho Vận Bán Lẻ',
                'subtitle' => 'Mô hình kho trung tâm và điều phối đa chi nhánh',
                'publisher' => 'nxb-tri-thuc-so-demo',
                'publication_year' => 2025,
                'status' => BookStatus::Published,
                'is_featured' => true,
                'categories' => ['kinh-te-quan-tri'],
                'authors' => ['thanh-tam-demo'],
                'summary' => 'Tổng hợp phương pháp kiểm soát tồn kho theo lô nhập FIFO, luân chuyển hàng qua kho trung tâm và tối ưu chi phí.',
                'description' => 'Sách mẫu nhóm Kinh tế & Quản trị giúp kiểm chứng bộ lọc thể loại và hiển thị nhiều mức giá VNĐ.',
                'editions' => [
                    [
                        'sku' => 'DEMO-KHOVAN-PRINT',
                        'isbn' => '978-604-99-0003-5',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa mềm tiêu chuẩn',
                        'price_vnd' => 185000,
                        'compare_at_price_vnd' => 210000,
                        'page_count' => 348,
                        'weight_grams' => 440,
                        'dimensions' => '14.5 x 20.5 cm',
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Active,
                    ],
                    [
                        'sku' => 'DEMO-KHOVAN-EBOOK',
                        'isbn' => null,
                        'format' => BookFormat::Ebook,
                        'edition_label' => 'eBook PDF Bản quyền',
                        'price_vnd' => 95000,
                        'compare_at_price_vnd' => null,
                        'page_count' => 348,
                        'ebook_file_format' => 'PDF',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'nghe-thuat-song-toi-gian-giua-do-thi',
                'title' => 'Nghệ Thuật Sống Tối Giản Giữa Đô Thị',
                'subtitle' => 'Sắp xếp không gian và cân bằng nhịp sống số',
                'publisher' => 'nxb-van-hoc-demo',
                'publication_year' => 2024,
                'status' => BookStatus::Published,
                'is_featured' => false,
                'categories' => ['ky-nang-song'],
                'authors' => ['gia-bao-demo'],
                'summary' => 'Gợi ý những thay đổi nhỏ hằng ngày giúp giảm áp lực thông tin và giữ sự tập trung bền bỉ.',
                'description' => 'Tác phẩm mẫu thuộc thể loại Kỹ năng sống có cả phiên bản sách in và eBook.',
                'editions' => [
                    [
                        'sku' => 'DEMO-TOIGIAN-PRINT',
                        'isbn' => '978-604-99-0004-2',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa mềm tay gấp',
                        'price_vnd' => 96000,
                        'compare_at_price_vnd' => 110000,
                        'page_count' => 216,
                        'weight_grams' => 250,
                        'dimensions' => '13 x 19 cm',
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Active,
                    ],
                    [
                        'sku' => 'DEMO-TOIGIAN-EBOOK',
                        'isbn' => null,
                        'format' => BookFormat::Ebook,
                        'edition_label' => 'eBook PDF Tiêu chuẩn',
                        'price_vnd' => 48000,
                        'compare_at_price_vnd' => null,
                        'page_count' => 216,
                        'ebook_file_format' => 'PDF',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'hanh-trinh-kham-pha-di-san-mien-trung',
                'title' => 'Hành Trình Khám Phá Di Sản Miền Trung',
                'subtitle' => 'Ghi chép kiến trúc, lễ hội và nghề truyền thống',
                'publisher' => 'nxb-van-hoc-demo',
                'publication_year' => 2025,
                'status' => BookStatus::Published,
                'is_featured' => false,
                'categories' => ['lich-su-van-hoa'],
                'authors' => ['phuong-thao-demo', 'minh-khue-demo'],
                'summary' => 'Khảo cứu trực quan về hành trình gìn giữ di sản văn hóa dọc dải đất miền Trung Việt Nam.',
                'description' => 'Tác phẩm mẫu có 2 đồng tác giả và chỉ phát hành phiên bản Sách in bìa cứng sưu tầm.',
                'editions' => [
                    [
                        'sku' => 'DEMO-DISAN-PRINT',
                        'isbn' => '978-604-99-0005-9',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa cứng in màu',
                        'price_vnd' => 220000,
                        'compare_at_price_vnd' => 250000,
                        'page_count' => 312,
                        'weight_grams' => 580,
                        'dimensions' => '17 x 24 cm',
                        'cover_type' => 'Bìa cứng',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'khu-rung-nho-cua-be-may',
                'title' => 'Khu Rừng Nhỏ Của Bé Mây',
                'subtitle' => 'Truyện kể thiên nhiên dành cho thiếu nhi',
                'publisher' => 'nxb-tuoi-tho-demo',
                'publication_year' => 2026,
                'status' => BookStatus::Published,
                'is_featured' => true,
                'categories' => ['thieu-nhi'],
                'authors' => ['an-nhien-demo'],
                'summary' => 'Chuyến phiêu lưu hồn nhiên của Bé Mây cùng những người bạn nhỏ học cách yêu thiên nhiên và sẻ chia.',
                'description' => 'Tác phẩm mẫu thuộc nhóm Thiếu nhi với phiên bản sách in minh họa và eBook đọc cùng gia đình.',
                'editions' => [
                    [
                        'sku' => 'DEMO-BEMAY-PRINT',
                        'isbn' => '978-604-99-0006-6',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bìa mềm in màu',
                        'price_vnd' => 72000,
                        'compare_at_price_vnd' => 85000,
                        'page_count' => 112,
                        'weight_grams' => 190,
                        'dimensions' => '15 x 21 cm',
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Active,
                    ],
                    [
                        'sku' => 'DEMO-BEMAY-EBOOK',
                        'isbn' => null,
                        'format' => BookFormat::Ebook,
                        'edition_label' => 'eBook PDF Gia đình',
                        'price_vnd' => 35000,
                        'compare_at_price_vnd' => null,
                        'page_count' => 112,
                        'ebook_file_format' => 'PDF',
                        'status' => EditionStatus::Active,
                    ],
                ],
            ],
            [
                'slug' => 'cam-nang-phan-tich-du-lieu-thuc-chien-ban-nhap',
                'title' => 'Cẩm Nang Phân Tích Dữ Liệu Thực Chiến',
                'subtitle' => 'Bản nháp nội bộ chờ kiểm duyệt phát hành',
                'publisher' => 'nxb-tri-thuc-so-demo',
                'publication_year' => 2026,
                'status' => BookStatus::Draft,
                'is_featured' => false,
                'categories' => ['cong-nghe-thong-tin', 'kinh-te-quan-tri'],
                'authors' => ['hoang-nam-demo', 'thanh-tam-demo'],
                'summary' => 'Tác phẩm đang trong giai đoạn biên tập nháp, dùng để kiểm chứng cơ chế ẩn bản nháp trên trang công khai.',
                'description' => 'Hồ sơ bản nháp minh họa quy tắc chỉ tác phẩm Đang phát hành mới hiển thị tại /sach.',
                'editions' => [
                    [
                        'sku' => 'DEMO-DATA-DRAFT',
                        'isbn' => '978-604-99-0007-3',
                        'format' => BookFormat::Printed,
                        'edition_label' => 'Bản in thử nghiệm',
                        'price_vnd' => 195000,
                        'compare_at_price_vnd' => null,
                        'page_count' => 290,
                        'weight_grams' => 380,
                        'dimensions' => '14.5 x 20.5 cm',
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Inactive,
                    ],
                ],
            ],
        ];

        foreach ($catalog as $item) {
            /** @var Book $book */
            $book = Book::query()->updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'title' => $item['title'],
                    'subtitle' => $item['subtitle'],
                    'publisher_id' => $publishers[$item['publisher']]->id,
                    'publication_year' => $item['publication_year'],
                    'language_code' => 'vi',
                    'summary' => $item['summary'],
                    'description' => $item['description'],
                    'status' => $item['status']->value,
                    'is_featured' => $item['is_featured'],
                ],
            );

            $categoryIds = array_map(static fn (string $slug): int => $categories[$slug]->id, $item['categories']);
            $book->categories()->sync($categoryIds);

            $authorSync = [];
            foreach ($item['authors'] as $index => $authorSlug) {
                $authorSync[$authors[$authorSlug]->id] = ['sort_order' => $index];
            }
            $book->authors()->sync($authorSync);

            foreach ($item['editions'] as $editionData) {
                BookEdition::query()->updateOrCreate(
                    ['sku' => $editionData['sku']],
                    [
                        'book_id' => $book->id,
                        'format' => $editionData['format']->value,
                        'edition_label' => $editionData['edition_label'],
                        'isbn' => $editionData['isbn'],
                        'price_vnd' => $editionData['price_vnd'],
                        'compare_at_price_vnd' => $editionData['compare_at_price_vnd'],
                        'page_count' => $editionData['page_count'],
                        'weight_grams' => $editionData['weight_grams'] ?? null,
                        'dimensions' => $editionData['dimensions'] ?? null,
                        'cover_type' => $editionData['cover_type'] ?? null,
                        'ebook_file_format' => $editionData['ebook_file_format'] ?? null,
                        'status' => $editionData['status']->value,
                    ],
                );
            }
        }
    }
}
