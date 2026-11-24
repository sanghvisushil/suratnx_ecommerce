@extends('layouts.admin')
@section('title', 'Banners – Admin')
@section('content')
<div class="ph-row"><h1>Homepage Banners</h1></div>
@if($errors->any())
    <div class="alert error" role="alert">
        @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
    </div>
@endif
<section class="panel">
    <div class="panel-h"><h3>Add Banner</h3></div>
    <div class="panel-b">
        <form method="post" action="{{ route('admin.banners.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="grid2">
                <div class="field">
                    <label for="banner-image">Banner image *</label>
                    <input id="banner-image" type="file" name="image" accept=".jpg,.jpeg,.png,.webp,.gif,.avif" required
                           data-admin-image-input data-image-limit="1" data-image-input-error-target="banner-image-error">
                    <small>JPG, PNG, WebP, GIF or AVIF; maximum 5 MB.</small>
                    <small id="banner-image-error" class="text-danger" data-image-input-error></small>
                    <div class="admin-image-previews" data-admin-image-previews aria-live="polite"></div>
                </div>
                <div class="field"><label for="banner-sort-order">Display order</label><input id="banner-sort-order" type="number" name="sort_order" min="0" max="65535" required value="{{ old('sort_order', ($banners->max('sort_order') ?? -1) + 1) }}"></div>
                <label class="field category-active"><span>Visible on storefront</span><input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))></label>
            </div>
            <button class="btn btn-dark" type="submit">Add Banner</button>
        </form>
    </div>
</section>

<section class="panel panel-b" style="margin-top:20px">
    <div class="tbl-wrap">
        <table class="tbl">
            <thead><tr><th>Image</th><th>Display order</th><th>Visibility</th><th>Actions</th></tr></thead>
            <tbody>
                @forelse($banners as $banner)
                    <tr>
                        <td colspan="4">
                            <form id="banner-edit-{{ $banner->id }}" method="post" action="{{ route('admin.banners.update', $banner) }}" enctype="multipart/form-data" class="banner-edit">
                                @csrf @method('PUT')
                                <img class="banner-admin-image" src="{{ asset('storage/'.$banner->image) }}" alt="Banner {{ $banner->id }}">
                                <div class="field">
                                    <label for="banner-image-{{ $banner->id }}">Replace image</label>
                                    <input id="banner-image-{{ $banner->id }}" type="file" name="image" accept=".jpg,.jpeg,.png,.webp,.gif,.avif"
                                           data-admin-image-input data-image-limit="1" data-replace-existing-image
                                           data-image-input-error-target="banner-image-error-{{ $banner->id }}">
                                    <small id="banner-image-error-{{ $banner->id }}" class="text-danger" data-image-input-error></small>
                                    <div class="admin-image-previews" data-admin-image-previews aria-live="polite"></div>
                                </div>
                                <div class="field"><label for="banner-order-{{ $banner->id }}">Display order</label><input id="banner-order-{{ $banner->id }}" type="number" name="sort_order" min="0" max="65535" required value="{{ $banner->sort_order }}"></div>
                                <label class="field category-active"><span>Visible on storefront</span><input type="checkbox" name="is_active" value="1" @checked($banner->is_active)></label>
                            </form>
                            <div class="ph-act banner-row-actions">
                                <button class="btn btn-dark btn-sm" type="submit" form="banner-edit-{{ $banner->id }}">Save Banner</button>
                                <form method="post" action="{{ route('admin.banners.delete', $banner) }}">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-line btn-sm" type="submit">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">No banners yet. Add a banner above to show a rotating homepage slider.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
