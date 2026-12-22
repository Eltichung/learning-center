@extends('layouts.teacher')
@section('title','Học sinh — LớpThêm')
@use('App\Support\Money')

@section('content')
<style>
/* Danh sách HS: cột cố định, chữ dài thì cắt + tooltip + nút "+N" xem thêm (desktop; mobile vẫn là thẻ) */
@media(min-width:641px){
  #students-list table.tbl-fixed{table-layout:fixed}
  #students-list table.tbl-fixed td{overflow:hidden;vertical-align:middle}
  /* Ô "Học sinh" chứa icon tooltip — không cắt để tooltip hiện đủ (tên vẫn cắt nhờ .stud b) */
  #students-list table.tbl-fixed td.cardhead{overflow:visible}
  #students-list table.tbl-fixed td.cardact{white-space:nowrap}
  #students-list table.tbl-fixed .stud{min-width:0}
  #students-list table.tbl-fixed .stud > div{min-width:0}
  #students-list table.tbl-fixed .stud b{display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  #students-list .lop-wrap{width:100%}
  #students-list .lop-wrap .cell-ellipsis{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
}
.lop-wrap{display:flex;align-items:center;gap:6px;min-width:0}
.zalo-cell{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}
.zalo-cell .zalo-send-btn{flex:none;padding:2px 8px;font-size:12px}
.lop-more{flex:none;padding:1px 7px;border-radius:20px;border:1px solid var(--line);background:#f5f6f8;font-size:11px;font-weight:700;color:var(--muted);cursor:pointer;line-height:1.7}
.lop-more:hover{border-color:var(--brand);color:var(--brand-ink)}
.more-pop{position:absolute;z-index:200;background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 6px 20px rgba(0,0,0,.18);padding:9px 11px;max-width:280px;font-size:13px;line-height:1.5}
.more-pop-title{font-weight:700;font-size:12px;color:var(--muted);margin-bottom:5px}
.more-pop-item{padding:2px 0}
/* Radio trong modal gửi Zalo: không bị kéo giãn full-width (.field input{width:100%}) */
#m-zalo-send .field input[type=radio]{width:auto;flex:none;margin:0;accent-color:var(--brand);cursor:pointer}
#m-zalo-send .field label[style]{font-weight:400}
</style>
<div class="pagehead"><div><h1>Học sinh</h1><p>{{ $students->total() }} học sinh</p></div>
  <div class="pagehead-actions">
    @if ($zaloOn ?? false)<button class="btn ghost" type="button" onclick="zaloSendAll()">💬 Gửi Zalo tất cả</button>@endif
    <a class="btn ghost" href="{{ route('teacher.students.import') }}">⬆ Import CSV</a>
    <button class="btn primary" type="button" onclick="openModal('m-student')">+ Thêm học sinh</button>
  </div>
</div>

<form class="filterbar" method="GET" action="{{ route('teacher.students') }}" data-refetch="#students-list">
  <select name="class_id" onchange="this.form.requestSubmit()">
    <option value="">Tất cả lớp</option>
    @foreach ($classList as $c)<option value="{{ $c->id }}" @selected($classId === $c->id)>{{ $c->name }}</option>@endforeach
  </select>
  <select name="status" onchange="this.form.requestSubmit()">
    <option value="active" @selected($status === 'active')>Hoạt động</option>
    <option value="inactive" @selected($status === 'inactive')>Ngừng HĐ</option>
    <option value="" @selected($status === '')>Tất cả trạng thái</option>
  </select>
  <select name="pay_status" onchange="this.form.requestSubmit()">
    <option value="">Tất cả công nợ</option>
    <option value="unpaid" @selected($payStatus === 'unpaid')>Còn nợ</option>
    <option value="paid" @selected($payStatus === 'paid')>Đã đóng</option>
  </select>
  <select name="fee_visibility" onchange="this.form.requestSubmit()">
    <option value="">Học phí PH: Tất cả</option>
    <option value="shown" @selected(($feeVisibility ?? '') === 'shown')>Đang hiện</option>
    <option value="hidden" @selected(($feeVisibility ?? '') === 'hidden')>Đang ẩn</option>
  </select>
  @if ($zaloOn ?? false)
  <select name="zalo" onchange="this.form.requestSubmit()">
    <option value="">Zalo: Tất cả</option>
    <option value="linked" @selected(($zalo ?? '') === 'linked')>Đã liên kết</option>
    <option value="unlinked" @selected(($zalo ?? '') === 'unlinked')>Chưa liên kết</option>
  </select>
  @endif
  <input class="search-box" name="q" value="{{ $q }}" placeholder="Tên / mã...">
  <button class="btn primary sm" type="submit">Lọc</button>
  @if ($classId || $status !== 'active' || $payStatus || ($feeVisibility ?? '') || ($zalo ?? '') || $q !== '')<a class="btn ghost sm" href="{{ route('teacher.students') }}" data-refetch="#students-list">Xoá lọc</a>@endif
</form>

<div class="panel"><div class="pb">
  <div id="students-list" data-partial-url="{{ route('teacher.students.partial', request()->query()) }}">
    @include('teacher.partials.students-list', compact('students', 'zaloOn'))
  </div>
</div></div>

@if ($zaloOn ?? false)
{{-- Thanh batch: hiện khi chọn ≥1 học sinh --}}
<div id="zalo-bulk-bar" style="display:none;position:sticky;bottom:12px;z-index:30;margin-top:12px;background:var(--brand);color:#fff;border-radius:12px;padding:10px 14px;align-items:center;justify-content:space-between;gap:12px;box-shadow:0 4px 16px rgba(0,0,0,.18)">
  <span>Đã chọn <b id="zalo-bulk-count">0</b> học sinh</span>
  <span style="display:flex;gap:8px">
    <button type="button" class="btn" style="background:#fff;color:var(--brand-ink)" onclick="zaloSendSelected()">💬 Gửi Zalo</button>
    <button type="button" class="btn" style="background:transparent;color:#fff;border:1px solid rgba(255,255,255,.6)" onclick="zaloClearSel()">Bỏ chọn</button>
  </span>
</div>

{{-- Modal gửi tin Zalo --}}
<div class="modal-backdrop" id="m-zalo-send">
  <form class="modal" method="POST" action="{{ route('teacher.students.zalo.send', [], false) }}"
        data-refetch="#students-list" data-hide-modal-on-success>
    @csrf
    <div class="mh"><h3>Gửi tin Zalo cho phụ huynh</h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
    <div class="mb">
      <input type="hidden" name="scope" id="zsend-scope" value="selected">
      <input type="hidden" name="ids" id="zsend-ids" value="">
      <input type="hidden" name="class_id" value="{{ $classId }}">
      <input type="hidden" name="status" value="{{ $status }}">
      <input type="hidden" name="q" value="{{ $q }}">
      <div id="zsend-target" class="r" style="font-size:13px;margin-bottom:10px"></div>
      <div class="field">
        <label>Loại tin</label>
        <label style="display:flex;gap:8px;align-items:center;padding:6px 0;cursor:pointer"><input type="radio" name="type" value="fee" checked onchange="zaloSendTypeChange()"> 💰 Nhắc học phí <span class="r" style="font-size:12px">(tự tạo từ công nợ)</span></label>
        <label style="display:flex;gap:8px;align-items:center;padding:6px 0;cursor:pointer"><input type="radio" name="type" value="comment" onchange="zaloSendTypeChange()"> 📝 Nhận xét mới nhất</label>
        <label style="display:flex;gap:8px;align-items:center;padding:6px 0;cursor:pointer"><input type="radio" name="type" value="custom" onchange="zaloSendTypeChange()"> 📢 Tin tự do</label>
      </div>
      <div class="field" id="zsend-body-wrap" style="display:none">
        <label>Nội dung tin tự do</label>
        <textarea name="body" rows="4" maxlength="2000" placeholder="VD: Thứ Hai tuần sau lớp nghỉ lễ, phụ huynh lưu ý ạ."></textarea>
      </div>
      <div class="r" style="font-size:12px">Chỉ gửi cho phụ huynh <b>đã liên kết</b> Zalo. Bé chưa liên kết / không có nợ-nhận xét sẽ được bỏ qua.</div>
    </div>
    <div class="mf"><button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button><button type="submit" class="btn primary">Gửi</button></div>
  </form>
</div>
@endif

{{-- Popup thêm học sinh --}}
<div class="modal-backdrop" id="m-student">
  <form class="modal" method="POST" action="{{ route('teacher.students.store', [], false) }}"
        data-refetch="#students-list" data-hide-modal-on-success data-reset-on-success>
    @csrf
    <div class="mh"><h3>Thêm học sinh</h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
    <div class="mb">
      <div class="field"><label>Họ tên <span style="color:var(--red)">*</span></label><input name="full_name" required placeholder="VD: Nguyễn Bảo An"></div>
      <div class="grid2">
        <div class="field"><label>Mã tra cứu (slug) <span style="color:var(--red)">*</span></label><input name="student_code" required placeholder="VD: an-toan9"></div>
        <div class="field"><label>SĐT phụ huynh <span style="color:var(--red)">*</span></label><input name="parent_phone" required placeholder="09xxxxxxxx"></div>
      </div>
      <div class="field"><label>Kênh liên lạc PH (Zalo / link Facebook)</label><input name="parent_contact" placeholder="VD: 0900xxx (Zalo) hoặc fb.com/..."></div>
      <div class="grid2">
        <div class="field"><label>Thêm vào lớp <span style="color:var(--red)">*</span></label>
          <select name="class_id" required onchange="fillClassPrice(this)"><option value="">— Chọn lớp —</option>@foreach ($classList as $c)<option value="{{ $c->id }}" data-price="{{ $c->default_price ?: 120000 }}">{{ $c->name }}</option>@endforeach</select></div>
        <div class="field"><label>Đơn giá / buổi (VNĐ) <span style="color:var(--red)">*</span></label>
          <input class="money-input" data-target="price_per_session" inputmode="numeric" placeholder="120.000" required>
          <input type="hidden" name="price_per_session" value="120000">
        </div>
      </div>
    </div>
    <div class="mf"><button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button><button type="submit" class="btn primary">Thêm học sinh</button></div>
  </form>
</div>

@push('scripts')
<script>
// Copy link trang tra cứu của phụ huynh
function copyLookup(url, el){
  var done = function(){ toast('✓ Đã copy link tra cứu', 'success'); };
  var fail = function(){ window.prompt('Copy link tra cứu:', url); };
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(url).then(done).catch(fail);
  } else {
    fail();
  }
}
// Toggle show_fees: dùng chung ajaxSubmit (form data-optimistic-toggle data-no-reload)

