@extends('layouts.teacher')
@section('title','Thông báo Zalo — LớpThêm')

@php($navActive = 'settings-zalo')

@section('content')
<div class="pagehead">
  <div><h1>Thông báo Zalo</h1>
    <p>Kết nối bot Zalo riêng của bạn để tự động báo học phí, điểm danh (khi vắng) và nhận xét cho phụ huynh.</p></div>
</div>

<div id="zalo-body" data-partial-url="{{ route('teacher.settings.zalo.partial') }}">
  @include('teacher.partials.settings-zalo-body', compact('me','students','webhookUrl'))
</div>
@endsection
