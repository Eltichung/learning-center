@extends('layouts.teacher')
@section('title','Góp ý — Học Chưa?')

@section('content')
@php($me = auth()->user())
@php($catIcons = ['suggestion' => '💡', 'bug' => '🐞', 'feature' => '✨'])
<div class="pagehead"><div>
  <h1>💬 Góp ý</h1>
  <p>Báo lỗi, đề xuất tính năng hay góp ý chung — mọi ý kiến đều giúp ứng dụng tốt hơn.</p>
</div></div>

<div class="fb-cols">
  <div class="panel">
    <div class="ph"><h3>Gửi góp ý mới</h3></div>
    <form class="pad" method="POST" action="{{ route('feedback.store', [], false) }}" data-refetch="#fb-mine" data-reset-on-success>
      @csrf
      <div class="field">
        <label>Loại góp ý</label>
        <div class="fb-cats">
          @foreach (\App\Models\Feedback::CATEGORIES as $key => $label)
            <label class="fb-cat">
              <input type="radio" name="category" value="{{ $key }}" @checked($loop->first)>
              <span>{{ $catIcons[$key] ?? '' }} {{ $label }}</span>
            </label>
          @endforeach
        </div>
      </div>
      <div class="field">
        <label>Nội dung <span style="color:var(--red)">*</span></label>
        <textarea name="content" rows="7" maxlength="2000" required
                  placeholder="Mô tả cụ thể giúp đội ngũ xử lý nhanh hơn. VD: Ở màn Điểm danh, khi bấm ... thì ..."></textarea>
      </div>
      <div class="fb-contact">
        Đội ngũ sẽ liên hệ lại qua: <b>{{ $me->name }}</b>
        @if ($me->phone) · 📞 {{ $me->phone }} @endif
        · {{ $me->email }}
        @unless ($me->phone)
          <div class="fb-warn">Tài khoản chưa có số điện thoại — hãy ghi số Zalo vào nội dung để được hỗ trợ nhanh.</div>
        @endunless
      </div>
      <button class="btn primary" type="submit">Gửi góp ý</button>
    </form>
  </div>

  <div class="panel">
    <div class="ph"><h3>Góp ý bạn đã gửi</h3></div>
    <div id="fb-mine" data-partial-url="{{ route('feedback.create', ['partial' => 1]) }}">
      @include('feedback.partials.mine', compact('mine'))
    </div>
  </div>
</div>
@endsection
