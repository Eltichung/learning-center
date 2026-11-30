@use('App\Support\Money')
<div class="pagehead">
  <div>
    <a class="backlink" href="{{ route('teacher.students') }}">← Học sinh</a>
    <h1>{{ $student->full_name }}
      @if ($student->status !== 'active')<span class="chip n" style="font-size:12px;vertical-align:middle">Ngừng hoạt động</span>@endif
    </h1>
    <p>{{ $grade ? 'Lớp '.$grade : '—' }}{{ $student->school ? ' · '.$student->school : '' }}</p>
  </div>
  <div style="display:flex;gap:8px;align-items:center">
    <form method="POST" action="{{ route('teacher.students.toggleStatus', ['id' => $student->id], false) }}"
          data-confirm="{{ $student->status === 'active' ? 'Ngừng hoạt động học sinh này? Sẽ không xuất hiện khi điểm danh.' : 'Kích hoạt lại học sinh này?' }}"
          data-refetch="#student-body">
      @csrf @method('PUT')
      @if ($student->status === 'active')
        <button class="btn ghost" type="submit">⏸ Ngừng hoạt động</button>
      @else
        <button class="btn ghost" type="submit" style="color:var(--green)">▶ Kích hoạt lại</button>
      @endif
    </form>
    <button class="btn primary" type="button" onclick='payFor({{ $student->id }}, @json($student->full_name), {{ $balance }})'>+ Ghi nhận đóng tiền</button>
  </div>
</div>

<div class="twocol">
  <div>
    <form class="panel" method="POST" action="{{ route('teacher.students.update', ['id' => $student->id], false) }}" data-refetch="#student-body">
      @csrf
      @method('PUT')
      <div class="ph"><h3>Thông tin & link tra cứu</h3></div>
      <div class="pb" style="padding:16px">
        <div class="field"><label>Họ tên <span style="color:var(--red)">*</span></label><input name="full_name" value="{{ old('full_name', $student->full_name) }}" required></div>
        <div class="field"><label>SĐT phụ huynh <span style="color:var(--red)">*</span></label><input name="parent_phone" value="{{ old('parent_phone', $student->parent_phone) }}" required></div>
        <div class="field"><label>Kênh liên lạc PH (Zalo / Facebook)</label>
          <input name="parent_contact" value="{{ old('parent_contact', $student->parent_contact) }}" placeholder="VD: zalo.me/0900..., fb.com/...">
          @php($pc = $student->parent_contact)
          @if ($pc)
            @php($url = \Illuminate\Support\Str::startsWith($pc, ['http://','https://']) ? $pc : (\Illuminate\Support\Str::contains($pc, ['fb.com','facebook.com','zalo.me']) ? 'https://'.$pc : null))
            @if ($url)<a href="{{ $url }}" target="_blank" style="font-size:12px;color:var(--brand)">↗ Mở liên lạc</a>@endif
          @endif
        </div>
        <div class="field">
          <label>Link tra cứu (slug do bạn tự đặt) <span style="color:var(--red)">*</span></label>
          <div class="slugrow"><div class="pre">lopthem.vn/{{ $prefix }}/</div><input name="student_code" value="{{ old('student_code', $student->student_code) }}" style="flex:1" required></div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;margin-top:6px">
          <button class="btn primary" type="submit">💾 Lưu thông tin</button>
          <a class="btn ghost sm" href="{{ route('parent.info', $student->student_code) }}" target="_blank">📋 Xem trang phụ huynh</a>
        </div>
      </div>
    </form>
  </div>
  <div>
    <div class="panel"><div class="ph"><h3>Công nợ @include('partials.hint', ['inline' => true, 'text' => "Số tiền học sinh này còn thiếu tính đến hôm nay = toàn bộ học phí đã phát sinh (các buổi có mặt, học bù, vắng không phép) − toàn bộ tiền đã đóng.\nDòng dưới quy số tiền nợ ra số buổi, theo đơn giá thấp nhất của em (ước tính, làm tròn)."])</h3></div><div class="pb" style="padding:16px">
      @if ($balance > 0)
        <div style="font-size:28px;font-weight:800;color:var(--red)">−{{ Money::vnd($balance) }}</div>
        <div class="r" style="margin-top:4px">{{ $unpaidSessions }} buổi chưa đóng × {{ Money::vnd($primaryPrice) }}</div>
      @else
        <div style="font-size:28px;font-weight:800;color:var(--green)">Đã đóng đủ</div>
        <div class="r" style="margin-top:4px">Không còn công nợ</div>
      @endif
    </div></div>
    <div class="panel"><div class="ph"><h3>Đơn giá / buổi</h3></div><div class="pb" style="padding:16px">
      @forelse ($enrollments as $en)
        <div class="prow"><div>{{ $en->name }}</div><b>{{ Money::vnd($en->price) }}</b></div>
      @empty
        <div class="prow r">Chưa ghi danh lớp nào.</div>
      @endforelse
    </div></div>
  </div>
</div>

