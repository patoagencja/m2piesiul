<?php
// m2films-konkurs.pl: konkurs GRAJ Z M2 FILMS („Piesiul”). Router strony i API kont kin.
// Do startu (1.12.2026, 00:00) cała strona stoi za hasłem dla M2, potem otwiera się sama.
declare(strict_types=1);
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Warsaw');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: frame-ancestors 'self'");

// start zgłoszeń: 1 grudnia 2026, 00:00 czasu polskiego (do tej chwili strona za hasłem dla M2)
const START = '2026-12-01 00:00:00';
define('PRZED_STARTEM', time() < (new DateTimeImmutable(START, new DateTimeZone('Europe/Warsaw')))->getTimestamp());
const PASS_HASH = '$2y$12$u63ElsLU5StubwoGW6s9z.EE2WLpFYoo.eoYPY7G0DHn7lxJ0i58K';
const COOKIE = 'm2_przed_startem';
const BASE = '/';

function s($v): string { return is_string($v) ? $v : ''; }

$p = ltrim(str_replace('\\', '/', s($_GET['p'] ?? '')), '/');
$safe = $p === '' || (preg_match('#^[A-Za-z0-9._/-]+$#', $p) && !preg_match('#(^|/)\.#', $p));
$token = hash_hmac('sha256', 'm2films-konkurs', PASS_HASH);
$open = !PRZED_STARTEM || hash_equals($token, s($_COOKIE[COOKIE] ?? ''));

// strona zgłoszeń dla M2 (własne hasło), działa też przed startem
if ($p === 'panel-m2') { require __DIR__ . '/_app/api.php'; admin_page(); }

// regulamin i polityka prywatności są jawne także przed startem (link z pierwszego maila do kin)
if ($p === 'regulamin' || $p === 'polityka-prywatnosci') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile(__DIR__ . '/' . $p . '.html');
    exit;
}

if ($open) {
    if (!$safe || strpos($p, '_app/') === 0) { not_found(); }
    if (strpos($p, 'api/') === 0) { require __DIR__ . '/_app/api.php'; api(substr($p, 4)); }
    if ($p === 'nowe-haslo') { require __DIR__ . '/_app/api.php'; reset_page(); }
    if ($p === 'potwierdz') { require __DIR__ . '/_app/api.php'; confirm_page(); }
    if ($p === '' || $p === 'index.html') {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        if (PRZED_STARTEM) { header('X-Robots-Tag: noindex, nofollow'); }
        readfile(__DIR__ . '/index.html');
        exit;
    }
    not_found();
}

function not_found(): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Nie ma takiej strony</title></head><body style="margin:0;min-height:100vh;display:grid;place-items:center;font:17px/1.5 system-ui,sans-serif;background:#F5F5F4;color:#1C1917;padding:20px"><div><h1 style="margin:0 0 8px">Nie ma takiej strony</h1><p style="margin:0 0 16px">Sprawdź adres albo wróć na stronę konkursu.</p><a href="/" style="color:#C2410C;font-weight:700">Wróć na stronę główną</a></div></body></html>';
    exit;
}

// ---------- przed startem: tylko formularz hasła ----------
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
if (strpos($p, 'api/') === 0) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"blad":"Strona jest jeszcze za hasłem. Odśwież stronę i wpisz hasło."}';
    exit;
}
$next = '';
$tok = s($_GET['t'] ?? '');
if (in_array($p, ['nowe-haslo', 'potwierdz'], true) && preg_match('/^[a-f0-9]{48}$/', $tok)) { $next = $p . '?t=' . $tok; }
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['haslo'])) {
    $n = s($_POST['next'] ?? '');
    if (preg_match('#^(nowe-haslo|potwierdz)\?t=[a-f0-9]{48}$#', $n)) { $next = $n; }
    usleep(300000);
    if (password_verify(s($_POST['haslo']), PASS_HASH)) {
        setcookie(COOKIE, $token, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        header('Location: /' . $next, true, 303);
        exit;
    }
    $error = 'Złe hasło. Spróbuj jeszcze raz.';
}
header('Content-Type: text/html; charset=utf-8');
?><!DOCTYPE html>
<html lang="pl">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Graj „Piesiula” · wkrótce</title>
  <link rel="icon" type="image/png" href="/assets/favicon.png">
  <style>
    * { box-sizing: border-box; margin: 0; }
    body { min-height: 100vh; display: grid; place-items: center; padding: 20px; background: #F2661C; color: #1C1917; font: 16px/1.5 system-ui, -apple-system, 'Segoe UI', sans-serif; }
    form { width: 100%; max-width: 400px; background: #fff; border-radius: 20px; padding: 32px 28px; display: flex; flex-direction: column; gap: 12px; box-shadow: 0 30px 60px -20px rgba(0,0,0,.35); }
    img { height: 34px; width: auto; align-self: flex-start; margin-bottom: 8px; }
    h1 { font-size: 26px; line-height: 1.15; }
    p { color: #57534E; }
    label { font-weight: 600; margin-top: 8px; }
    input { width: 100%; min-height: 52px; padding: 0 14px; border: 1.5px solid #D6D3D1; border-radius: 12px; font: inherit; font-size: 16px; }
    input:focus { outline: none; border-color: #F2661C; box-shadow: 0 0 0 4px rgba(242,102,28,.2); }
    button { min-height: 52px; border: 0; border-radius: 12px; background: #1C1917; color: #fff; font: 700 16px system-ui, sans-serif; cursor: pointer; margin-top: 4px; }
    button:focus-visible { outline: 3px solid #1C1917; outline-offset: 2px; }
    .err { color: #B42318; font-weight: 600; }
  </style>
</head>
<body>
  <form method="post" action="/">
    <img src="/assets/img/logo-piesiul.webp" alt="Piesiul">
    <h1>Konkurs GRAJ Z&nbsp;M2 FILMS startuje wkrótce</h1>
    <p>Strona jest w przygotowaniu. Dostęp z hasłem dla zespołu M2 Films.</p>
    <label for="haslo">Hasło</label>
    <input id="haslo" name="haslo" type="password" autocomplete="current-password" required>
    <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">
    <?php if ($error): ?><p class="err" role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <button type="submit">Wejdź</button>
  </form>
</body>
</html>
