@php($denied = $denied ?? ['message' => 'No tienes permiso para hacer esto. Pídeselo al administrador de la empresa.', 'requestable' => false, 'permission' => null, 'url' => url()->current()])
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Sin permiso · {{ config('app.name') }}</title>
    <link rel="icon" href="/brand/nubicta-icon.svg" type="image/svg+xml">
    <style>
        :root { --nub: #0275b3; --nub-dark: #015f91; --ink: #1f2937; --muted: #6b7280; --line: #e5e7eb; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f3f4f6; color: var(--ink); display: flex; min-height: 100vh; align-items: center; justify-content: center; padding: 1.5rem; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 16px; max-width: 30rem; width: 100%; padding: 2rem; box-shadow: 0 10px 30px rgba(2, 117, 179, .08); text-align: center; }
        .lock { width: 56px; height: 56px; border-radius: 50%; background: rgba(2, 117, 179, .1); color: var(--nub); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 1rem; }
        h1 { font-size: 1.15rem; margin: 0 0 .5rem; }
        p { color: var(--muted); line-height: 1.55; margin: 0 0 1.5rem; }
        .actions { display: flex; gap: .5rem; justify-content: center; flex-wrap: wrap; }
        .s-btn { appearance: none; border: 1px solid var(--line); background: #fff; color: var(--ink); border-radius: 10px; padding: .6rem 1.1rem; font-size: .95rem; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .s-btn--primary { background: var(--nub); border-color: var(--nub); color: #fff; }
        .s-btn--primary:hover { background: var(--nub-dark); border-color: var(--nub-dark); }
    </style>
</head>
<body>
    <main class="card" role="main">
        <span class="lock" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
        </span>
        <h1>No tienes permiso</h1>
        <p>{{ $denied['message'] }}</p>
        <div class="actions">
            @if ($denied['requestable'])
                <form method="POST" action="/permisos/solicitar">
                    @csrf
                    <input type="hidden" name="permission" value="{{ $denied['permission'] }}">
                    <input type="hidden" name="url" value="{{ $denied['url'] }}">
                    <button type="submit" class="s-btn s-btn--primary">Pedir permiso</button>
                </form>
            @endif
            <a href="/" class="s-btn">Volver al inicio</a>
        </div>
    </main>
</body>
</html>
