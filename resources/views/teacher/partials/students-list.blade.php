@use('App\Support\Money')
@php($zaloOn = $zaloOn ?? false)
<div class="tablewrap">
<table class="cardify tbl-fixed">
  <thead><tr>
    <th style="width:22%">@if ($zaloOn)<input type="checkbox" class="zalo-pick-all" aria-label="Chọn tất cả" style="margin-right:8px;vertical-align:middle">@endif Học sinh</th>
    <th style="width:15%">Lớp</th><th style="width:11%">SĐT phụ huynh</th><th style="width:11%">Mã tra cứu</th>
    @if ($zaloOn)<th style="width:13%">Zalo</th>@endif
    <th style="width:9%">Lượt xem</th><th style="width:9%">Công nợ</th><th style="width:9%">Hiện học phí PH</th><th style="width:92px"></th>
  </tr></thead>
  <tbody>
    @forelse ($students as $row)
      <tr>
        <td class="cardhead">
          <div class="stud" style="width:100%">
            @if ($zaloOn)<input type="checkbox" class="zalo-pick" value="{{ $row->student->id }}" aria-label="Chọn {{ $row->student->full_name }}" style="margin-right:6px">@endif
            <div class="savatar">{{ $row->student->initials() }}</div>
            <div><b>{{ $row->student->full_name }}</b>@if ($row->student->status !== 'active')<span class="chip n" style="margin-left:6px;font-size:11px">Ngừng HĐ</span>@endif
              <div class="r">{{ $row->grade ? 'Lớp '.$row->grade : '—' }}{{ $row->student->school ? ' · '.$row->student->school : '' }}</div>
            </div>
            <span class="row-acts">
              <a class="icon-act" href="{{ route('teacher.student', $row->student->id) }}" data-tip="Chi tiết">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
              </a>
              <a class="icon-act" href="#" onclick='copyLookup(@json(route("parent.info", $row->student->student_code)), this); return false;' data-tip="Copy link tra cứu">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="8" width="14" height="14" rx="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>
              </a>
            </span>
          </div>
        </td>
        @php($lopList = $row->classes->pluck('name')->values())
        @php($lopText = $lopList->join(', '))
        <td data-label="Lớp" class="cell-lop">
          <span class="lop-wrap">
            <span class="cell-ellipsis" title="{{ $lopText }}">{{ $lopList->first() ?: '—' }}</span>
            @if ($lopList->count() > 1)
              <button type="button" class="lop-more" title="{{ $lopText }}"
                onclick='showMoreList(this, @json($lopList->all()), @json($row->student->full_name))'>+{{ $lopList->count() - 1 }}</button>
            @endif
          </span>
        </td>
        <td data-label="SĐT phụ huynh">{{ $row->student->parent_phone ?: '—' }}</td>
        <td data-label="Mã tra cứu"><span class="chip n">{{ $row->student->student_code }}</span></td>
        @if ($zaloOn)
          <td data-label="Zalo">
            <span class="zalo-cell">
              @if ($row->student->zaloLinked())
                <span class="chip g">✅ Đã liên kết</span>
                <button type="button" class="btn ghost sm zalo-send-btn"
                        onclick="zaloSendOne({{ $row->student->id }})" title="Gửi tin cho phụ huynh">💬</button>
              @else
                <span class="chip n">⚪ Chưa</span>
              @endif
            </span>
          </td>
        @endif
        <td data-label="Lượt xem">
          <b>{{ $row->student->lookup_count }}</b> lượt
          @if ($row->student->last_viewed_at)<div class="r" style="font-size:11px;color:var(--muted)">gần nhất {{ $row->student->last_viewed_at->format('d/m/Y') }}</div>@endif
        </td>
        <td data-label="Công nợ">
          @if ($row->balance > 0)<span class="chip r">−{{ Money::vnd($row->balance) }}</span>
          @else<span class="chip g">Đã đóng</span>@endif
        </td>
        <td data-label="Hiện học phí PH">
          <form method="POST" action="{{ route('teacher.students.toggleShowFees', $row->student->id, false) }}"
                data-optimistic-toggle data-no-reload data-no-toast style="margin:0">
            @csrf @method('PUT')
            <button type="submit"
                    class="switch {{ $row->student->show_fees ? 'on' : '' }}"
                    role="switch"
                    aria-checked="{{ $row->student->show_fees ? 'true' : 'false' }}"
                    title="{{ $row->student->show_fees ? 'Đang hiện học phí trên PWA — bấm để ẩn' : 'Đang ẩn học phí trên PWA — bấm để hiện' }}">
              <span class="switch-knob"></span>
            </button>
          </form>
        </td>
        <td class="cardact" style="text-align:right"><a class="btn ghost sm" href="{{ route('teacher.student', $row->student->id) }}">Chi tiết</a></td>
      </tr>
    @empty
      <tr><td colspan="{{ $zaloOn ? 9 : 8 }}" class="r" style="padding:18px 16px">Không có học sinh phù hợp bộ lọc.</td></tr>
    @endforelse
  </tbody>
</table>
</div>
@include('partials.pagination', ['paginator' => $students])
