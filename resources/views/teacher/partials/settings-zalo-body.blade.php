@php($bots = $bots ?? collect())
@php($connected = $bots->isNotEmpty())
@php($linkedCount = $students->whereNotNull('zalo_chat_id')->count())
@php($kindMeta = [
  'payment' => ['💰','Học phí'], 'attendance' => ['🚫','Vắng/nghỉ'], 'comment' => ['📝','Nhận xét'],
  'manual' => ['✍️','Thủ công'], 'welcome' => ['👋','Hướng dẫn'], 'confirm' => ['✅','Xác nhận liên kết'], 'hint' => ['⚠️','Nhắc danh thiếp'],
])

{{-- ============ Hướng dẫn tạo bot ============ --}}
<details class="panel" style="margin-bottom:16px" {{ $connected ? '' : 'open' }}>
  <summary class="ph" style="cursor:pointer;list-style:none">
    <h3>📘 Hướng dẫn tạo bot Zalo (làm 1 lần mỗi bot)</h3>
  </summary>
  <div class="pb" style="padding:16px;line-height:1.6">
    <ol style="margin:0;padding-left:20px">
      <li>Mở Zalo, tìm <b>Zalo Bot Creator</b> (mini app chính thức của Zalo để tạo bot).</li>
      <li>Tạo một bot mới, đặt tên (ví dụ: tên trung tâm của bạn).</li>
      <li>Sao chép <b>Bot Token</b> mà Zalo cấp (dạng <code>1234...:abc-xyz</code>).</li>
      <li>Lấy <b>Deeplink của bot</b> (Zalo Bot Creator → Chia sẻ → Deeplink).</li>
      <li>Dán token + Deeplink vào ô <b>Thêm bot</b> bên dưới.</li>
    </ol>
    <div class="r" style="font-size:12px;margin-top:10px">
      ⚠️ <b>Mỗi bot Zalo chỉ nhận khoảng 50 người tương tác.</b> Khi đông phụ huynh, hãy tạo thêm bot và thêm vào đây — hệ thống sẽ <b>tự xoay</b>: phụ huynh mới được đưa sang bot còn chỗ. Việc nhận tin cần domain HTTPS công khai (<code>{{ parse_url(config('app.url'), PHP_URL_HOST) ?: 'tên miền của bạn' }}</code>).
    </div>
  </div>
</details>

{{-- ============ Thống kê tổng ============ --}}
@if ($connected && isset($zaloStats))
  @php($st = $zaloStats)
  <div class="panel" style="margin-bottom:16px">
    <div class="ph"><h3>📊 Thống kê · tháng {{ $st['monthLabel'] }}</h3></div>
    <div class="pb" style="padding:16px">
      <div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:14px">
        <div style="flex:1;min-width:130px;background:#fafbfc;border:1px solid var(--line);border-radius:12px;padding:12px 14px">
          <div class="r" style="font-size:12px">Tin đã gửi tháng này</div>
          <div style="font-size:22px;font-weight:800;line-height:1.2">{{ number_format($st['sentThisMonth']) }}</div>
          <div class="r" style="font-size:11.5px;margin-top:5px">Cộng mọi bot</div>
        </div>
        <div style="flex:1;min-width:130px;background:#fafbfc;border:1px solid var(--line);border-radius:12px;padding:12px 14px">
          <div class="r" style="font-size:12px">Người đã tương tác</div>
          <div style="font-size:22px;font-weight:800;line-height:1.2">{{ number_format($st['interactedPeople']) }}</div>
          <div class="r" style="font-size:11.5px;margin-top:5px">Phụ huynh đã nhắn bot</div>
        </div>
        <div style="flex:1;min-width:130px;background:#fafbfc;border:1px solid var(--line);border-radius:12px;padding:12px 14px">
          <div class="r" style="font-size:12px">Học sinh đã liên kết</div>
          <div style="font-size:22px;font-weight:800;line-height:1.2">{{ number_format($linkedCount) }} <span class="r" style="font-size:14px;font-weight:500">/ {{ number_format($students->count()) }}</span></div>
          <div class="r" style="font-size:11.5px;margin-top:5px">Sẽ nhận thông báo</div>
        </div>
      </div>
      <div class="r" style="font-size:12.5px;margin-bottom:6px">Tin đã gửi tháng này theo loại:</div>
      <div style="display:flex;flex-wrap:wrap;gap:6px">
        @forelse ($st['byKind'] as $kind => $count)
          @php($meta = $kindMeta[$kind] ?? ['•', $kind])
          <span style="font-size:12.5px;background:#f2f4f7;border:1px solid var(--line);border-radius:99px;padding:4px 10px">{{ $meta[0] }} {{ $meta[1] }}: <b>{{ number_format($count) }}</b></span>
        @empty
          <span class="r" style="font-size:12.5px">Chưa gửi tin nào trong tháng.</span>
        @endforelse
      </div>
    </div>
  </div>
