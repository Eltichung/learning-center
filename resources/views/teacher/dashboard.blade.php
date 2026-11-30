@extends('layouts.teacher')
@section('title','Tổng quan — LớpThêm')
@use('App\Support\Money')

@section('content')
@php($wdMap = [1=>'Thứ Hai',2=>'Thứ Ba',3=>'Thứ Tư',4=>'Thứ Năm',5=>'Thứ Sáu',6=>'Thứ Bảy',7=>'Chủ Nhật'])
@php($wdShort = [1=>'T2',2=>'T3',3=>'T4',4=>'T5',5=>'T6',6=>'T7',7=>'CN'])
@php($todayWd = now()->dayOfWeekIso)
@php($wd = $wdMap[$todayWd])
@auth
    @php($me = auth()->user())
    <div class="pagehead">
        @if($me->email == 'ninhtrang@gmail.com')
            <div><h1>Xin chào, công chúa của anh 👋</h1>
        @else
             <div><h1>Xin chào, {{ auth()->user()->name }} 👋</h1>
        @endif
        <p>{{ $wd }}, {{ now()->format('d/m/Y') }} — Hôm nay có {{ $todayClasses->count() }} buổi học</p></div>

      <a class="btn primary" href="{{ route('teacher.attendance') }}">+ Điểm danh nhanh</a>
    </div>
@endauth
    <div class="cards">
  <div class="card">@include('partials.hint', ['text' => "Số lớp đang ở trạng thái Hoạt động (không tính lớp Tạm dừng).\nDòng dưới: tổng số học sinh trong danh sách của bạn, gồm cả học sinh đã ngừng học."])<div class="lbl">Lớp đang dạy</div><div class="val">{{ $classesActive }}</div><div class="sub">{{ $studentsCount }} học sinh</div></div>
  <div class="card">@include('partials.hint', ['text' => "Số ca học hôm nay của các lớp đang hoạt động — theo lịch cố định, cộng thêm buổi bù / buổi thêm đặt vào hôm nay.\nDòng dưới: số ca chưa điểm danh (không tính ca đã báo nghỉ)."])<div class="lbl">Buổi hôm nay</div><div class="val">{{ $todayClasses->count() }}</div><div class="sub">{{ $notDoneToday }} chưa điểm danh</div></div>

  <div class="card money-card" data-money-key="revenue">
    <button type="button" class="card-eye" onclick="toggleMoneyCard(this)" aria-label="Ẩn/Hiện doanh thu">
      <svg class="eye-on" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
      <svg class="eye-off" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.88 9.88a3 3 0 0 0 4.24 4.24"/><path d="M10.73 5.08A11 11 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
    </button>
    @include('partials.hint', ['text' => "Tổng học phí phát sinh trong tháng ".now()->month." theo các buổi đã điểm danh: có mặt, học bù và vắng không phép đều tính tiền; vắng có phép và buổi nghỉ thì không.\nĐây là tiền ĐÁNG THU, chưa phải tiền đã nhận — tiền đã nhận xem ở “Học phí & công nợ”.\nBấm 👁 để ẩn/hiện số tiền."])
    <div class="lbl">Doanh thu tháng {{ now()->month }}</div>
    <div class="val green"><span class="money-real">{{ Money::short($revenueMonth) }}</span><span class="money-mask">••••••</span></div>
    <div class="sub">Tổng tiền đã tính theo buổi</div>
  </div>

  <div class="card money-card" data-money-key="debt">
    <button type="button" class="card-eye" onclick="toggleMoneyCard(this)" aria-label="Ẩn/Hiện công nợ">
      <svg class="eye-on" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
      <svg class="eye-off" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9.88 9.88a3 3 0 0 0 4.24 4.24"/><path d="M10.73 5.08A11 11 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" y1="2" x2="22" y2="22"/></svg>
    </button>
    @include('partials.hint', ['text' => "Tổng tiền học sinh còn thiếu tính đến hôm nay = toàn bộ học phí đã phát sinh − toàn bộ tiền đã đóng (cộng dồn mọi tháng), chỉ cộng các em đang thiếu; em đóng dư không bị trừ vào.\nDòng dưới: số học sinh đang nợ.\nBấm 👁 để ẩn/hiện số tiền."])
    <div class="lbl">Đang nợ học phí</div>
    <div class="val red"><span class="money-real">{{ Money::short($debtTotal) }}</span><span class="money-mask">••••••</span></div>
    <div class="sub"><span class="money-real">{{ $debtorCount }} học sinh</span><span class="money-mask">•• học sinh</span></div>
  </div>
</div>

