# Tài liệu Zalo Bot Platform (dùng cho tính năng thông báo)

> Tổng hợp cho project `learning-center`. Gồm **link docs chính thức** + những gì đã
> **kiểm chứng thật** khi test (một số điểm docs Zalo không ghi). Cập nhật: 2026-12-22.

---

## 1. Tổng quan

- **Zalo Bot Platform** là nền tảng bot mới của Zalo (giống kiểu Telegram Bot): tạo bot
  trong app Zalo, nhận **Bot Token**, gọi HTTP API để nhận/gửi tin.
- Docs chính thức: <https://bot.zaloplatforms.com/docs>
- Tạo bot: trong app Zalo, tìm OA **"Zalo Bot Manager"** → **Tạo bot** → mở **Zalo Bot
  Creator** → đặt tên (phải bắt đầu bằng tiền tố `Bot`, vd `Bot Cô Trang`) → Zalo nhắn lại
  **Bot Token**.

### Các trang docs chính
| Trang | URL |
|---|---|
| Giới thiệu | https://bot.zaloplatforms.com/docs |
| Tạo Bot | https://bot.zaloplatforms.com/docs/create-bot/ |
| Xác thực | https://bot.zaloplatforms.com/docs/authorize/ |
| Sử dụng API | https://bot.zaloplatforms.com/docs/call-api/ |
| Webhook | https://bot.zaloplatforms.com/docs/webhook/ |
| sendMessage | https://bot.zaloplatforms.com/docs/apis/sendMessage |

API reference có: `getMe`, `getUpdates`, `setWebhook`, `testWebhook`, `deleteWebhook`,
`getWebhookInfo`, `sendMessage`, `sendPhoto`, `sendSticker`, `sendVoice`, `sendFile`,
`sendChatAction`.

---

## 2. Base URL & xác thực

- **API host:** `https://bot-api.zaloplatforms.com` (KHÁC host docs `bot.zaloplatforms.com`).
- Token nằm **trong đường dẫn**, có tiền tố `bot` (kiểu Telegram):

```
https://bot-api.zaloplatforms.com/bot<BOT_TOKEN>/<method>
```

- Tất cả method: **POST**, `Content-Type: application/json`.
- Token dạng `<id>:<chuỗi>`, ví dụ `4533711803864573485:jHgiJd...`. Phần trước dấu `:`
  chính là **bot id**.

---

## 3. Các method chính (có ví dụ đã kiểm chứng thật)

### 3.1 getMe — xác thực token + thông tin bot
```
POST /bot<TOKEN>/getMe
```
Phản hồi thật:
```json
{"ok":true,"result":{"id":"4533711803864573485","account_name":"bot.BYdjhhJQ",
"account_type":"BASIC","can_join_groups":true,"display_name":"Bot Cô Trang"},"error_code":0}
```
> `getMe` KHÔNG trả về link/QR chia sẻ của bot — chỉ có `id`, `account_name`, `display_name`.

### 3.2 sendMessage — gửi tin văn bản
```
POST /bot<TOKEN>/sendMessage
Body: { "chat_id": "<chat id>", "text": "<1–2000 ký tự>" }
```
Phản hồi: `{"ok":true,"result":{"message_id":"...","date":<ms>}}`
Tùy chọn: `parse_mode` = `markdown` | `html`.
> **Lưu ý:** chỉ gửi được cho `chat_id` của người **đã nhắn cho bot trước** (xem §5).

### 3.3 setWebhook — đăng ký nhận tin đến
```
POST /bot<TOKEN>/setWebhook
Body: { "url": "https://<domain-công-khai>/...", "secret_token": "<8–256 ký tự>" }
```
Phản hồi thật (kèm bước Zalo tự gọi thử để xác minh):
```json
{"ok":true,"result":{"url":"https://.../zalo/webhook/xxx","updated_at":...,
"verification":{"ok":true,"url":"...","outcome":"webhook.ok",
"hint":"Your endpoint responded successfully."}},"error_code":0}
```
- Zalo echo lại `secret_token` ở header **`X-Bot-Api-Secret-Token`** mỗi lần gọi webhook → dùng để xác thực nguồn.
- **setWebhook TỪ CHỐI localhost / IP nội bộ** → cần domain HTTPS công khai (prod, hoặc tunnel khi dev — xem §7).

### 3.4 getWebhookInfo / deleteWebhook
- `getWebhookInfo` khi **chưa** có webhook: `{"ok":false,"description":"Not Found","error_code":404}`.
- `deleteWebhook` phản hồi: `{"ok":true,"result":{"url":"","updated_at":...},"error_code":0}`.

### 3.5 getUpdates — polling (chỉ dev)
- `getUpdates` **không dùng chung** được với webhook: đã `setWebhook` thì `getUpdates` ngừng hoạt động (phải `deleteWebhook` trước).

---

## 4. Webhook — nhận tin đến

Zalo POST JSON tới URL đã đăng ký. **Các trường nằm ở cấp cao nhất của body** (không bọc trong `result`).