@endif

{{-- ============ Hàng ngang: Bot Zalo + Loại thông báo ============ --}}
<div style="display:flex;flex-wrap:wrap;gap:16px;align-items:flex-start;margin-bottom:16px">

{{-- ============ Danh sách bot + xoay ============ --}}
<div class="panel" style="flex:2 1 520px;margin:0;min-width:0">
  <div class="ph">
    <h3>🤖 Bot Zalo ({{ $bots->count() }})</h3>
    <button type="button" class="btn primary" style="padding:6px 12px;font-size:13px"
            onclick="newBot(this)"
            data-action="{{ route('teacher.settings.zalo.bot.add', [], false) }}">+ Thêm bot</button>
  </div>
  <div class="pb" style="padding:16px">
    @if ($bots->isNotEmpty())
      @php($gridCols = 'grid-template-columns:1.6fr 1.3fr 0.9fr 108px;')
      <div style="overflow-x:auto">
        <div style="min-width:460px">
          {{-- Header cột --}}
          <div class="r" style="display:grid;{{ $gridCols }}gap:8px;align-items:end;font-size:11px;padding:0 2px 6px;border-bottom:1px solid var(--line)">
            <div>Bot</div><div>Liên kết</div><div>Tin/tháng</div><div style="text-align:right">Thao tác</div>
          </div>
          @foreach ($bots as $row)
            @php($bot = $row['bot'])
            @php($full = $row['linked'] >= $row['capacity'])
            @php($isActive = ($activeBotId ?? null) === $bot->id)
            @php($barColor = $row['peoplePercent'] >= 100 ? '#dc2626' : ($row['peoplePercent'] >= 80 ? '#d97706' : '#16a34a'))
            <div style="display:grid;{{ $gridCols }}gap:8px;align-items:center;padding:9px 2px;border-bottom:1px solid var(--line);{{ $bot->enabled ? '' : 'opacity:.6;' }}">
              {{-- Bot --}}
              <div style="display:flex;align-items:center;gap:6px;min-width:0">
                <span style="width:9px;height:9px;border-radius:50%;background:{{ $bot->enabled ? '#16a34a' : '#9aa1ab' }};flex:none"></span>
                <b style="font-size:12.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $bot->name ?: 'Bot #'.$bot->id }}</b>
                @if (! $bot->enabled)
                  <span class="chip n" style="font-size:10px;flex:none">Tắt</span>
                @elseif ($isActive)
                  <span class="chip g" style="font-size:10px;flex:none">Mới</span>
                @elseif ($full)
                  <span class="chip r" style="font-size:10px;flex:none">Đầy</span>
                @endif
              </div>
              {{-- Liên kết + thanh --}}
              <div>
                <div style="font-size:12px"><b>{{ $row['linked'] }}</b>/{{ $row['capacity'] }}</div>
                <div style="height:5px;background:#eceef1;border-radius:99px;overflow:hidden;margin-top:3px">
                  <div style="height:100%;width:{{ $row['peoplePercent'] }}%;background:{{ $barColor }}"></div>
                </div>
              </div>
              {{-- Tin/tháng --}}
              <div style="font-size:12.5px">{{ number_format($row['sentThisMonth']) }}</div>
              {{-- Sửa: mở popup (chứa cả bật/tắt + xoá) --}}
              <div style="text-align:right">
                <button type="button" class="btn" style="font-size:12.5px;padding:6px 14px"
                        onclick="editBot(this)"
                        data-action="{{ route('teacher.settings.zalo.bot.update', $bot->id, false) }}"
                        data-remove="{{ route('teacher.settings.zalo.bot.remove', $bot->id, false) }}"
                        data-name="{{ $bot->name }}"
                        data-link="{{ $bot->bot_link }}"
                        data-capacity="{{ $bot->capacity }}"
                        data-enabled="{{ $bot->enabled ? 1 : 0 }}"
                        data-has-token="{{ $bot->bot_token ? 1 : 0 }}">✏️ Sửa</button>
              </div>
            </div>
          @endforeach
        </div>
      </div>
    @else
      <div class="r" style="font-size:13px;margin-bottom:12px">Chưa có bot nào. Bấm <b>➕ Thêm bot</b> để bắt đầu gửi thông báo Zalo.</div>
    @endif

    {{-- ===== Popup thêm / sửa bot ===== --}}
    <div class="modal-backdrop" id="m-bot-edit">
      <form class="modal" id="bot-edit-form" method="POST" action="" data-refetch="#zalo-body" data-hide-modal-on-success style="width:460px;max-width:100%">
        @csrf
        <div class="mh"><h3 id="bot-edit-title">Sửa bot</h3><button type="button" class="x" onclick="closeModal(this)">&times;</button></div>
        <div class="mb">
          <div class="field">
            <label>Tên bot <span class="r" style="font-weight:400">(để quản lý)</span></label>
            <input type="text" name="name" id="bot-f-name" maxlength="120" placeholder="VD: Bot lớp Cô Trang" autocomplete="off"
                   style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
          </div>
          <div class="field">
            <label>Bot Token <span id="bot-f-token-req" style="color:var(--red)">*</span></label>
            <input type="text" name="zalo_bot_token" id="bot-f-token" autocomplete="off" placeholder="Dán Bot Token từ Zalo Bot Creator"
                   style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
            <div class="r" style="font-size:12px;margin-top:4px" id="bot-f-token-hint">Lưu mã hoá, không hiển thị lại.</div>
          </div>
          <div class="field">
            <label>Link mở bot — Deeplink (cho phụ huynh)</label>
            <input type="url" name="zalo_bot_link" id="bot-f-link" autocomplete="off" placeholder="https://bot.zaloplatforms.com/bots/..."
                   style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
          </div>
          <div class="field">
            <label>Giới hạn số người / bot</label>
            <input type="number" name="capacity" id="bot-f-capacity" value="50" min="1" max="10000"
                   style="width:140px;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
            <div class="r" style="font-size:12px;margin-top:4px">Zalo cho mỗi bot ~50 người. Khi đầy, phụ huynh mới tự chuyển sang bot kế tiếp.</div>
          </div>
          {{-- Bật/tắt bot (chỉ khi sửa) — KHÔNG dùng .field để tránh input{width:100%} --}}
          <div id="bot-f-enabled-row" style="margin-bottom:14px">
            <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer">
              <input type="checkbox" name="enabled" id="bot-f-enabled" value="1"
                     style="width:18px;height:18px;flex:none;margin:1px 0 0;accent-color:#16a34a">
              <span>
                <span style="font-weight:600;font-size:13px">Đang bật <span class="r" style="font-weight:400">(nhận phụ huynh mới &amp; gửi thông báo)</span></span>
                <span class="r" style="display:block;font-size:12px;margin-top:3px">Bỏ chọn để tạm tắt bot — không nhận người mới, không gửi tin.</span>
              </span>
            </label>
          </div>
        </div>
        <div class="mf">
          <button type="button" class="btn ghost" id="bot-f-delete" style="margin-right:auto;color:var(--red);border-color:#f0c9c9" onclick="deleteBot()">🗑 Xoá bot</button>
          <button type="button" class="btn ghost" onclick="closeModal(this)">Huỷ</button>
          <button type="submit" class="btn primary" id="bot-edit-submit">Lưu</button>
        </div>
      </form>
      {{-- Form xoá ẩn (riêng, vì không lồng được form trong form) --}}
      <form id="bot-delete-form" method="POST" action="" data-refetch="#zalo-body"
            data-confirm="Xoá bot này? Phụ huynh đang liên kết qua bot sẽ phải đăng ký lại." style="display:none">
        @csrf
      </form>
    </div>
    <script>
      window.editBot = function (btn) {
        var f = document.getElementById('bot-edit-form');
        f.action = btn.dataset.action;
        document.getElementById('bot-edit-title').textContent = 'Sửa bot';
        document.getElementById('bot-edit-submit').textContent = 'Lưu thay đổi';
        document.getElementById('bot-f-name').value = btn.dataset.name || '';
        var tk = document.getElementById('bot-f-token');
        tk.value = ''; tk.required = false;
        var hasToken = btn.dataset.hasToken === '1';
        tk.placeholder = hasToken ? '•••••••••••• (đã lưu)' : 'Dán Bot Token từ Zalo Bot Creator';
        document.getElementById('bot-f-token-req').style.display = 'none';
        document.getElementById('bot-f-token-hint').textContent = hasToken
          ? 'Đã có token. Để trống nếu không đổi, hoặc dán token mới để thay.'
          : 'Lưu mã hoá, không hiển thị lại.';
        document.getElementById('bot-f-link').value = btn.dataset.link || '';
        document.getElementById('bot-f-capacity').value = btn.dataset.capacity || 50;
        document.getElementById('bot-f-enabled').checked = btn.dataset.enabled === '1';
        document.getElementById('bot-f-enabled-row').style.display = '';
        var del = document.getElementById('bot-f-delete');
        del.style.display = '';
        document.getElementById('bot-delete-form').action = btn.dataset.remove || '';
        openModal('m-bot-edit');
      };
      window.newBot = function (btn) {
        var f = document.getElementById('bot-edit-form');
        f.action = btn.dataset.action;
        document.getElementById('bot-edit-title').textContent = 'Thêm bot mới';
        document.getElementById('bot-edit-submit').textContent = 'Thêm bot';
        document.getElementById('bot-f-name').value = '';
        var tk = document.getElementById('bot-f-token');
        tk.value = ''; tk.required = true;
        tk.placeholder = 'Dán Bot Token từ Zalo Bot Creator';
        document.getElementById('bot-f-token-req').style.display = '';
        document.getElementById('bot-f-token-hint').textContent = 'Lưu mã hoá, không hiển thị lại.';
        document.getElementById('bot-f-link').value = '';
        document.getElementById('bot-f-capacity').value = 50;
        document.getElementById('bot-f-enabled').checked = true;
        // Thêm mới: bot luôn bật, ẩn toggle + nút xoá.
        document.getElementById('bot-f-enabled-row').style.display = 'none';
        document.getElementById('bot-f-delete').style.display = 'none';
        openModal('m-bot-edit');
      };
      window.deleteBot = function () {
        var df = document.getElementById('bot-delete-form');
        if (!df.action) return;
        if (df.requestSubmit) df.requestSubmit(); else df.submit();
      };
    </script>
  </div>
