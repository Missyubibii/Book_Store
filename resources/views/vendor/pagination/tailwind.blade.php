{{--
    Mẫu phân trang toàn hệ thống (Book_Store — Liquid White).
    Tự động ghi đè mẫu phân trang mặc định của Laravel cho toàn bộ lời gọi `->links()` ở Quản trị & Cửa hàng.
--}}
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="Điều hướng phân trang" class="bs-pg">
        <div class="bs-pg-mobile">
            @if ($paginator->onFirstPage())
                <span class="bs-pg-btn bs-pg-btn-disabled" aria-disabled="true">
                    &lsaquo; Trang trước
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="bs-pg-btn">
                    &lsaquo; Trang trước
                </a>
            @endif

            <span class="bs-pg-mobile-summary">
                Trang <strong>{{ $paginator->currentPage() }}</strong> / <strong>{{ $paginator->lastPage() }}</strong>
            </span>

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="bs-pg-btn">
                    Trang sau &rsaquo;
                </a>
            @else
                <span class="bs-pg-btn bs-pg-btn-disabled" aria-disabled="true">
                    Trang sau &rsaquo;
                </span>
            @endif
        </div>

        <div class="bs-pg-desktop">
            <p class="bs-pg-summary">
                @if ($paginator->firstItem())
                    Hiển thị
                    <span class="bs-pg-num">{{ $paginator->firstItem() }}</span>
                    đến
                    <span class="bs-pg-num">{{ $paginator->lastItem() }}</span>
                    trong tổng số
                    <span class="bs-pg-num">{{ $paginator->total() }}</span>
                    kết quả
                @else
                    Hiển thị <span class="bs-pg-num">{{ $paginator->count() }}</span> kết quả
                @endif
            </p>

            <div class="bs-pg-group">
                {{-- Nút Trang trước --}}
                @if ($paginator->onFirstPage())
                    <span class="bs-pg-item bs-pg-item-disabled" aria-disabled="true" aria-label="Trang trước">
                        <svg class="bs-pg-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" />
                        </svg>
                    </span>
                @else
                    <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="bs-pg-item" aria-label="Trang trước">
                        <svg class="bs-pg-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" />
                        </svg>
                    </a>
                @endif

                {{-- Các số trang --}}
                @foreach ($elements as $element)
                    @if (is_string($element))
                        <span class="bs-pg-item bs-pg-item-ellipsis" aria-disabled="true">{{ $element }}</span>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            @if ($page == $paginator->currentPage())
                                <span class="bs-pg-item bs-pg-item-active" aria-current="page">{{ $page }}</span>
                            @else
                                <a href="{{ $url }}" class="bs-pg-item" aria-label="Đi tới trang {{ $page }}">{{ $page }}</a>
                            @endif
                        @endforeach
                    @endif
                @endforeach

                {{-- Nút Trang sau --}}
                @if ($paginator->hasMorePages())
                    <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="bs-pg-item" aria-label="Trang sau">
                        <svg class="bs-pg-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
                        </svg>
                    </a>
                @else
                    <span class="bs-pg-item bs-pg-item-disabled" aria-disabled="true" aria-label="Trang sau">
                        <svg class="bs-pg-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
                        </svg>
                    </span>
                @endif
            </div>
        </div>
    </nav>
@endif
