{{--
    Chỉnh sửa Thông tin Biên mục Tác phẩm Sách
    - Entry point: GET /quan-tri/sach/{book}/chinh-sua (`admin.books.edit`)
    - Gửi dữ liệu: PATCH /quan-tri/sach/{book} (`admin.books.update`)
--}}
@extends('layouts.admin')

@section('title', 'Chỉnh sửa: ' . $book->title . ' — Book_Store')
@section('header_title', 'Chỉnh sửa sách')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="'Chỉnh sửa: ' . $book->title"
        subtitle="Cập nhật thông tin tác phẩm, ảnh bìa, thể loại và danh sách tác giả."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.show', $book) }}">{{ $book->title }}</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Chỉnh sửa</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.books.show', $book)">
                Quay lại chi tiết
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <form
        method="POST"
        action="{{ route('admin.books.update', $book) }}"
        enctype="multipart/form-data"
        data-admin-form
        novalidate
    >
        @csrf
        @method('PATCH')

        @include('admin.books._form', [
            'book' => $book,
            'submitLabel' => 'Lưu thay đổi',
            'cancelHref' => route('admin.books.show', $book),
        ])
    </form>

    @include('admin.books._quick_create_modal')
</div>
@endsection
