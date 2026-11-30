{{-- Ô chọn lớp của trang import. Refetch sau khi tạo lớp mới (select_latest=1 → chọn sẵn lớp vừa tạo). --}}
<select name="class_id" required>
  <option value="">— Chọn lớp —</option>
  @foreach ($classes as $c)
    <option value="{{ $c->id }}" @selected((string) old('class_id') === (string) $c->id || ($selectLatest && $loop->first))>
      {{ $c->name }}{{ $c->status === 'paused' ? ' (tạm dừng)' : '' }}
    </option>
  @endforeach
</select>
@if ($classes->isEmpty())
  <div class="imp-hint">Chưa có lớp nào — bấm “+ Tạo lớp mới”.</div>
@endif
