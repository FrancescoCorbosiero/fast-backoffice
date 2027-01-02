Da risentire:

@foreach ($rows as $row)
- {!! $row['title'] !!} ({{ $row['when'] }})
@if ($row['reach'] !== '')
  {!! $row['reach'] !!}
@endif
  {!! $row['url'] !!}

@endforeach
Dopo averli sentiti, racconta a Claude com'è andata e quando risentirli: finché la data non cambia, questa email torna ogni mattina.