</div>

{{-- ============ Loại thông báo tự động ============ --}}
<div class="panel" style="flex:1 1 280px;margin:0;min-width:0">
  <div class="ph"><h3>Loại thông báo tự động</h3></div>
  <div class="pb" style="padding:16px">
    <form method="POST" action="{{ route('teacher.settings.zalo.types', [], false) }}" data-refetch="#zalo-body">
      @csrf
      <label style="display:flex;align-items:center;gap:8px;padding:7px 0;font-size:14px;cursor:pointer">
        <input type="checkbox" name="zalo_notify_payment" value="1" @checked($me->zalo_notify_payment)> 💰 Báo khi ghi nhận học phí
      </label>
      <label style="display:flex;align-items:center;gap:8px;padding:7px 0;font-size:14px;cursor:pointer">
        <input type="checkbox" name="zalo_notify_attendance" value="1" @checked($me->zalo_notify_attendance)> 🚫 Báo khi con vắng / nghỉ
      </label>
      <label style="display:flex;align-items:center;gap:8px;padding:7px 0;font-size:14px;cursor:pointer">
        <input type="checkbox" name="zalo_notify_comment" value="1" @checked($me->zalo_notify_comment)> 📝 Báo khi có nhận xét mới
      </label>
      <div style="margin-top:10px"><button type="submit" class="btn primary">💾 Lưu</button></div>
      <div class="r" style="font-size:12px;margin-top:6px">Gửi thủ công (ở Danh sách học sinh) không phụ thuộc các mục này.</div>
    </form>
  </div>
