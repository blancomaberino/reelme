<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="referrer" content="no-referrer">
  <meta name="robots" content="noindex">
  <title>Reelmap · Invitación a un grupo</title>
  <style>
    :root {
      --bg: #f6f7f9; --ink: #14181f; --muted: #5b6470; --primary: #b54a25; --on-primary: #ffffff;
    }
    @media (prefers-color-scheme: dark) {
      :root { --bg: #0d1013; --ink: #eef1f5; --muted: #98a2b0; --primary: #e07a50; --on-primary: #1a1206; }
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--ink);
      font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    .wrap { max-width: 480px; margin: 0 auto; padding: 24px 16px 64px; }
    .brand { display: flex; align-items: center; gap: 8px; font-weight: 800; color: var(--primary); }
    .brand .dot { width: 12px; height: 12px; border-radius: 50%; background: var(--primary); }
    h1 { font-size: 26px; font-weight: 800; letter-spacing: -.02em; margin: 32px 0 8px; }
    p { color: var(--muted); margin: 0 0 24px; }
    .cta { display: inline-flex; background: var(--primary); color: var(--on-primary);
      text-decoration: none; font-weight: 700; padding: 14px 24px; border-radius: 999px; }
    .hint { font-size: 14px; margin-top: 24px; }
    [hidden] { display: none; }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="brand"><span class="dot"></span> Reelmap</div>
    <div id="invite" hidden>
      <h1 data-en="You were invited to a group">Te invitaron a un grupo</h1>
      <p data-en="Open Reelmap to see who invited you and join the group’s map of places.">Abrí Reelmap para ver quién te invitó y sumarte al mapa de lugares del grupo.</p>
      <a id="open-app" class="cta" href="#" data-en="Open in Reelmap">Abrir en Reelmap</a>
      <p class="hint" data-en="Don’t have Reelmap? You need the app on your phone. Once you have it, open this link again.">¿No tenés Reelmap? Necesitás la app en el teléfono. Cuando la tengas, volvé a abrir este enlace.</p>
    </div>
    <div id="missing">
      <h1 data-en="This link is incomplete">Este enlace está incompleto</h1>
      <p data-en="Ask your friend to send it again.">Pedile a tu amigo que te lo mande de nuevo.</p>
    </div>
  </div>
  <script>
    // Only this script ever sees the token: a fragment is not sent to the server.
    // For the same reason a new link in the same tab does not reload the page.
    function show() {
      var token = location.hash.slice(1);
      var ok = /^[A-Za-z0-9]{1,64}$/.test(token);
      if (ok) document.getElementById('open-app').href = 'reelmap://group/' + token;
      document.getElementById('invite').hidden = !ok;
      document.getElementById('missing').hidden = ok;
    }
    addEventListener('hashchange', show);
    show();

    // The app speaks Spanish and English; so does the message this link came in.
    if (!/^es/i.test(navigator.language || 'es')) {
      document.documentElement.lang = 'en';
      document.querySelectorAll('[data-en]').forEach(function (el) { el.textContent = el.dataset.en; });
    }
  </script>
</body>
</html>
