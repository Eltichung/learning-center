@extends('layouts.teacher')
@section('title','Import học sinh — Học Chưa?')

@section('content')
<a class="backlink" href="{{ route('teacher.students') }}">← Học sinh</a>
<div class="pagehead"><div>
  <h1>⬆ Import học sinh từ file CSV</h1>
  <p>Chọn file → xem trước &amp; sửa trực tiếp → bấm Xác nhận mới thêm vào lớp.</p>
</div></div>

@php($res = session('import_result'))
@if ($res)
  <div class="panel">
    <div class="ph">
      <h3>Kết quả import vào lớp “{{ $res['class_name'] }}”</h3>
      <a class="btn ghost sm" href="{{ route('teacher.class', $res['class_id']) }}">Xem lớp →</a>
    </div>
    <div class="pad">
      <div class="imp-stats">
        <span class="chip g">✓ Đã thêm {{ $res['created'] }} học sinh</span>
        @if (count($res['skipped']))<span class="chip r">✕ Bỏ qua {{ count($res['skipped']) }} dòng</span>@endif
      </div>
      @if ($res['limit_hit'])
        <div class="flash err" style="margin:12px 0 0">
          ⚠ Đã chạm giới hạn số học sinh của gói hiện tại. <a href="{{ route('billing.index') }}">→ Nâng cấp gói</a> để import tiếp.
        </div>
      @endif
    </div>
    @if (count($res['skipped']))
      <div class="tablewrap">
        <table class="cardify">
          <thead><tr><th>Dòng</th><th>Họ tên</th><th>Mã HS</th><th>Lý do bỏ qua</th></tr></thead>
          <tbody>
            @foreach ($res['skipped'] as $s)
              <tr>
                <td data-label="Dòng">{{ $s['line'] }}</td>
                <td data-label="Họ tên">{{ $s['name'] !== '' ? $s['name'] : '—' }}</td>
                <td data-label="Mã HS">{{ $s['code'] !== '' ? $s['code'] : '—' }}</td>
                <td data-label="Lý do" style="color:var(--red)">{{ $s['reason'] }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  </div>
@endif

<div class="imp-cols">
  <div class="panel">
    <div class="ph"><h3>1. Chọn lớp &amp; file</h3></div>
    <div class="pad">
      <div class="field">
        <label>Lớp nhận học sinh <span style="color:var(--red)">*</span></label>
        <div class="imp-class-row">
          <div id="import-class-box" data-partial-url="{{ route('teacher.students.import', ['partial' => 'classes', 'select_latest' => 1]) }}">
            @include('teacher.partials.import-class-select', compact('classes', 'selectLatest'))
          </div>
          <button type="button" class="btn ghost" onclick="newClass()">+ Tạo lớp mới</button>
        </div>
      </div>
      <div class="field" style="margin-bottom:0">
        <label>File CSV <span style="color:var(--red)">*</span></label>
        <input type="file" id="imp-file" accept=".csv,text/csv">
        <div class="imp-hint">Chọn file xong sẽ hiện bảng xem trước bên dưới — chưa có gì được lưu cho tới khi bạn bấm <b>Xác nhận</b>.</div>
      </div>
    </div>
  </div>

  <div class="panel">
    <div class="ph">
      <h3>2. Chuẩn bị file</h3>
      <a class="btn ghost sm" href="{{ route('teacher.students.import.template') }}">⬇ Tải file mẫu</a>
    </div>
    <div class="pad imp-guide">
      <p>Mở file mẫu bằng Excel / Google Sheets, <b>mỗi dòng 1 học sinh</b>, đúng thứ tự 4 cột:</p>
      <div class="imp-colmap">
        <div><b>A</b> Họ tên</div>
        <div><b>B</b> SĐT phụ huynh</div>
        <div><b>C</b> Mã HS</div>
        <div><b>D</b> Giá/buổi</div>
      </div>
      <ul>
        <li><b>Mã HS</b> là mã phụ huynh dùng để tra cứu — mỗi học sinh một mã, không trùng.</li>
        <li><b>Giá/buổi</b> ghi số: <code>120000</code>, <code>120.000</code> hoặc <code>120k</code>. Để trống → lấy đơn giá mặc định của lớp.</li>
        <li>SĐT bị Excel làm mất số 0 ở đầu vẫn được tự sửa lại.</li>
        <li>Lưu file dạng <b>CSV UTF-8</b> (Excel: Tệp → Lưu thành → “CSV UTF-8”) để không lỗi tiếng Việt.</li>
        <li>Tối đa 500 học sinh mỗi lần. Có thể sửa / xoá / thêm dòng ngay trên bảng xem trước.</li>
      </ul>
    </div>
  </div>
</div>

{{-- 3. Xem trước & chỉnh sửa (hiện sau khi chọn file) --}}
<div class="panel" id="imp-preview" hidden>
  <div class="ph">
    <h3>3. Xem trước &amp; chỉnh sửa</h3>
    <div class="imp-stats" id="imp-sum"></div>
  </div>
  <div class="tablewrap">
    <table class="cardify imp-prev">
      <thead><tr>
        <th style="width:44px">#</th><th>Họ tên</th><th>SĐT phụ huynh</th><th>Mã HS</th><th>Giá/buổi</th><th>Trạng thái</th><th style="width:44px"></th>
      </tr></thead>
      <tbody id="imp-tbody"></tbody>
    </table>
  </div>
  <div class="pad imp-prev-foot">
    <button type="button" class="btn ghost sm" onclick="impAddRow()">+ Thêm dòng</button>
    <span class="imp-hint" style="margin:0">Dòng lỗi sẽ <b>không</b> được import — sửa trực tiếp trong ô hoặc bấm 🗑 để xoá.</span>
    <div class="imp-actions">
      <button type="button" class="btn ghost" onclick="impReset()">Huỷ</button>
      <button type="button" class="btn primary" id="imp-confirm" onclick="impConfirm()" disabled>Xác nhận import</button>
    </div>
  </div>
</div>

{{-- Form gửi thật (submit native) — các dòng gửi dạng JSON để không vướng max_input_vars của PHP --}}
<form id="imp-commit" method="POST" action="{{ route('teacher.students.import.store', [], false) }}" data-no-ajax hidden>
  @csrf
  <input type="hidden" name="class_id">
  <input type="hidden" name="rows_json">
</form>

@include('partials.class-modal', ['classRefetch' => '#import-class-box'])

<script>
(function(){
  var PREVIEW = @json(route('teacher.students.import.preview', [], false));
  var rows = [];            // [{name, phone, code, price}] — nguồn dữ liệu của bảng
  var last = null;          // kết quả kiểm tra gần nhất từ server
  var timer = null, seq = 0;
  var $ = function(id){ return document.getElementById(id); };
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function classId(){ var s = document.querySelector('#import-class-box select'); return s ? s.value : ''; }
  function fmt(n){ return Number(n || 0).toLocaleString('vi-VN') + 'đ'; }

  async function callPreview(fd){
    var my = ++seq;
    fd.append('class_id', classId());
    var res, data = null;
    try {
      res = await fetch(PREVIEW, { method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': getCsrfToken() } });
      data = await res.json().catch(function(){ return null; });
    } catch (e) { if (my === seq) toast('Lỗi mạng — vui lòng thử lại', 'error'); return null; }
    if (my !== seq) return null;                       // đã có yêu cầu mới hơn
    if (!res.ok) { toast((data && data.message) || ('Lỗi ' + res.status), 'error'); return null; }
    return data;
  }

  async function previewFile(file){
    var fd = new FormData(); fd.append('file', file);
    showLoader();
    var data = await callPreview(fd);
    hideLoader();
    if (!data) { $('imp-file').value = ''; return; }
    rows = data.rows.map(function(r){ return { name: r.name, phone: r.phone, code: r.code, price: r.price }; });
    buildTable();
    applyResult(data);
    $('imp-preview').hidden = false;
    $('imp-preview').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function revalidate(delay){
    clearTimeout(timer);
    setConfirm(null);                                  // đang kiểm tra → khoá nút xác nhận
    timer = setTimeout(async function(){
      var fd = new FormData(); fd.append('rows_json', JSON.stringify(rows));
      var data = await callPreview(fd);
      if (data && data.rows.length === rows.length) applyResult(data);
    }, delay == null ? 450 : delay);
  }

  function cell(i, k, label, ph, mode){
    return '<td data-label="' + label + '"><input data-i="' + i + '" data-k="' + k + '" value="' + esc(rows[i][k]) + '"' +
      (ph ? ' placeholder="' + ph + '"' : '') + (mode ? ' inputmode="' + mode + '"' : '') + ' autocomplete="off"></td>';
  }
  function buildTable(){
    $('imp-tbody').innerHTML = rows.map(function(r, i){
      return '<tr data-i="' + i + '">' +
        '<td class="cardhead imp-no">#' + (i + 1) + '</td>' +
        cell(i, 'name', 'Họ tên', 'Họ tên') +
        cell(i, 'phone', 'SĐT phụ huynh', '09…', 'tel') +
        cell(i, 'code', 'Mã HS', 'Mã tra cứu') +
        cell(i, 'price', 'Giá/buổi', 'Giá lớp', 'numeric') +
        '<td data-label="Trạng thái" class="imp-st"><span class="chip n">Đang kiểm tra…</span></td>' +
        '<td class="cardact"><button type="button" class="btn ghost sm imp-del" data-i="' + i + '" title="Xoá dòng">🗑</button></td>' +
      '</tr>';
    }).join('') || '<tr><td colspan="7" class="r" style="padding:16px;text-align:center">Không còn dòng nào — bấm “+ Thêm dòng” hoặc chọn file khác.</td></tr>';
  }

  function applyResult(data){
    last = data;
    var trs = $('imp-tbody').querySelectorAll('tr[data-i]');
    data.rows.forEach(function(r, i){
      var tr = trs[i]; if (!tr) return;
      var st = tr.querySelector('.imp-st');
      if (r.error) {
        st.innerHTML = '<span class="imp-err">⚠ ' + esc(r.error) + '</span>';
      } else {
        var note = (rows[i].price === '' && r.price_value != null) ? ' <span class="imp-note">giá lớp ' + fmt(r.price_value) + '</span>' : '';
        st.innerHTML = '<span class="chip g">✓ Hợp lệ</span>' + note;
      }
      tr.classList.toggle('has-err', !!r.error && !r.empty);
    });
    var sum = '<span class="chip g">✓ ' + data.valid + ' hợp lệ</span>';
    if (data.invalid) sum += '<span class="chip r">⚠ ' + data.invalid + ' dòng lỗi</span>';
    if (data.remaining != null) sum += '<span class="chip n">Gói còn ' + data.remaining + ' chỗ</span>';
    $('imp-sum').innerHTML = sum;
    setConfirm(data);
  }

  function setConfirm(data){
    var b = $('imp-confirm');
    if (!data) { b.disabled = true; b.textContent = 'Đang kiểm tra…'; return; }
    b.disabled = data.valid === 0;
    b.textContent = data.valid === 0 ? 'Chưa có dòng hợp lệ'
      : 'Xác nhận import ' + data.valid + ' học sinh' + (data.invalid ? ' (bỏ qua ' + data.invalid + ' dòng lỗi)' : '');
  }

  // Sửa ô → cập nhật dữ liệu + kiểm tra lại (không vẽ lại bảng để không mất con trỏ)
  document.addEventListener('input', function(e){
    var inp = e.target.closest('#imp-tbody input[data-k]'); if (!inp) return;
    rows[+inp.dataset.i][inp.dataset.k] = inp.value;
    revalidate();
  });
  document.addEventListener('click', function(e){
    var del = e.target.closest('#imp-tbody .imp-del'); if (!del) return;
    rows.splice(+del.dataset.i, 1);
    buildTable(); revalidate(0);
  });
  // Đổi lớp (giá mặc định khác) hoặc vừa tạo lớp mới → kiểm tra lại
  document.addEventListener('change', function(e){ if (e.target.closest('#import-class-box') && rows.length) revalidate(0); });
  document.addEventListener('lt:refetched', function(e){ if (e.detail && e.detail.container && e.detail.container.id === 'import-class-box' && rows.length) revalidate(0); });

  $('imp-file').addEventListener('change', function(){ if (this.files[0]) previewFile(this.files[0]); });

  window.impAddRow = function(){
    rows.push({ name: '', phone: '', code: '', price: '' });
    buildTable(); revalidate(0);
    var inputs = $('imp-tbody').querySelectorAll('tr[data-i="' + (rows.length - 1) + '"] input');
    if (inputs[0]) inputs[0].focus();
  };
  window.impReset = function(){
    rows = []; last = null; clearTimeout(timer); seq++;
    $('imp-file').value = ''; $('imp-tbody').innerHTML = ''; $('imp-preview').hidden = true;
  };
  window.impConfirm = function(){
    if (!classId()) { toast('Vui lòng chọn lớp nhận học sinh (hoặc tạo lớp mới).', 'error'); return; }
    var send = rows.filter(function(r){ return (r.name + r.phone + r.code + r.price).trim() !== ''; });
    if (!send.length) return;
    var f = $('imp-commit');
    f.querySelector('[name=class_id]').value = classId();
    f.querySelector('[name=rows_json]').value = JSON.stringify(send);
    var b = $('imp-confirm'); b.disabled = true; b.textContent = 'Đang import…';
    window.removeEventListener('beforeunload', guard);
    f.submit();
  };
  // Đang có bảng xem trước chưa xác nhận mà rời trang → hỏi lại
  function guard(e){ if (rows.length) { e.preventDefault(); e.returnValue = ''; } }
  window.addEventListener('beforeunload', guard);
  // Quay lại bằng Back (bfcache) → bỏ trạng thái "Đang import…"
  window.addEventListener('pageshow', function(){ if (last) setConfirm(last); });
})();
</script>
@endsection
