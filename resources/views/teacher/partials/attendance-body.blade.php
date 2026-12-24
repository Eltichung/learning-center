@use('App\Support\Money')
@php($base = route('teacher.attendance'))
<div class="pagehead">
  <div><h1>Điểm danh</h1>
    <p>{{ $class?->name ?? 'Chưa có lớp' }} · {{ $weekLabel }}
      @if ($session && $session->attendance_submitted_at)
        · <span style="color:var(--green)">đã điểm danh {{ \Illuminate\Support\Carbon::parse($session->attendance_submitted_at)->format('H:i d/m/Y') }}</span>
      @endif
    </p>
  </div>
  <div style="display:flex;gap:8px;align-items:center">
    @if ($session && ! $session->trashed() && $session->type !== 'off')
      @if ($session->attendance_submitted_at)
        <form method="POST" action="{{ route('teacher.attendance.reset', ['session' => $session->id], false) }}"
              data-confirm="Hoàn tác điểm danh buổi {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }}? Toàn bộ điểm danh của buổi này sẽ bị xoá và {{ \App\Support\Money::vnd($chargedTotal ?? 0) }} được gỡ khỏi công nợ. Các lần đã đóng tiền không bị ảnh hưởng."
              style="display:inline;margin:0">
          @csrf
          <button type="submit" class="btn ghost" title="Dùng khi điểm danh nhầm — hoàn tác xong mới báo nghỉ hoặc xoá buổi được">↩ Hoàn tác điểm danh</button>
        </form>
      @else
        <button type="button" class="btn ghost" onclick="openOffModal('{{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }}')">🔴 Báo cả lớp nghỉ</button>
      @endif
    @endif
    @if ($session && ! $session->trashed() && ! $session->attendance_submitted_at)
      <form method="POST" action="{{ route('teacher.sessions.delete', $session->id, false) }}"
            data-confirm="Xóa buổi {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }} khỏi lịch? Chỉ xóa được buổi chưa điểm danh."
            data-refetch="#att-body" style="display:inline;margin:0">
        @csrf @method('DELETE')
        <button type="submit" class="btn ghost" style="color:var(--red)">🗑 Xóa buổi</button>
      </form>
    @endif
  </div>
</div>

<div class="filterbar">
  <select data-refetch="#att-body" data-nav-param="class_id" data-nav-base="{{ $base }}" data-nav-reset="session_id">
    @foreach ($classList as $c)
      <option value="{{ $c->id }}" @selected($class && $c->id === $class->id)>{{ $c->name }}</option>
    @endforeach
  </select>
  <div class="weeknav" style="margin:0">
    <a class="btn ghost sm" href="{{ $base }}?class_id={{ $class?->id }}&week={{ $weekStart->copy()->subWeek()->toDateString() }}" data-refetch="#att-body">◀</a>
    <span class="wlabel" style="padding:0 6px">{{ $weekStart->format('d/m') }} – {{ $weekEnd->format('d/m') }}</span>
    <a class="btn ghost sm" href="{{ $base }}?class_id={{ $class?->id }}&week={{ $weekStart->copy()->addWeek()->toDateString() }}" data-refetch="#att-body">▶</a>
  </div>
  @if ($class)
    <button type="button" class="btn ghost sm" onclick="openModal('m-new-session')">+ Tạo buổi thủ công</button>
  @endif
</div>

