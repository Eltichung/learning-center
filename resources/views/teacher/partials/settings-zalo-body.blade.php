@php($connected = ! empty($me->zalo_bot_token))
@php($enabled = (bool) $me->zalo_enabled)
@php($linkedCount = $students->whereNotNull('zalo_chat_id')->count())

{{-- ============ Hướng dẫn tạo bot ============ --}}
<details class="panel" style="margin-bottom:16px" {{ $connected ? '' : 'open' }}>
  <summary class="ph" style="cursor:pointer;list-style:none">
    <h3>📘 Hướng dẫn tạo bot Zalo (làm 1 lần)</h3>
  </summary>
  <div class="pb" style="padding:16px;line-height:1.6">
    <ol style="margin:0;padding-left:20px">
      <li>Mở Zalo, tìm <b>Zalo Bot Creator</b> (mini app chính thức của Zalo để tạo bot).</li>
      <li>Tạo một bot mới, đặt tên (ví dụ: tên trung tâm của bạn).</li>
      <li>Sao chép <b>Bot Token</b> mà Zalo cấp (dạng <code>1234...:abc-xyz</code>).</li>
      <li>Dán token vào ô bên dưới và bấm <b>Kết nối</b>.</li>
      <li>Lấy <b>Deeplink của bot</b> (Zalo Bot Creator → Chia sẻ → Deeplink), dán vào ô <b>Link mở bot</b> để gửi cho phụ huynh — phụ huynh nhắn <b>Mã tra cứu</b> của con (hoặc SĐT đã đăng ký) cho bot là xong.</li>
    </ol>
    <div class="r" style="font-size:12px;margin-top:10px">
      Lưu ý: việc nhận tin phụ huynh cần domain HTTPS công khai (bản chạy thật tại
      <code>{{ parse_url(config('app.url'), PHP_URL_HOST) ?: 'tên miền của bạn' }}</code>).
    </div>
  </div>
</details>

<div class="twocol">
  {{-- ============ Kết nối bot (1 form, 1 nút Lưu) ============ --}}
  <div class="panel">
    <div class="ph"><h3>Kết nối bot</h3></div>
    <div class="pb" style="padding:16px">
      @if ($connected)
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:14px">
          <span style="width:10px;height:10px;border-radius:50%;background:#16a34a;display:inline-block"></span>
          <div style="font-weight:700">Đã kết nối{{ $me->zalo_bot_name ? ' · '.$me->zalo_bot_name : '' }}</div>
        </div>
      @endif

      <form method="POST" action="{{ route('teacher.settings.zalo.save', [], false) }}" data-refetch="#zalo-body">
        @csrf
        <div class="field">
          <label>Bot Token @unless($connected)<span style="color:var(--red)">*</span>@endunless</label>
          <input type="text" name="zalo_bot_token" @unless($connected)required @endunless
                 placeholder="{{ $connected ? 'Đang kết nối — để trống nếu không đổi token' : 'Dán Bot Token từ Zalo Bot Creator' }}" autocomplete="off"
                 style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
          <div class="r" style="font-size:12px;margin-top:4px">Lấy ở Zalo Bot Creator (Zalo gửi Bot Token). Lưu mã hoá, không hiển thị lại.</div>
        </div>

        <div class="field">
          <label>Link mở bot — Deeplink (cho phụ huynh)</label>
          <input type="url" name="zalo_bot_link" value="{{ $me->zalo_bot_link }}" placeholder="https://bot.zaloplatforms.com/bots/..." autocomplete="off"
                 style="width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
          <div class="r" style="font-size:12px;margin-top:4px">
            Zalo Bot Creator → tab <b>Thông tin</b> → <b>Chia sẻ → Deeplink</b> → copy dán vào đây. Dùng cho nút "Nhận thông báo" + QR ở trang phụ huynh.
          </div>
        </div>

        @if ($connected)
          <div style="margin:4px 0 12px;padding:10px;background:#fafbfc;border:1px solid var(--line);border-radius:10px">
            <div class="r" style="font-size:12px;word-break:break-all">Webhook: <code>{{ $webhookUrl ?? '—' }}</code></div>
            <div class="r" style="font-size:11.5px;margin-top:4px">Bấm "Lưu" sẽ tự đăng ký lại webhook theo domain hiện tại.</div>
          </div>
        @endif

        <button type="submit" class="btn primary">💾 Lưu</button>
      </form>

      @if ($connected)
        <form method="POST" action="{{ route('teacher.settings.zalo.disconnect', [], false) }}" data-refetch="#zalo-body"
              data-confirm="Ngắt kết nối bot Zalo? Các liên kết phụ huynh hiện tại sẽ ngừng hoạt động." style="margin-top:10px">
          @csrf
          <button type="submit" class="btn danger" style="font-size:13px">🔌 Ngắt kết nối</button>
        </form>
      @endif
    </div>
  </div>

  {{-- ============ Loại thông báo tự động ============ --}}
  <div class="panel">
    <div class="ph"><h3>Loại thông báo tự động</h3></div>
    <div class="pb" style="padding:16px">
      <div style="margin-bottom:10px">Học sinh đã liên kết: <b>{{ $linkedCount }}</b> / {{ $students->count() }}</div>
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
</div>

{{-- ============ Trạng thái liên kết từng học sinh ============ --}}
<div class="panel" style="margin-top:16px">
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
