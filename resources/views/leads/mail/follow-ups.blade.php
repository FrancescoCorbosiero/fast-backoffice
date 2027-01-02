<!DOCTYPE html>
<html lang="it">
<head><meta charset="utf-8"><title>Da risentire</title></head>
<body style="font-family: Helvetica, Arial, sans-serif; color: #18181b; line-height: 1.5;">
    <p>Da risentire:</p>
    <ul>
        @foreach ($rows as $row)
            <li style="margin-bottom: 12px;">
                <a href="{{ $row['url'] }}" style="color: #18181b; font-weight: bold;">{{ $row['title'] }}</a> ({{ $row['when'] }})
                @if ($row['reach'] !== '')
                    <br>{{ $row['reach'] }}
                @endif
            </li>
        @endforeach
    </ul>
    <p style="color: #71717a; font-size: 13px;">Dopo averli sentiti, racconta a Claude com'è andata e quando risentirli: finché la data non cambia, questa email torna ogni mattina.</p>
</body>
</html>
