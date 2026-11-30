@extends('layouts.admin')
@section('title','Góp ý — Quản trị')

@section('content')
<div class="pagehead">
  <div>
    <h1>💬 Góp ý người dùng</h1>
    <p>
      @if ($newCount > 0)
        <span style="color:var(--red);font-weight:600">{{ $newCount }} góp ý mới chưa xử lý</span>
      @else
        Không có góp ý mới.
      @endif
    </p>
  </div>
</div>

<form class="filterbar" method="GET" action="{{ route('admin.feedback') }}" data-refetch="#admin-feedback">
  <select name="status" onchange="this.form.requestSubmit()">
    <option value="new" @selected($status === 'new')>Mới (chưa xử lý)</option>
    <option value="resolved" @selected($status === 'resolved')>Đã xử lý</option>
    <option value="all" @selected($status === 'all')>Tất cả trạng thái</option>
  </select>
  <select name="category" onchange="this.form.requestSubmit()">
    <option value="">Tất cả loại</option>
    @foreach (\App\Models\Feedback::CATEGORIES as $k => $lbl)
      <option value="{{ $k }}" @selected($category === $k)>{{ $lbl }}</option>
    @endforeach
  </select>
</form>

<div id="admin-feedback" data-partial-url="{{ route('admin.feedback', array_merge(request()->query(), ['partial' => 1])) }}">
  @include('admin.partials.feedback-list', compact('items'))
</div>
@endsection
