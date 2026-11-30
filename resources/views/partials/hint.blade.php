{{--
  Icon "?" giải thích ý nghĩa một ô. Rê chuột (desktop) hoặc chạm (mobile) để xem.
  @include('partials.hint', ['text' => '...'])               → góc trên-phải của .card
  @include('partials.hint', ['text' => '...', 'inline' => true]) → nằm cạnh tiêu đề (vd panel .ph h3)
--}}
<span class="hint{{ ! empty($inline) ? ' inline' : '' }}" tabindex="0" role="note"
      aria-label="Giải thích: {{ $text }}" data-tip="{{ $text }}">?</span>