</div>

</div>{{-- /hàng flex Bot + Loại thông báo --}}

{{-- ============ Trạng thái liên kết từng học sinh ============ --}}
<div class="panel">
  <div class="ph"><h3>Liên kết phụ huynh</h3></div>
  <div class="pb" style="padding:0">
    <div class="r" style="font-size:13px;padding:12px 16px 0">
      Gửi cho phụ huynh <b>link bot</b>. Phụ huynh nhắn <b>Mã tra cứu</b> của con (hoặc <b>SĐT phụ huynh</b> đã đăng ký) cho bot là nhận được thông báo.
    </div>
    <div style="overflow-x:auto">
      <table style="width:100%;border-collapse:collapse;font-size:14px;margin-top:8px">
        <thead>
          <tr style="text-align:left;border-bottom:1px solid var(--line)">
            <th style="padding:10px 16px">Học sinh</th>
            <th style="padding:10px 16px">Mã tra cứu</th>
            <th style="padding:10px 16px">Trạng thái</th>
            <th style="padding:10px 16px"></th>
          </tr>
        </thead>
        <tbody>
          @forelse ($students as $s)
            <tr style="border-bottom:1px solid var(--line)">
              <td style="padding:10px 16px">
                {{ $s->full_name }}
                <div class="r" style="font-size:12px">{{ $s->parent_phone ?: '—' }}</div>
              </td>
              <td style="padding:10px 16px">
                <code style="font-size:14px;font-weight:700;letter-spacing:.5px">{{ $s->student_code }}</code>
                <button type="button" class="btn" style="padding:2px 8px;margin-left:6px;font-size:12px"
                        onclick="navigator.clipboard?.writeText('{{ $s->student_code }}');this.textContent='✓'">Sao Chép</button>
              </td>
              <td style="padding:10px 16px">
                @if ($s->zalo_chat_id)
                  <span style="color:#16a34a;font-weight:600">✅ Đã liên kết</span>
                @else
                  <span class="r">Chưa liên kết</span>
                @endif
              </td>
              <td style="padding:10px 16px;text-align:right">
                @if ($s->zalo_chat_id)
                  <form method="POST" action="{{ route('teacher.settings.zalo.student.reset', $s->id, false) }}" data-refetch="#zalo-body"
                        data-confirm="Huỷ liên kết Zalo của {{ $s->full_name }}?">
                    @csrf
                    <button type="submit" class="btn" style="padding:4px 10px;font-size:12px">Huỷ liên kết</button>
                  </form>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="4" style="padding:20px 16px" class="r">Chưa có học sinh.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
</div>
