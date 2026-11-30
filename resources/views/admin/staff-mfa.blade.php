<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Staff verification | K. Fabrics</title>
    <style>
        body { margin: 1.5rem; background: #f8f6f2; color: #26221f; font: 1rem/1.55 system-ui, sans-serif; }
        main { max-width: 28rem; margin: 8vh auto; padding: 1.5rem; border: 1px solid #d5cdbf; background: white; }
        h1 { line-height: 1.15; } label, small { display: block; }
        input, button { font: inherit; margin: .35rem 0; padding: .55rem .8rem; box-sizing: border-box; }
        input { width: 100%; border: 1px solid #6b6359; } button { cursor: pointer; }
        :focus-visible { outline: 3px solid #875b22; outline-offset: 2px; }
        form + form { margin-top: 1rem; } [role=alert] { color: #a32020; }
    </style>
</head>
<body>
<main>
    <p>K. Fabrics staff</p>
    <h1>Staff verification</h1>
    @if ($enrolled)
        <p>Enter the current six-digit code from your authenticator app.</p>
        @if ($message)
            <p role="alert">{{ $message }}</p>
        @endif
        <form method="post" action="{{ route('staff.mfa.verify') }}">
            @csrf
            <label for="code">Authenticator code</label>
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required>
            <button type="submit">Verify</button>
        </form>
    @else
        <p>No authenticator is enrolled. Contact the store owner to set one up securely before accessing the admin panel.</p>
    @endif
    <form method="post" action="{{ route('filament.admin.auth.logout') }}">
        @csrf
        <button type="submit">Sign out</button>
    </form>
</main>
</body>
</html>