{{-- Nhận xét học sinh (đa loại — mỗi loại 1 nhận xét theo ngày) --}}
<div class="panel"><div class="ph"><h3>Nhận xét học sinh</h3></div><div class="pb" style="padding:16px">
  <div style="margin-bottom:14px">
    @include('teacher.partials.comment-composer', ['sid' => $student->id, 'date' => now()->toDateString(), 'autoload' => true])
    <button type="button" class="btn primary cmt-save-inline" style="margin-top:12px">💬 Lưu nhận xét</button>
  </div>

  @forelse ($comments as $c)
    <div class="prow" style="align-items:flex-start">
      <div style="padding-right:12px">
        <div style="margin-bottom:3px;display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <span class="r">{{ \Illuminate\Support\Carbon::parse($c->comment_date)->format('d/m/Y') }}</span>
          @if ($c->type)<span class="chip {{ $c->type->color }}">{{ $c->type->icon }} {{ $c->type->name }}</span>@endif
          @if ($c->ratingLabel())<span class="chip {{ $c->ratingChip() }}">{{ $c->ratingLabel() }}</span>@endif
        </div>
        <div style="white-space:pre-line">{{ $c->body }}</div>
      </div>
      <form method="POST" action="{{ route('teacher.student.comments.delete', ['id' => $student->id, 'commentId' => $c->id], false) }}" data-confirm="Xoá nhận xét này?" style="flex:none"
            data-refetch="#student-body">
        @csrf @method('DELETE')
        <button class="btn ghost sm" type="submit" style="color:var(--red)">Xoá</button>
      </form>
    </div>
  @empty
    <div class="prow r">Chưa có nhận xét nào.</div>
  @endforelse
</div></div>

<div class="panel"><div class="ph"><h3>Lịch sử đóng tiền</h3></div><div class="pb">
  <table class="cardify">
    <thead><tr><th>Ngày</th><th>Số tiền</th><th>Hình thức</th><th>Ghi chú</th></tr></thead>
    <tbody>
      @forelse ($student->payments as $p)
        <tr>
          <td data-label="Ngày">{{ \Illuminate\Support\Carbon::parse($p->paid_at)->format('d/m/Y') }}</td>
          <td class="money" data-label="Số tiền">{{ Money::vnd($p->amount) }}</td>
          <td data-label="Hình thức">@if ($p->method === 'transfer')<span class="chip b">Chuyển khoản</span>@else<span class="chip n">Tiền mặt</span>@endif</td>
          <td class="r" data-label="Ghi chú">{{ $p->note }}</td>
        </tr>
      @empty
        <tr><td colspan="4" class="r" style="padding:16px">Chưa có lần đóng tiền nào.</td></tr>
      @endforelse
    </tbody>
  </table>
</div></div>

{{-- Bảng chấm công: lịch sử các buổi học --}}
<div class="panel"><div class="ph"><h3>Lịch sử điểm danh</h3>
  <div style="font-size:12px;color:var(--muted)">
    <b style="color:var(--green)">{{ $attSummary->present }}</b> có mặt ·
    <b style="color:var(--blue)">{{ $attSummary->makeup }}</b> học bù ·
    <b style="color:var(--amber)">{{ $attSummary->excused }}</b> vắng có phép ·
    <b style="color:var(--red)">{{ $attSummary->absent }}</b> vắng không phép
  </div>
</div><div class="pb">
  <div class="tablewrap">
  <table class="cardify">
    <thead><tr><th>Ngày</th><th>Lớp</th><th>Trạng thái</th><th>Thành tiền</th></tr></thead>
    <tbody>
      @forelse ($attendance as $a)
        @php($st = ['present'=>['Có mặt','g'],'makeup'=>['Học bù','b'],'excused'=>['Vắng có phép','a'],'absent'=>['Vắng không phép','r']][$a->status] ?? ['—','n'])
        <tr>
          <td data-label="Ngày">{{ $a->date ? \Illuminate\Support\Carbon::parse($a->date)->format('d/m/Y') : '—' }}</td>
          <td data-label="Lớp">{{ $a->class }}</td>
          <td data-label="Trạng thái"><span class="chip {{ $st[1] }}">{{ $st[0] }}</span></td>
          <td class="money" data-label="Thành tiền">{{ $a->amount > 0 ? Money::vnd($a->amount) : '0đ' }}</td>
        </tr>
      @empty
        <tr><td colspan="4" class="r" style="padding:16px">Chưa có buổi học nào được điểm danh.</td></tr>
      @endforelse
    </tbody>
  </table>
  </div>
</div></div>

{{-- Nhật ký bật/tắt hoạt động --}}
@if ($statusLogs->isNotEmpty())
<div class="panel"><div class="ph"><h3>Lịch sử bật/tắt hoạt động</h3></div><div class="pb">
  <table class="cardify">
    <thead><tr><th>Thời gian</th><th>Hành động</th><th>Người thực hiện</th></tr></thead>
    <tbody>
      @foreach ($statusLogs as $log)
        <tr>
          <td data-label="Thời gian">{{ $log->created_at->format('d/m/Y H:i') }}</td>
          <td data-label="Hành động">@if ($log->action === 'deactivate')<span class="chip n">Ngừng hoạt động</span>@else<span class="chip g">Kích hoạt lại</span>@endif</td>
          <td data-label="Người thực hiện">{{ optional($log->user)->name ?? '—' }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
</div></div>
@endif
