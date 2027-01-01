<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Collega Claude</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box; background: #f4f4f5; color: #18181b; font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif; }
        main { max-width: 440px; background: #fff; border: 1px solid #e4e4e7; border-radius: 12px; padding: 24px; }
        h1 { font-size: 22px; margin: 0 0 12px; }
        p, ul { margin: 0 0 14px; }
        ul { padding-left: 20px; }
        .muted { color: #52525b; font-size: 14px; overflow-wrap: anywhere; }
        .actions { display: flex; gap: 10px; margin-top: 20px; }
        form { flex: 1; margin: 0; }
        button { width: 100%; font: inherit; font-weight: 600; padding: 12px; border-radius: 8px; border: 1px solid #d4d4d8; background: #fff; color: #18181b; cursor: pointer; }
        button.primary { background: #18181b; border-color: #18181b; color: #fff; }
    </style>
</head>
<body>
<main>
    <h1>Collegare {{ $client->name }} al gestionale?</h1>
    <p>Potrà:</p>
    <ul>
        <li>leggere clienti, possibili clienti (lead), siti, fatture, preventivi, cassa e diario, monologhi compresi;</li>
        <li>registrare e correggere clienti, lead, siti, domini, canoni, conti, listino, entrate, spese e bozze di preventivi e fatture;</li>
        <li>registrare incassi e scrivere nel diario.</li>
    </ul>
    <p>Non potrà emettere fatture né inviarle a SdI, inviare email ai clienti o eliminare dati.</p>
    <p class="muted">Accesso come {{ $user->email }}. Dopo la conferma torni su {{ parse_url((string) request()->query('redirect_uri', $client->redirect_uris[0] ?? ''), PHP_URL_HOST) }}.</p>
    <p class="muted">Conferma solo se hai avviato tu il collegamento da Claude, in questo momento.</p>
    <div class="actions">
        <form method="post" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state" value="{{ $request->state }}">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button type="submit">Annulla</button>
        </form>
        <form method="post" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="state" value="{{ $request->state }}">
            <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button class="primary" type="submit">Collega</button>
        </form>
    </div>
</main>
</body>
</html>
