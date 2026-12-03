<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Convite para conta financeira | Finba.se</title>
</head>
<body>
    <main>
        <h1>Convite para conta financeira</h1>
        <p>Você está conectado com {{ auth()->user()->email }}. O aceite exige o mesmo e-mail verificado do convite.</p>
        @error('invite')
            <p role="alert">{{ $message }}</p>
        @enderror
        <form method="POST" action="{{ route('financial-account-invitations.accept', $token) }}">
            @csrf
            <button type="submit">Aceitar convite</button>
        </form>
    </main>
</body>
</html>
