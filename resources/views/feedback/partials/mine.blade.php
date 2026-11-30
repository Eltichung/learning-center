@forelse ($mine as $f)
  <div class="fb-item">
    <div class="fb-item-top">
      <span class="chip {{ $f->categoryChip() }}">{{ $f->categoryLabel() }}</span>
      @if ($f->status === 'resolved')
        <span class="chip g">✓ Đã xử lý</span>
      @else
        <span class="chip n">Đang chờ xem</span>
      @endif
      <span class="fb-time">{{ $f->created_at->format('d/m/Y H:i') }}</span>
    </div>
    <div class="fb-text">{{ $f->content }}</div>
  </div>
@empty
  <div class="fb-empty">Bạn chưa gửi góp ý nào.</div>
@endforelse
