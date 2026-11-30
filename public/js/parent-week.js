/* ===== Lịch sử theo tuần (trang phụ huynh) =====
   Dữ liệu thật do Laravel truyền qua window.LT_WEEKS (JSON).
   Nếu không có, dùng dữ liệu mẫu để vẫn xem được giao diện. */
const WD = ['T2','T3','T4','T5','T6','T7','CN'];
const STATUS = {
  present:{ic:'✓',cls:'present',lab:'Có mặt'},
  makeup :{ic:'↻',cls:'makeup', lab:'Học bù'},
  absent :{ic:'✕',cls:'absent', lab:'Vắng không phép'},
  excused:{ic:'△',cls:'excused',lab:'Vắng có phép'},
  off    :{ic:'–',cls:'off',    lab:'Nghỉ'},
  holiday:{ic:'⚑',cls:'holiday',lab:'Nghỉ lễ'},
  study  :{ic:'•',cls:'study',  lab:'Sắp học'}
};

const DEMO_WEEKS = [
  {label:'Tuần 25 – 31/05/2026', days:['25','26','27','28','29','30','31'],
   st:[['present'],null,['present'],null,['excused'],null,null], time:'17:30'},
  {label:'Tuần 01 – 07/06/2026', days:['01','02','03','04','05','06','07'],
   st:[['off'],null,['present','present'],null,['present'],null,['makeup']], time:'17:30'},
  {label:'Tuần 08 – 14/06/2026', days:['08','09','10','11','12','13','14'],
   st:[['study'],null,['study'],null,['study'],null,null], time:'17:30'}
];

const WEEKS = (window.LT_WEEKS && window.LT_WEEKS.length) ? window.LT_WEEKS : DEMO_WEEKS;
const PRICE_K = window.LT_PRICE_K || 120;          // đơn giá/buổi (nghìn đồng)
let wIdx = (typeof window.LT_WEEK_INDEX === 'number') ? window.LT_WEEK_INDEX : 1;

/* Escape HTML — chống XSS khi ghép chuỗi vào innerHTML (vd tên lớp do GV nhập) */
function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
/* Chuẩn hoá st cũ (string|null) và mới (array|null) về array */
function stArr(v){ return v == null ? [] : (Array.isArray(v) ? v : [v]); }
/* Priority chọn màu ô khi có nhiều ca: vắng nổi trước, rồi nghỉ/lễ, rồi học, cuối là sắp học */
function pickCls(arr){
  const order = ['absent','excused','off','holiday','makeup','present','study'];
  for (const key of order){ if (arr.includes(key)) return STATUS[key].cls; }
  return 'none';
}
/* Style chip trạng thái ở bảng "Chi tiết buổi học" — khớp màu với ô lưới */
function badgeStyle(st){
  switch(st){
    case 'present':
    case 'makeup':  return 'background:var(--green-soft);color:var(--green)';
    case 'absent':  return 'background:var(--red-soft);color:var(--red)';
    case 'excused': return 'background:#fff;color:var(--red);border:1px solid #e0a3a3';
    case 'off':     return 'background:#eef0f3;color:var(--muted)';
    case 'study':   return 'background:var(--blue-soft);color:var(--blue)';
    case 'holiday': return 'background:var(--amber-soft);color:var(--amber);border:1px solid var(--amber)';
    default:        return 'background:var(--red-soft);color:var(--red)';
  }
}

function cellHtml(wd, date, st){
  const arr = stArr(st);
  if(!arr.length) return '<div class="wcell none"><div class="wd">'+wd+'</div><div class="dn">'+date+'</div></div>';
  const cls = pickCls(arr);
  const ics = arr.map(k => '<span>'+(STATUS[k]?.ic || '')+'</span>').join('');
  return '<div class="wcell '+cls+'"><div class="wd">'+wd+'</div><div class="dn">'+date+'</div><div class="ws">'+ics+'</div></div>';
}
function gridHtml(w){ return w.days.map((d,i)=>cellHtml(WD[i], d, w.st[i])).join(''); }

function renderThisWeek(){
  const g = document.getElementById('thisweek-grid');
  if(g) g.innerHTML = gridHtml(WEEKS[wIdx] || WEEKS[0]);
}

/* Ẩn/hiện bảng chú thích màu */
function toggleLegend(btn){
  const w = btn.closest('.weeklegend-wrap');
  if(!w) return;
  const open = w.classList.toggle('open');
  btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  const lbl = btn.querySelector('.lbl');
  if(lbl) lbl.textContent = open ? 'Ẩn chú thích màu' : 'Xem chú thích màu';
}
window.toggleLegend = toggleLegend;

function renderHistory(){
  const w = WEEKS[wIdx];
  const lab = document.getElementById('weekLabel'); if(!lab || !w) return;
  lab.textContent = w.label;
  document.getElementById('histGrid').innerHTML = gridHtml(w);
  document.getElementById('wprev').disabled = (wIdx <= 0);
  document.getElementById('wnext').disabled = (wIdx >= WEEKS.length - 1);

  const subj = esc(w.subj || 'Buổi học');
  let det='', np=0, no=0, nbAbsent=0, nbExcused=0;
  w.days.forEach(function(d,i){
    const arr = stArr(w.st[i]); if(!arr.length) return;
    const mo = (w.mo && w.mo[i]) ? w.mo[i] : '';
    const dayTimes = (w.times && w.times[i]) ? w.times[i] : [];
    arr.forEach(function(st, k){
      const s = STATUS[st];
      const t = dayTimes[k] || w.time;
      det += '<div class="prow"><div>'+WD[i]+' '+d+(mo?'/'+mo:'')+'<div class="r">'+
             (st==='holiday' ? 'Nghỉ lễ' : st==='off' ? 'Cô cho nghỉ' : (t?t+' · ':'')+subj)+'</div></div>'+
             '<span class="badge" style="'+badgeStyle(st)+'">'+s.lab+'</span></div>';
      if(st==='present'||st==='makeup') np++;
      else if(st==='off'||st==='holiday') no++;
      else if(st==='absent') nbAbsent++;
      else if(st==='excused') nbExcused++;
    });
  });
  if(!det) det = '<div class="prow" style="color:var(--muted)"><div>Không có buổi nào trong tuần này</div></div>';
  document.getElementById('histDetail').innerHTML = det;
  document.getElementById('histSummary').innerHTML =
    '<div class="prow"><div>Buổi đã học (gồm bù)</div><b>'+np+'</b></div>'+
    '<div class="prow"><div>Buổi nghỉ</div><b>'+no+'</b></div>'+
    '<div class="prow"><div>Vắng không phép (tính tiền)</div><b>'+nbAbsent+'</b></div>'+
    '<div class="prow"><div>Vắng có phép (miễn)</div><b>'+nbExcused+'</b></div>'+
    '<div class="prow"><div>Tiền phát sinh tuần này</div><b>'+((np+nbAbsent)*PRICE_K).toLocaleString('vi-VN')+'.000đ</b></div>';
}
function weekStep(n){
  wIdx = Math.min(WEEKS.length - 1, Math.max(0, wIdx + n));
  renderHistory();
}