@if ($class)
{{-- Modal tạo buổi học thủ công --}}
<div class="modal-backdrop" id="m-new-session">
  <form class="modal" method="POST" action="{{ route('teacher.sessions.create', [], false) }}" style="width:420px"
        data-refetch="#att-body" data-hide-modal-on-success>
    @csrf
    <input type="hidden" name="class_id" value="{{ $class->id }}">
    <div class="mh"><h3>Tạo buổi học thủ công</h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
    <div class="mb">
      <div class="field"><label>Lớp</label><input value="{{ $class->name }}" disabled></div>
      <div class="field"><label>Ngày <span style="color:var(--red)">*</span></label>
        <input type="date" name="date" required value="{{ $weekStart->toDateString() }}">
      </div>
      <div class="grid2">
        <div class="field"><label>Bắt đầu</label>
          <input type="time" name="start_time" value="{{ optional($class->schedules->first())->start_time ? \Illuminate\Support\Carbon::parse($class->schedules->first()->start_time)->format('H:i') : '17:30' }}">
        </div>
        <div class="field"><label>Kết thúc</label>
          <input type="time" name="end_time" value="{{ optional($class->schedules->first())->end_time ? \Illuminate\Support\Carbon::parse($class->schedules->first()->end_time)->format('H:i') : '19:00' }}">
        </div>
      </div>
      @php($hasPendingOff = $pendingOffs->isNotEmpty())
      <div class="field"><label>Loại buổi <span style="color:var(--red)">*</span></label>
        <select name="type" id="ns-type" required>
          <option value="makeup" {{ $hasPendingOff ? 'selected' : 'disabled' }}>Buổi bù{{ $hasPendingOff ? '' : ' (chưa có buổi nghỉ cần bù)' }}</option>
          <option value="boost" {{ $hasPendingOff ? '' : 'selected' }}>Buổi tăng cường</option>
          <option value="regular">Buổi thường</option>
        </select>
      </div>
      <div class="field ns-makeup-field" id="ns-makeup-field" {{ $hasPendingOff ? '' : 'hidden' }}>
        <label>Bù cho buổi nghỉ <span style="color:var(--red)">*</span></label>
        <select name="makeup_for_id" id="ns-makeup-for">
          @foreach ($pendingOffs as $off)
            <option value="{{ $off->id }}">
              {{ \Illuminate\Support\Carbon::parse($off->date)->format('d/m/Y') }}
              @if ($off->start_time) · {{ \Illuminate\Support\Carbon::parse($off->start_time)->format('H:i') }}–{{ \Illuminate\Support\Carbon::parse($off->end_time)->format('H:i') }}@endif
              @if ($off->note) — {{ \Illuminate\Support\Str::limit($off->note, 40) }}@endif
            </option>
          @endforeach
        </select>
      </div>
    </div>
    <div class="mf"><button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button><button type="submit" class="btn primary">Tạo buổi</button></div>
  </form>
</div>
<script>
  (function(){
    var t = document.getElementById('ns-type');
    var f = document.getElementById('ns-makeup-field');
    var s = document.getElementById('ns-makeup-for');
    if (!t || !f) return;
    function sync(){
      var isMk = t.value === 'makeup';
      f.hidden = ! isMk;
      if (s) s.required = isMk;
    }
    t.addEventListener('change', sync);
    sync();
  })();
</script>
@endif

@if ($sessions->isEmpty())
  <div class="note">Tuần này lớp chưa có buổi học nào. Chọn tuần khác hoặc tạo buổi học.</div>
