{{--
    Mẫu phân trang rút gọn toàn hệ thống (Book_Store — Liquid White).
--}}
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="Điều hướng phân trang" class="bs-pg">
        <div class="bs-pg-desktop bs-pg-simple">
            @if ($paginator->onFirstPage())
                <span class="bs-pg-btn bs-pg-btn-disabled" aria-disabled="true">&lsaquo; Trang trước</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="bs-pg-btn">&lsaquo; Trang trước</a>
            @endif

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="bs-pg-btn">Trang sau &rsaquo;</a>
            @else
                <span class="bs-pg-btn bs-pg-btn-disabled" aria-disabled="true">Trang sau &rsaquo;</span>
            @endif
        </div>
    </nav>
@endif
