{{--
    Tạo mới Tác phẩm Sách
    - Entry point: GET /quan-tri/sach/tao-moi (`admin.books.create`)
    - Gửi dữ liệu: POST /quan-tri/sach (`admin.books.store`) -> chuyển sang `admin.books.show` để thêm phiên bản.
--}}
@extends('layouts.admin')

@section('title', 'Thêm sách mới — Book_Store')
@section('header_title', 'Thêm sách mới')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Thêm sách mới"
        subtitle="Nhập thông tin biên mục tác phẩm, sau đó thêm phiên bản sách in hoặc eBook."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Thêm sách mới</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.books.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <form
        method="POST"
        action="{{ route('admin.books.store') }}"
        enctype="multipart/form-data"
        data-admin-form
        novalidate
    >
        @csrf

        @include('admin.books._form', [
            'book' => null,
            'submitLabel' => 'Lưu sách và tiếp tục thêm phiên bản',
            'cancelHref' => route('admin.books.index'),
        ])
    </form>

    @include('admin.books._quick_create_modal')
</div>
@endsection