Tin nhắn văn bản thật nhận được:
```json
{
  "event_name": "message.text.received",
  "message": {
    "message_id": "cae5ef5a6ba455fd0cb2",
    "date": 1797850047967,
    "message_type": "CHAT_TEXT",
    "from": { "id": "378f057f4432ad6cf423", "is_bot": false, "display_name": "Elti Chung" },
    "chat": { "id": "378f057f4432ad6cf423", "chat_type": "PRIVATE" },
    "text": "HC-PZSEP"
  }
}
```
- **`chat_id` để trả lời = `message.chat.id`** (trong chat PRIVATE thì bằng `message.from.id`).
- Tin kiểm tra khi đăng ký webhook có dạng `{"event_name":"webhook.test", "message":{...}}`.
- Các `event_name`: `message.text.received`, `message.image.received`, `message.sticker.received`,
  `message.voice.received`, `message.file.received`, `message.link.received`, `message.unsupported.received`.

> So với `getUpdates`: webhook để event ở cấp cao nhất (`event_name`, `message`), còn `getUpdates`
> bọc trong `result` (`result.event_name`, `result.message...`).

---

## 5. ⚠️ Giới hạn quan trọng (đã kiểm chứng)

1. **Phải được nhắn trước:** bot chỉ gửi được cho ai **đã nhắn cho bot** (lúc đó mới có `chat_id`).
   → Không thể chủ động nhắn cho một người bất kỳ.
2. **Deeplink KHÔNG mang payload.** Bot có Deeplink (xem §6) nhưng **mở deeplink chỉ mở chat bot,
   KHÔNG tự gửi gì, và KHÔNG chuyển tham số `?ref=...` tới bot.** Đã test thật 2026-12-21:
   mở `.../bots/<id>?ref=HC-TEST1` → bot mở đúng nhưng webhook **không nhận gì**.
   → **Không làm được "1 chạm tự liên kết"** kiểu Telegram `t.me/bot?start=CODE`.
3. `setWebhook` từ chối localhost/IP nội bộ → cần HTTPS công khai.
4. Webhook và `getUpdates` loại trừ nhau.
5. `text` của `sendMessage` tối đa **2000 ký tự**.

---

## 6. Deeplink & chia sẻ bot

Trong **Zalo Bot Creator → tab Thông tin → mục Chia sẻ**:
- **Deeplink:** `https://bot.zaloplatforms.com/bots/<bot-id>` — bấm là mở chat bot.
- **Link mời vào nhóm:** `https://bot.zaloplatforms.com/group...`

> Dùng Deeplink cho nút "Mở Zalo" + sinh QR ở trang phụ huynh. Nhưng do §5.2, deeplink **không**
> dùng để tự liên kết — vẫn phải gửi mã.

---

## 7. Test ở local bằng tunnel (không cần deploy)

Vì `setWebhook` cần HTTPS công khai, dùng tunnel trỏ về dev server:

```bash
php artisan serve --host=127.0.0.1 --port=8002
```
```bash
cloudflared tunnel --url http://localhost:8002
```
- Mở app **qua URL tunnel** (vd `https://xxx.trycloudflare.com`) → đăng nhập → Settings →
  Thông báo Zalo → **Đăng ký lại webhook** (để webhook trỏ về URL tunnel).
- URL tunnel đổi mỗi lần chạy → đăng ký lại.

---

## 8. Tính năng dùng trong project này

- Mỗi **giáo viên** 1 bot token riêng (`users.zalo_bot_token`, mã hoá). Tự cấu hình ở
  **Settings → Thông báo Zalo**, kèm **Deeplink** (`users.zalo_bot_link`).
- Mỗi **học sinh** 1 **mã liên kết** `HC-XXXXX` (`students.zalo_link_code`). Phụ huynh gửi mã
  cho bot → webhook khớp → lưu `students.zalo_chat_id` → từ đó nhận thông báo.
- **Luồng liên kết (2 chạm):** phụ huynh mở trang tra cứu con → nút **🔔 Nhận thông báo** →
  mở bot (mã copy sẵn) → **dán & gửi** mã cho bot. (Không thể rút còn 1 chạm vì §5.2.)
- **Sự kiện báo:** học phí (`storePayment`), điểm danh **chỉ khi vắng/nghỉ, chỉ lần đầu**
  (`submitAttendance`), nhận xét mới (`storeComment`/`syncComments`). Gửi qua
  `App\Services\ZaloBot::notifyStudent()` chạy `dispatch()->afterResponse()`.
- Webhook: `POST /zalo/webhook/{wid}` (công khai, miễn CSRF, xác thực bằng header secret).
- QR: sinh server-side bằng `endroid/qr-code` (route `parent.zalo.qr` → PNG), mã hoá Deeplink.

### Code liên quan
- `app/Services/ZaloBot.php` — client gọi API.
- `app/Http/Controllers/ZaloWebhookController.php` — nhận webhook, liên kết.
- `app/Http/Controllers/TeacherController.php` — các method `zalo*` (settings).
- `app/Http/Controllers/LookupController.php` — `show()` (nút trang phụ huynh) + `zaloQr()`.
- `config/services.php` → `zalo.base`.
