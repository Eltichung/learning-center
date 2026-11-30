@extends('layouts.admin')
@section('title','Tổng quan — Quản trị')

@section('content')
<div class="pagehead"><div><h1>Tổng quan hệ thống</h1><p>Toàn bộ giáo viên &amp; dữ liệu</p></div></div>

<div class="cards">
  <div class="card">@include('partials.hint', ['text' => "Số tài khoản giáo viên trên hệ thống (không tính quản trị viên), gồm cả tài khoản bị khoá.\nDòng dưới: số tài khoản đang bị khoá."])<div class="lbl">Giáo viên</div><div class="val">{{ $stats->teachers }}</div><div class="sub">{{ $stats->locked }} đang bị khoá</div></div>
  <div class="card">@include('partials.hint', ['text' => "Tổng số lớp của tất cả giáo viên, gồm cả lớp đang tạm dừng."])<div class="lbl">Tổng lớp học</div><div class="val">{{ $stats->classes }}</div></div>
  <div class="card">@include('partials.hint', ['text' => "Tổng số học sinh của tất cả giáo viên, gồm cả học sinh đã ngừng học."])<div class="lbl">Tổng học sinh</div><div class="val">{{ $stats->students }}</div></div>
</div>

<div class="panel"><div class="ph"><h3>Bắt đầu</h3></div><div class="pb" style="padding:16px">
  <a class="btn primary" href="{{ route('admin.teachers') }}">Quản lý giáo viên →</a>
</div></div>
@endsection