@else
  {{-- Tabs: các buổi trong tuần --}}
  <div class="tabs">
    @foreach ($sessions as $s)
      @php($offNoMakeup = $s->type === 'off' && (int) $s->makeups_count === 0 && ! $s->no_makeup)
      @php($isTrashed = $s->trashed())
      <a class="tab {{ $session && $s->id === $session->id ? 'on' : '' }} {{ $offNoMakeup ? 'pending-makeup' : '' }}"
         @if ($isTrashed) style="opacity:.55" @endif
         href="{{ $base }}?class_id={{ $class->id }}&week={{ $weekStart->toDateString() }}&session_id={{ $s->id }}"
         data-refetch="#att-body"
         @if ($offNoMakeup) title="Buổi nghỉ chưa xếp lịch học bù"
         @elseif ($s->type === 'makeup' && $s->makeupFor) title="Bù cho buổi nghỉ {{ \Illuminate\Support\Carbon::parse($s->makeupFor->date)->format('d/m/Y') }}"
         @endif>
        <div>
          {{ \Illuminate\Support\Carbon::parse($s->date)->format('d/m') }}
          @switch($s->type)
            @case('boost') ( Tăng cường ) @break
            @case('makeup') ( Bù ) @break
            @case('off') ( {{ $s->offLabel() }} ){!! $offNoMakeup ? ' ⚠' : '' !!} @break
          @endswitch
          @if ($s->attendance_submitted_at)<span class="dot-done">✓</span>@endif
          @if ($isTrashed)<span style="color:var(--red);font-size:11px;font-weight:700"> 🗑 đã xóa</span>@endif
        </div>
        @if ($s->start_time && $s->end_time)
          <div class="tab-time">{{ \Illuminate\Support\Carbon::parse($s->start_time)->format('H:i') }}–{{ \Illuminate\Support\Carbon::parse($s->end_time)->format('H:i') }}</div>
        @endif
      </a>
    @endforeach
  </div>

  @if ($session && $session->trashed())
    <div class="note" style="background:var(--red-soft);color:var(--red)">
      🗑 Buổi {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }}@if ($session->start_time) · {{ \Illuminate\Support\Carbon::parse($session->start_time)->format('H:i') }}–{{ \Illuminate\Support\Carbon::parse($session->end_time)->format('H:i') }}@endif đã bị <b>xóa</b>. Khôi phục để dùng lại (điểm danh / tính tiền).
    </div>
    <form method="POST" action="{{ route('teacher.sessions.restore', $session->id, false) }}" data-refetch="#att-body" style="margin-top:6px">
      @csrf
      <button type="submit" class="btn primary">↩ Khôi phục buổi</button>
    </form>
  @elseif ($session && $session->type !== 'off')
    <div class="note">💡 Mặc định tất cả <b>Có mặt</b>. Có mặt / học bù / <b>vắng không phép</b> đều tính <b>1 buổi</b> theo đơn giá. Chỉ <b>vắng có phép</b> được miễn. Sửa người vắng rồi Lưu.</div>

    <div class="att-cols">
      <div>
        <form id="att-form" method="POST" action="{{ route('teacher.attendance.submit', ['session' => $session->id], false) }}"
              data-confirm="Xác nhận lưu điểm danh buổi {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }}?"
              data-refetch="#att-body">
          @csrf
          <div class="panel"><div class="pb">
            <div class="tablewrap">
            <table class="attgrid cardify" id="att-table">
              <thead><tr><th style="width:50%">Học sinh · Điểm danh</th><th style="width:120px">Đơn giá</th><th>Thành tiền</th><th style="width:132px">Nhận xét</th></tr></thead>
              <tbody>
                @forelse ($rows as $row)
                  <tr data-price="{{ $row->price }}">
                    <td class="cardhead">
                      <div class="att-cell" style="display:flex;align-items:center;gap:14px">
                        <div class="stud" style="flex:1;min-width:0"><div class="savatar">{{ $row->student->initials() }}</div>{{ $row->student->full_name }}</div>
                        <input type="hidden" name="status[{{ $row->student->id }}]" value="{{ $row->status }}">
                        <div class="seg" style="flex:0 0 auto">
                          <span data-val="present" class="p {{ $row->status==='present' ? 'on' : '' }}">Có mặt</span>
                          <span data-val="excused" class="e {{ $row->status==='excused' ? 'on' : '' }}">Vắng có phép</span>
                          <span data-val="absent"  class="a {{ $row->status==='absent'  ? 'on' : '' }}">Vắng không phép</span>
                        </div>
                      </div>
                    </td>
                    <td class="money" data-label="Đơn giá">{{ Money::vnd($row->price) }}</td>
                    <td class="money thanhtien" data-label="Thành tiền">{{ Money::vnd($row->price) }}</td>
                    <td class="cardact">
                      @php($sd = \Illuminate\Support\Carbon::parse($session->date)->toDateString())
                      <button type="button" class="cmt-open-btn"
                              data-sid="{{ $row->student->id }}" data-name="{{ $row->student->full_name }}" data-date="{{ $sd }}"
                              title="Nhận xét học sinh">
                        @if ($row->comments->isNotEmpty())
                          <span class="cmt-has">Xem nhận xét</span>
                        @else
                          <span class="cmt-add-plain">💬 Nhận xét</span>
                        @endif
                      </button>
                    </td>
                  </tr>
                @empty
                  <tr><td colspan="4" class="r" style="padding:16px">Lớp chưa có học sinh.</td></tr>
                @endforelse
              </tbody>
            </table>
            </div>
          </div></div>

          {{-- Nút submit ngay dưới bảng điểm danh --}}
          <div style="display:flex;justify-content:space-between;align-items:center">
              <button type="submit" class="btn primary">{{ $session->attendance_submitted_at ? 'Cập nhật điểm danh' : 'Lưu điểm danh' }}</button>
            <div style="font-size:13px;color:var(--muted)">Tổng buổi này: <b style="color:var(--ink)" id="att-total">{{ $rows->whereIn('status', \App\Models\StudentSession::BILLABLE)->count() }} học sinh · {{ Money::vnd($total) }}</b></div>
          </div>
        </form>
      </div>

      {{-- Log lịch sử — cột phải, ngang bảng điểm danh --}}
      <div>
        <div class="panel">
          <div class="ph"><h3>Lịch sử điểm danh{{ $logs->count() ? ' (' . $logs->count() . ' lần)' : '' }}</h3></div>
          <div class="pb" style="padding:6px 14px">
            @forelse ($logs as $lg)
              <div class="prow">
                <div>{{ $lg->created_at->format('H:i · d/m/Y') }}
                  <div class="r">
                    @if ($lg->action === 'reset')
                      gỡ {{ \App\Support\Money::vnd($lg->total_amount) }} khỏi công nợ
                    @else
                      {{ $lg->attendedCount() }} có mặt · {{ $lg->absentCount() }} vắng · {{ \App\Support\Money::vnd($lg->total_amount) }}
                    @endif
                    {{ $lg->user?->name ? ' · ' . $lg->user->name : '' }}
                  </div>
                </div>
                @switch ($lg->action)
                  @case('submit')<span class="chip g">Lần đầu</span>@break
                  @case('reset')<span class="chip n">Hoàn tác</span>@break
                  @default<span class="chip a">Cập nhật</span>
                @endswitch
              </div>
            @empty
              <div class="r" style="padding:10px 0">Chưa điểm danh lần nào.</div>
            @endforelse
          </div>
        </div>
      </div>
    </div>

    {{-- Modal: nhận xét nhanh cho học sinh (đặt NGOÀI #att-form, không refetch để giữ trạng thái điểm danh) --}}
    <div class="modal-backdrop" id="m-comment">
      <div class="modal" style="width:560px">
        <div class="mh"><h3>Nhận xét — <span id="cmt-stud-name"></span></h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
        <div class="mb">
          @include('teacher.partials.comment-composer', ['sid' => '', 'date' => \Illuminate\Support\Carbon::parse($session->date)->toDateString()])
        </div>
        <div class="mf"><button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button><button type="button" class="btn primary cmt-modal-save">💬 Lưu nhận xét</button></div>
      </div>
    </div>

    {{-- Bài học buổi này — full width, dưới đáy --}}
    <form style="margin-top:20px" id="lesson-form" method="POST" action="{{ route('teacher.session.lesson', ['session' => $session->id], false) }}" data-refetch="#att-body">
      @csrf @method('PUT')
      <div class="panel">
        <div class="ph">
          <h3>📝 Bài học buổi này</h3>
          <div style="display:flex;gap:8px;align-items:center">
            <a href="{{ route('teacher.lessons', ['class_id' => $class->id, 'week' => $weekStart->toDateString()]) }}" class="linklike" style="font-size:12px">Giáo án cả tuần →</a>
            <button type="button" class="btn ghost sm" id="lesson-edit-btn" onclick="editLesson()">✏️ Chỉnh sửa</button>
          </div>
        </div>
        <div class="pb" style="padding:14px 16px">
          <div class="field">
            <label>Tiêu đề <span class="r" style="font-weight:400">(tối đa 100 kí tự)</span></label>
            <textarea name="title" id="lesson-title" rows="4" maxlength="100" placeholder="VD: Ôn tập chương 1" disabled>{{ $session->title }}</textarea>
          </div>
          <div class="field" style="margin-bottom:12px">
            <label>Chi tiết bài học</label>
            <textarea name="content" id="lesson-content" rows="12" maxlength="5000" placeholder="Nội dung đã dạy, bài tập về nhà..." disabled>{{ $session->content }}</textarea>
          </div>
          <div id="lesson-actions" style="display:none;gap:8px;align-items:center">
            <button type="submit" class="btn primary sm" id="lesson-save-btn">💾 Lưu bài học</button>
            <button type="button" class="btn ghost sm" id="lesson-cancel-btn" onclick="cancelLesson()">Huỷ</button>
          </div>
        </div>
      </div>
    </form>
  @elseif ($session && $session->type === 'off')
    <div class="note">🔴 Buổi này là <b>buổi nghỉ</b> — không điểm danh, không tính tiền.
      @if ($session->note) <br>Lý do: {{ $session->note }}@endif
    </div>
    @php($makeups = $session->makeups()->orderBy('date')->get())
    @if ($makeups->isNotEmpty())
      <div class="note">🔵 Buổi học bù:
        @foreach ($makeups as $mk)
          <a href="{{ $base }}?class_id={{ $class->id }}&week={{ \Illuminate\Support\Carbon::parse($mk->date)->startOfWeek()->toDateString() }}&session_id={{ $mk->id }}" data-refetch="#att-body">{{ \Illuminate\Support\Carbon::parse($mk->date)->format('d/m/Y') }}</a>@if (! $loop->last), @endif
        @endforeach
      </div>
    @elseif ($session->no_makeup)
      <div class="note">⚫ Buổi này đã được đánh dấu <b>không cần học bù</b> — coi như bỏ buổi dạy.</div>
      <form method="POST" action="{{ route('teacher.attendance.noMakeup', ['session' => $session->id], false) }}"
            data-confirm="Bỏ đánh dấu — buổi này sẽ cần xếp học bù lại?"
            style="margin-top:6px" data-refetch="#att-body">
        @csrf
        <button type="submit" class="btn ghost">↩ Bỏ đánh dấu (cần học bù lại)</button>
      </form>
    @else
      {{-- Chưa có buổi bù: cho phép xếp lịch bù, bỏ luôn, hoặc hoàn tác --}}
      <form id="makeup-form" method="POST" action="{{ route('teacher.attendance.makeup', ['session' => $session->id], false) }}"
            data-confirm="Xác nhận thêm buổi học bù?"
            style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;margin:10px 0"
            oninput="buildMakeupConfirm(this)" data-refetch="#att-body">
        @csrf
        <div class="field" style="margin:0;min-width:150px">
          <label style="font-size:12px">Ngày học bù</label>
          <input type="date" name="makeup_date" required>
        </div>
        <div class="field" style="margin:0;min-width:110px">
          <label style="font-size:12px">Bắt đầu</label>
          <input type="time" name="start_time" value="{{ $session->start_time ? \Illuminate\Support\Carbon::parse($session->start_time)->format('H:i') : '17:30' }}">
        </div>
        <div class="field" style="margin:0;min-width:110px">
          <label style="font-size:12px">Kết thúc</label>
          <input type="time" name="end_time" value="{{ $session->end_time ? \Illuminate\Support\Carbon::parse($session->end_time)->format('H:i') : '19:00' }}">
        </div>
        <button type="submit" class="btn primary sm">➕ Thêm buổi học bù</button>
      </form>

      <form method="POST" action="{{ route('teacher.attendance.noMakeup', ['session' => $session->id], false) }}"
            data-confirm="Bỏ hẳn buổi {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }} — sẽ không cần học bù?"
            style="margin-top:6px" data-refetch="#att-body">
        @csrf
        <button type="submit" class="btn ghost">🚫 Không cần học bù (bỏ buổi)</button>
      </form>

      <form method="POST" action="{{ route('teacher.attendance.unoff', ['session' => $session->id], false) }}"
            data-confirm="Hoàn tác buổi nghỉ {{ \Illuminate\Support\Carbon::parse($session->date)->format('d/m/Y') }} về buổi học bình thường?"
            style="margin-top:6px" data-refetch="#att-body">
        @csrf
        <button type="submit" class="btn ghost">↩ Hoàn tác (chuyển về buổi học)</button>
      </form>
    @endif
  @endif
@endif

{{-- Modal: báo cả lớp nghỉ --}}
@if ($session)
<div class="modal-backdrop" id="m-off">
  <form class="modal" method="POST" action="{{ route('teacher.attendance.off', ['session' => $session->id], false) }}" style="width:460px"
        data-refetch="#att-body" data-hide-modal-on-success>
    @csrf
    <div class="mh"><h3>Báo cả lớp nghỉ</h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
    <div class="mb">
      <div class="note" style="margin-top:0">Buổi <b id="off-date"></b> sẽ được đánh dấu <b>nghỉ</b> — cả lớp không bị tính tiền buổi này.</div>
      <div class="field"><label>Loại nghỉ</label>
        <div style="display:flex;gap:18px;padding-top:2px">
          <label style="display:inline-flex;align-items:center;gap:6px;font-weight:500;cursor:pointer"><input type="radio" name="off_kind" value="normal" checked> <p style="min-width:100px">Nghỉ thường</p></label>
          <label style="display:inline-flex;align-items:center;gap:6px;font-weight:500;cursor:pointer"><input type="radio" name="off_kind" value="holiday"> <p style="min-width:100px">Nghỉ lễ</p></label>
        </div>
      </div>
      <div class="field"><label>Lý do nghỉ (tuỳ chọn)</label>
        <input name="reason" placeholder="VD: Cô bận việc, nghỉ lễ..." autocomplete="off"></div>
      <div class="field"><label>Ngày học bù (tuỳ chọn)</label>
        <input type="date" name="makeup_date">
        <div class="r" style="font-size:12px;color:var(--muted);margin-top:4px">Để trống nếu chưa xếp được lịch bù. Buổi bù sẽ tính tiền như buổi học bình thường.</div>
      </div>
      <div class="grid2">
        <div class="field"><label>Giờ bù · Bắt đầu</label>
          <input type="time" name="start_time" value="{{ $session && $session->start_time ? \Illuminate\Support\Carbon::parse($session->start_time)->format('H:i') : '17:30' }}">
        </div>
        <div class="field"><label>Giờ bù · Kết thúc</label>
          <input type="time" name="end_time" value="{{ $session && $session->end_time ? \Illuminate\Support\Carbon::parse($session->end_time)->format('H:i') : '19:00' }}">
        </div>
      </div>
    </div>
    <div class="mf"><button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button><button type="submit" class="btn primary">Xác nhận nghỉ</button></div>
  </form>
</div>
@endif
