@use('App\Support\Money')
<div class="cards cards-3">
  <div class="card">@include('partials.hint', ['text' => "Tổng học phí của các buổi đã điểm danh trong tháng đang chọn, của các lớp đang chọn: có mặt, học bù và vắng không phép đều tính tiền; vắng có phép và buổi nghỉ thì không.\nĐây là tiền ĐÁNG THU (= cột “Học phí” trong bảng)."])<div class="lbl">Học phí phát sinh</div><div class="val">{{ Money::short($cardCharged) }}</div><div class="sub">{{ $monthLabel }}</div></div>
  <div class="card">@include('partials.hint', ['text' => "Tổng tiền học sinh của các lớp đang chọn THỰC ĐÓNG trong tháng đang chọn (tính theo ngày ghi nhận đóng tiền), mỗi em chỉ tính một lần.\nTiền đóng được ghi theo học sinh, nên nếu em học nhiều lớp thì số này gồm cả tiền của lớp khác."])<div class="lbl">Doanh thu (đã thu)</div><div class="val green">{{ Money::short($cardCollected) }}</div><div class="sub">{{ $monthLabel }}</div></div>
  <div class="card">@include('partials.hint', ['text' => "Tổng tiền các học sinh của lớp đang chọn còn thiếu TÍNH ĐẾN HÔM NAY (cộng dồn mọi tháng, không chỉ tháng đang chọn) = học phí đã phát sinh − tiền đã đóng, chỉ cộng các em đang thiếu."])<div class="lbl">Đang nợ (hiện tại)</div><div class="val red">{{ Money::short($cardOwed) }}</div></div>
</div>

@forelse ($report as $r)
  <div class="panel">
    <div class="ph">
      <h3>{{ $r->class->name }} <span class="chip {{ $r->class->statusChip() }}" style="margin-left:6px">{{ $r->class->statusLabel() }}</span></h3>
      @if ($report->count() > 1)
        {{-- Chỉ hiện tổng riêng từng lớp khi xem nhiều lớp; lọc 1 lớp thì 3 thẻ trên đã đủ --}}
        <div style="font-size:12.5px;color:var(--muted)">Học phí: <b style="color:var(--ink)">{{ Money::vnd($r->chargedMonth) }}</b> · Đã thu: <b style="color:var(--green)">{{ Money::vnd($r->paidMonth) }}</b> · Đang nợ: <b style="color:var(--red)">{{ Money::vnd($r->owed) }}</b></div>
      @endif
    </div>
    <div class="pb">
      <div class="tablewrap">
      <table class="cardify">
        <thead><tr>
          <th>Học sinh</th><th>Đơn giá/buổi</th><th>Số buổi</th>
          <th>Học phí {{ $periodShort }}</th><th>Đã thu {{ $periodShort }}</th>
          <th>Đã thu (tổng)</th><th>Đang nợ</th>
        </tr></thead>
        <tbody>
          @forelse ($r->rows as $row)
            <tr>
              <td class="cardhead"><div class="stud"><div class="savatar">{{ $row->student->initials() }}</div>
                <div>
                  <a href="{{ route('teacher.student', $row->student->id) }}" style="font-weight:600;color:var(--ink);text-decoration:none">{{ $row->student->full_name }}</a>
                  <div class="r"><a href="{{ route('teacher.student', $row->student->id) }}" style="color:var(--brand);text-decoration:none">Chi tiết →</a></div>
                </div></div></td>
              <td class="money" data-label="Đơn giá/buổi">{{ Money::vnd($row->price) }}</td>
              <td data-label="Số buổi">{{ $row->sessionsMonth }} buổi</td>
              <td class="money" data-label="Học phí {{ $periodShort }}">{{ Money::vnd($row->chargedMonth) }}</td>
              <td class="money" style="color:var(--green)" data-label="Đã thu {{ $periodShort }}">{{ Money::vnd($row->paidMonth) }}</td>
              <td class="money" style="color:var(--muted)" data-label="Đã thu (tổng)">{{ Money::vnd($row->paid) }}</td>
              <td data-label="Đang nợ">
                @if ($row->balance > 0)<span class="chip r">−{{ Money::vnd($row->balance) }}</span>
                @else<span class="chip g">Đã đóng</span>@endif
              </td>
            </tr>
          @empty
            <tr><td colspan="7" class="r" style="padding:16px">Lớp chưa có học sinh.</td></tr>
          @endforelse
        </tbody>
        @if ($r->rows->isNotEmpty())
          <tfoot><tr class="rpt-total">
            <td class="cardhead"><b>Tổng lớp ({{ $r->rows->count() }} HS)</b></td>
            <td data-label=""></td>
            <td data-label="Số buổi">{{ $r->sessionsMonth }} buổi</td>
            <td class="money" data-label="Học phí {{ $periodShort }}">{{ Money::vnd($r->chargedMonth) }}</td>
            <td class="money" style="color:var(--green)" data-label="Đã thu {{ $periodShort }}">{{ Money::vnd($r->paidMonth) }}</td>
            <td data-label=""></td>
            <td data-label="Đang nợ">@if ($r->owed > 0)<span class="chip r">−{{ Money::vnd($r->owed) }}</span>@else<span class="chip g">Đã đóng</span>@endif</td>
          </tr></tfoot>
        @endif
      </table>
      </div>
    </div>
  </div>
@empty
  <div class="panel"><div class="pb r" style="padding:18px 16px">Không có lớp nào.</div></div>
@endforelse