// Chọn lớp -> tự fill đơn giá mặc định của lớp đó
function fillClassPrice(sel){
  var opt = sel.options[sel.selectedIndex];
  var p = opt ? opt.getAttribute('data-price') : null;
  if(!p) return;
  var form = sel.closest('form');
  var hidden = form.querySelector('input[type=hidden][name="price_per_session"]');
  var disp = form.querySelector('.money-input[data-target="price_per_session"]');
  if(hidden) hidden.value = p;
  if(disp) disp.value = window.fmtMoney ? window.fmtMoney(p) : p;
}

/* ===== Gửi tin Zalo hàng loạt ===== */
var zaloSel = new Set();
document.addEventListener('change', function(e){
  var t = e.target; if(!t || !t.classList) return;
  if(t.classList.contains('zalo-pick')){
    if(t.checked) zaloSel.add(t.value); else zaloSel.delete(t.value);
    zaloUpdateBar();
  } else if(t.classList.contains('zalo-pick-all')){
    document.querySelectorAll('.zalo-pick').forEach(function(cb){ cb.checked = t.checked; if(t.checked) zaloSel.add(cb.value); else zaloSel.delete(cb.value); });
    zaloUpdateBar();
  }
});
function zaloUpdateBar(){
  var bar = document.getElementById('zalo-bulk-bar'); if(!bar) return;
  var c = document.getElementById('zalo-bulk-count'); if(c) c.textContent = zaloSel.size;
  bar.style.display = zaloSel.size>0 ? 'flex' : 'none';
}
function zaloClearSel(){ zaloSel.clear(); document.querySelectorAll('.zalo-pick, .zalo-pick-all').forEach(function(cb){ cb.checked=false; }); zaloUpdateBar(); }
function zaloOpenSend(scope, ids){
  var s=document.getElementById('zsend-scope'); if(!s) return;
  s.value=scope;
  document.getElementById('zsend-ids').value = ids||'';
  var t=document.getElementById('zsend-target');
  if(scope==='all'){ t.textContent='Gửi cho TẤT CẢ phụ huynh đã liên kết (theo bộ lọc hiện tại).'; }
  else { var n=(ids||'').split(',').filter(Boolean).length; t.textContent='Gửi cho '+n+' học sinh đã chọn.'; }
  openModal('m-zalo-send');
}
function zaloSendSelected(){ if(zaloSel.size===0){ toast('Chưa chọn học sinh nào','error'); return; } zaloOpenSend('selected', Array.from(zaloSel).join(',')); }
function zaloSendAll(){ zaloOpenSend('all',''); }
function zaloSendOne(id){ zaloOpenSend('selected', String(id)); }
function zaloSendTypeChange(){
  var r=document.querySelector('#m-zalo-send input[name=type]:checked'); if(!r) return;
  var w=document.getElementById('zsend-body-wrap'); if(w) w.style.display = (r.value==='custom')?'block':'none';
}
/* Popover "+N": xem đầy đủ danh sách (vd nhiều lớp) — không làm xê dịch bảng */
function showMoreList(el, items, name){
  closeMorePop();
  var pop=document.createElement('div'); pop.className='more-pop'; pop.id='more-pop';
  var t=document.createElement('div'); t.className='more-pop-title'; t.textContent = name ? ('Lớp — '+name) : 'Chi tiết'; pop.appendChild(t);
  (items||[]).forEach(function(x){ var d=document.createElement('div'); d.className='more-pop-item'; d.textContent='• '+x; pop.appendChild(d); });
  document.body.appendChild(pop);
  var r=el.getBoundingClientRect();
  var left=window.scrollX+r.left, pw=pop.offsetWidth, vw=document.documentElement.clientWidth;
  if(left+pw > window.scrollX+vw-8) left = window.scrollX+vw-pw-8;
  pop.style.top=(window.scrollY+r.bottom+4)+'px'; pop.style.left=Math.max(8,left)+'px';
  setTimeout(function(){ document.addEventListener('click', closeMorePopOnOutside, true); window.addEventListener('scroll', closeMorePop, true); },0);
}
function closeMorePop(){ var p=document.getElementById('more-pop'); if(p) p.remove(); document.removeEventListener('click', closeMorePopOnOutside, true); window.removeEventListener('scroll', closeMorePop, true); }
function closeMorePopOnOutside(e){ var p=document.getElementById('more-pop'); if(p && !p.contains(e.target) && !(e.target.classList && e.target.classList.contains('lop-more'))) closeMorePop(); }

/* Bảng render lại (lọc / phân trang / sau khi gửi) -> đồng bộ lại lựa chọn theo checkbox đang tick */
(function(){
  var zsl=document.getElementById('students-list'); if(!zsl || !window.MutationObserver) return;
  new MutationObserver(function(){
    zaloSel.clear();
    document.querySelectorAll('.zalo-pick:checked').forEach(function(cb){ zaloSel.add(cb.value); });
    zaloUpdateBar();
  }).observe(zsl, {childList:true});
})();
</script>
@endpush
@endsection
