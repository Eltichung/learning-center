@extends('layouts.base')
@section('title','Đăng ký — LớpThêm')

@section('body')
<div class="login-wrap">
  <form class="login-card" method="POST" action="{{ route('teacher.register', [], false) }}">
    @csrf
    <div class="mark">L</div>
    <h1>Đăng ký miễn phí</h1>
    <div class="sub">Tạo tài khoản quản lý lớp học thêm</div>

    @if ($errors->any())
      <div class="auth-error">
        @foreach ($errors->all() as $err)
          <div>{{ $err }}</div>
        @endforeach
      </div>
    @endif

    <div class="field">
      <label>Họ tên</label>
      <input type="text" name="name" value="{{ old('name') }}" autofocus>
    </div>
    <div class="field">
      <label>Email</label>
      <input type="email" name="email" value="{{ old('email') }}">
    </div>
    <div class="field">
      <label>Số điện thoại (Zalo) <span style="color:var(--red)">*</span></label>
      <input type="tel" name="phone" value="{{ old('phone') }}" inputmode="tel" autocomplete="tel" placeholder="VD: 0912 345 678" required>
      <div class="reg-note">
        📞 <b>Vui lòng nhập đúng số điện thoại đang dùng Zalo.</b>
        Đội ngũ hỗ trợ sẽ liên hệ qua Zalo để hướng dẫn sử dụng, kích hoạt / gia hạn gói và hỗ trợ khi bạn gặp sự cố.
      </div>
    </div>
    <div class="field">
      <label>Mật khẩu <span style="color:var(--muted);font-weight:400;font-size:11.5px">(tối thiểu 8 ký tự)</span></label>
      <input type="password" name="password" value="" minlength="8" autocomplete="new-password">
    </div>
    <div class="field">
      <label>Nhập lại mật khẩu</label>
      <input type="password" name="password_confirmation" value="">
    </div>

    <button class="btn primary" style="width:100%;padding:12px" type="submit">Tạo tài khoản</button>
    <div style="text-align:center;margin-top:14px;font-size:12.5px;color:var(--muted)">
      Đã có tài khoản?
      <a href="{{ route('teacher.login') }}" style="color:var(--brand);font-weight:700;text-decoration:none">Đăng nhập</a>
    </div>
    <div style="text-align:center;margin-top:8px;font-size:12.5px;color:var(--muted)">
      💬 Cần hỗ trợ? Zalo
      <a href="https://zalo.me/0898181201" target="_blank" rel="noopener" style="color:var(--brand);font-weight:700;text-decoration:none">0898 181 201</a>
    </div>
  </form>
</div>
@endsection