<style>
  .money-card{position:relative}
  .card-eye{position:absolute;top:12px;right:12px;background:transparent;border:0;cursor:pointer;padding:4px;border-radius:6px;color:var(--muted);display:inline-flex;align-items:center;opacity:.55;transition:opacity .15s}
  .card-eye:hover{opacity:1;background:#f5f6f8}
  .card-eye svg{display:block}
  .card-eye .eye-off{display:none}
  .money-card.masked .card-eye .eye-on{display:none}
  .money-card.masked .card-eye .eye-off{display:inline-flex}
  .money-card.masked .money-real{display:none}
  .money-card:not(.masked) .money-mask{display:none}
  .money-mask{letter-spacing:3px;font-variant-numeric:tabular-nums}
</style>
<script>
  (function(){
    // Mặc định là ẨN (masked). Chỉ khi user bấm mở thì lưu '0'.
    function keyOf(el){ return 'lt_mask_' + el.dataset.moneyKey; }
    function isMasked(el){
      var v = localStorage.getItem(keyOf(el));
      return v === null ? true : v === '1';
    }
    function apply(el){ el.classList.toggle('masked', isMasked(el)); }
    window.toggleMoneyCard = function(btn){
      var card = btn.closest('.money-card');
      var cur = isMasked(card);
      localStorage.setItem(keyOf(card), cur ? '0' : '1');
      apply(card);
    };
    document.querySelectorAll('.money-card').forEach(apply);
  })();
</script>
<div class="panel">
    <div class="ph"><h3>Buổi học hôm nay</h3><a class="btn ghost sm" href="{{ route('teacher.classes') }}">Xem tất cả lớp</a></div>
    <div class="pb">
        <div class="scrolllist">
        <table class="cardify">
            <thead><tr><th>Giờ</th><th>Lớp</th><th>Sĩ số</th><th>Trạng thái</th><th></th></tr></thead>
            <tbody>
            @forelse ($todayClasses as $row)
                <tr>
                    <td data-label="Giờ"><b>{{ \Illuminate\Support\Carbon::parse($row->start)->format('H:i') }}</b><div class="r">– {{ \Illuminate\Support\Carbon::parse($row->end)->format('H:i') }}</div></td>
                    <td data-label="Lớp">{{ $row->class->name }}@if ($row->boost)<span class="chip p" style="margin-left:6px;font-size:11px">Tăng cường</span>@elseif ($row->makeup)<span class="chip b" style="margin-left:6px;font-size:11px">Bù</span>@endif</td>
                    <td data-label="Sĩ số">{{ $row->count }} học sinh</td>
                    <td data-label="Trạng thái">
                        @if ($row->off)<span class="chip r">{{ $row->holiday ? 'Nghỉ lễ' : 'Nghỉ' }}</span>
                        @elseif ($row->done)<span class="chip g">Đã điểm danh</span>
                        @else<span class="chip a">Chưa điểm danh</span>@endif
                    </td>
                    <td class="cardact" style="text-align:right">
                        <a class="btn {{ $row->done || $row->off ? 'ghost' : 'primary' }} sm" href="{{ route('teacher.attendance', array_filter(['class_id' => $row->class->id, 'session_id' => $row->session_id])) }}">{{ $row->done || $row->off ? 'Xem' : 'Điểm danh' }}</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="r" style="padding:18px 16px">Hôm nay không có buổi học nào theo lịch.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
    </div>
</div>

@if ($missedAttendanceCount > 0 || $pendingMakeupCount > 0)
<div class="warn-cols">

@if ($missedAttendanceCount > 0)
<div class="panel" style="border-color:#e7b3b3">
  <div class="ph" style="background:#fdecec">
    <h3>⚠️ Buổi đã qua chưa điểm danh <span style="color:var(--red)">({{ $missedAttendanceCount }})</span></h3>
    <a class="btn ghost sm" href="{{ route('teacher.attendance') }}">Tới điểm danh</a>
  </div>
  <div class="pb">
    <div class="note" style="margin:0 0 6px">Các buổi này <b>chưa tính tiền vào doanh thu/công nợ</b>. Vào điểm danh để chốt tiền.</div>
    <div class="scrolllist">
    <table class="cardify">
      <thead><tr><th>Ngày học</th><th>Lớp</th><th>Loại</th><th></th></tr></thead>
      <tbody>
        @foreach ($missedAttendance as $ms)
          @php($wk = \Illuminate\Support\Carbon::parse($ms->date)->startOfWeek()->toDateString())
          <tr>
            <td data-label="Ngày học"><b>{{ \Illuminate\Support\Carbon::parse($ms->date)->format('d/m/Y') }}</b></td>
            <td data-label="Lớp">{{ $ms->classroom->name }}</td>
            <td data-label="Loại">{{ $ms->type === 'makeup' ? 'Học bù' : ($ms->type === 'boost' ? 'Tăng cường' : 'Buổi thường') }}</td>
            <td class="cardact" style="text-align:right">
              <a class="btn primary sm" href="{{ route('teacher.attendance', ['class_id' => $ms->class_id, 'week' => $wk, 'session_id' => $ms->id]) }}">Điểm danh ngay</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
    </div>
  </div>
</div>
@endif

@if ($pendingMakeupCount > 0)
<div class="panel" style="border-color:#f0c9a8">
  <div class="ph" style="background:#fdf3ea">
    <h3>🔴 Buổi nghỉ chưa xếp lịch học bù <span style="color:var(--red)">({{ $pendingMakeupCount }})</span></h3>
    <a class="btn ghost sm" href="{{ route('teacher.attendance') }}">Tới điểm danh</a>
  </div>
  <div class="pb">
    <div class="scrolllist">
    <table class="cardify">
      <thead><tr><th>Ngày nghỉ</th><th>Lớp</th><th>Lý do</th><th></th></tr></thead>
      <tbody>
        @foreach ($pendingMakeups as $off)
          @php($wk = \Illuminate\Support\Carbon::parse($off->date)->startOfWeek()->toDateString())
          <tr>
            <td data-label="Ngày nghỉ"><b>{{ \Illuminate\Support\Carbon::parse($off->date)->format('d/m/Y') }}</b></td>
            <td data-label="Lớp">{{ $off->classroom->name }}</td>
            <td class="r" data-label="Lý do">{{ $off->note ?: '—' }}</td>
            <td class="cardact" style="text-align:right">
              <a class="btn primary sm" href="{{ route('teacher.attendance', ['class_id' => $off->class_id, 'week' => $wk, 'session_id' => $off->id]) }}">Xếp lịch bù</a>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
    </div>
  </div>
</div>
@endif

</div>
@endif

<div class="panel">
    <div class="ph"><h3>Thời khóa biểu tuần</h3><a class="btn ghost sm" href="{{ route('teacher.classes') }}">Quản lý lịch</a></div>
    <div class="pb">
        <div id="dash-tkb" data-partial-url="{{ route('teacher.dashboard.tkb', ['week' => $weekDates[1]]) }}">
          @include('teacher.partials.dashboard-tkb', compact('weekSlots','weekDates'))
        </div>
    </div>
</div>

<style>
    .tkb-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
    .tkb{display:grid;grid-template-columns:repeat(7,minmax(130px,1fr));gap:8px;min-width:820px}
    .tkb-col{background:#fafbfc;border:1px solid var(--line);border-radius:10px;padding:8px}
    .tkb-col.today{background:#fff8e6;border-color:#f0c76e}
    .tkb-day{font-weight:600;font-size:12.5px;padding:2px 4px 8px;color:var(--muted);text-align:center;border-bottom:1px dashed var(--line);margin-bottom:8px}
    .tkb-col.today .tkb-day{color:var(--ink)}
    .tkb-slot{display:block;background:#fff;border:1px solid var(--line);border-radius:8px;padding:8px;margin-bottom:6px;font-size:12.5px;text-decoration:none;color:inherit;transition:.15s}
    .tkb-slot:hover{border-color:var(--primary);box-shadow:0 1px 4px rgba(0,0,0,.06)}
    .tkb-slot.is-done{background:#effcf3;border-color:#b7e6c7}
    .tkb-slot.is-off{background:#fdecec;border-color:#e7b3b3;opacity:.85}
    .tkb-chip{display:inline-block;padding:1px 6px;border-radius:999px;font-size:10.5px;font-weight:700;margin-left:4px;vertical-align:middle}
    .tkb-chip.b{background:#e3f2fd;color:#1565c0}
    .tkb-chip.p{background:#f3e5f5;color:#6a1b9a}
    .tkb-slot .t{font-weight:700;display:flex;align-items:center;justify-content:space-between;gap:6px}
    .tkb-slot .c{color:var(--ink);font-size:12px;margin-top:2px;display:flex;flex-wrap:wrap;align-items:center;gap:4px}
    .tkb-slot .c-name{flex:1 1 auto;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .tkb-slot .s{color:var(--muted);font-size:11px;margin-top:2px}
    .tkb-ic{display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;border-radius:50%;font-size:11px;font-weight:800;line-height:1;flex-shrink:0}
    .tkb-ic.v{background:var(--green,#2ea44f);color:#fff}
    .tkb-ic.x{background:var(--red,#d1242f);color:#fff}
    .tkb-empty{color:var(--muted);font-size:11.5px;text-align:center;padding:8px 4px}
</style>
@endsection
