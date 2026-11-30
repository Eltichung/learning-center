<div class="panel"><div class="pb">
  <div class="tablewrap">
    <table class="cardify">
      <thead><tr>
        <th>Thời gian</th>
        <th>Người gửi</th>
        <th>Loại</th>
        <th>Nội dung</th>
        <th>Trạng thái</th>
        <th></th>
      </tr></thead>
      <tbody>
        @forelse ($items as $f)
          @php($zalo = preg_replace('/\D/', '', (string) $f->phone))
          <tr>
            <td data-label="Thời gian" style="white-space:nowrap">{{ $f->created_at->format('d/m/Y H:i') }}</td>
            <td data-label="Người gửi">
              @if ($f->user_id && $f->user)
                <a href="{{ route('admin.teacher', $f->user_id) }}"><b>{{ $f->name }}</b></a>
              @else
                <b>{{ $f->name ?: '—' }}</b>
              @endif
              <div class="r">{{ $f->email }}</div>
              @if ($zalo !== '')
                <div class="r">📞 {{ $f->phone }} · <a href="https://zalo.me/{{ $zalo }}" target="_blank" rel="noopener">Nhắn Zalo</a></div>
              @endif
            </td>
            <td data-label="Loại"><span class="chip {{ $f->categoryChip() }}">{{ $f->categoryLabel() }}</span></td>
            <td data-label="Nội dung" class="cardblock"><div class="fb-text">{{ $f->content }}</div></td>
            <td data-label="Trạng thái" style="white-space:nowrap">
              @if ($f->status === 'resolved')
                <span class="chip g">Đã xử lý</span>
                @if ($f->resolved_at)<div class="r">{{ $f->resolved_at->format('d/m H:i') }}</div>@endif
              @else
                <span class="chip a">Mới</span>
              @endif
            </td>
            <td class="cardact" style="text-align:right">
              <form method="POST" action="{{ route('admin.feedback.resolve', $f->id) }}" style="display:inline" data-refetch="#admin-feedback">
                @csrf
                @if ($f->status === 'resolved')
                  <button class="btn ghost sm" type="submit">Mở lại</button>
                @else
                  <button class="btn primary sm" type="submit">✓ Đã xử lý</button>
                @endif
              </form>
            </td>
          </tr>
        @empty
          <tr><td colspan="6" class="r" style="padding:18px 16px;text-align:center">Không có góp ý nào.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
  @include('partials.pagination', ['paginator' => $items])
</div></div>
