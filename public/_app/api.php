<?php
// Piesiul · konkurs dla kin: konta kin (zgłoszenie z potwierdzeniem e-maila, logowanie miasto -> kino -> hasło,
// reset hasła) i panel wyników. Wołane tylko z index.php. Dane w plikach JSON poza katalogiem publicznym.
declare(strict_types=1);
defined('BASE') || exit;

const PREVIEW = false;                         // podgląd: konto testowe, przykładowe wyniki, link aktywacyjny na ekranie
const SITE = 'https://m2films-konkurs.pl';      // stały adres w linkach z maili (nigdy z nagłówka Host)
const MAIL_FROM = 'konkurs@m2films-konkurs.pl';
const PROGI = ['A' => 54, 'B' => 143, 'C' => 246, 'D' => 389];
const MIN_SEANSE = 4;
const TOKEN_TTL = 3600;          // reset hasła
const CONFIRM_TTL = 7 * 86400;   // potwierdzenie e-maila
const MAX_BODY = 16384;
const DEMO = ['miasto' => 'Demo', 'kino' => 'Kino Testowe', 'haslo' => 'piesiul-demo'];

function app_base(): string { return BASE; }
if (!function_exists('s')) { function s($v): string { return is_string($v) ? $v : ''; } }

// ---------- storage: atomic JSON files outside the web root ----------
function data_dir(): string {
    static $dir = null;
    if ($dir !== null) { return $dir; }
    $outside = dirname(s($_SERVER['DOCUMENT_ROOT'] ?? '') ?: __DIR__ . '/../../../..') . '/dane-konkurs';
    foreach ([$outside, __DIR__ . '/../.dane'] as $d) {
        if (!is_dir($d)) { @mkdir($d, 0700, true); }
        if (is_dir($d) && is_writable($d)) {
            if (!is_file($d . '/.htaccess')) {
                @file_put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
            }
            return $dir = $d;
        }
    }
    throw new RuntimeException('Brak katalogu na dane');
}
function store_file(string $name): string { return data_dir() . '/' . $name . '.json'; }
function decode_store(string $raw, string $name): array {
    if (trim($raw) === '') { return []; }
    $d = json_decode($raw, true);
    if (!is_array($d)) { throw new RuntimeException("Uszkodzony plik $name"); } // never treat a broken file as empty
    return $d;
}
function store_read(string $name): array {
    $f = store_file($name);
    return is_file($f) ? decode_store((string)file_get_contents($f), $name) : [];
}
/** read-modify-write under a lock; writes go to a temp file and are renamed, so a failed write never empties the store */
function store_tx(string $name, callable $fn) {
    $lock = fopen(store_file($name) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Brak blokady'); }
    try {
        $f = store_file($name);
        $data = is_file($f) ? decode_store((string)file_get_contents($f), $name) : [];
        $before = $data;
        $out = $fn($data);
        if ($data !== $before) {
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $tmp = $f . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $json) !== strlen($json)) { @unlink($tmp); throw new RuntimeException('Zapis nieudany'); }
            if ($name === 'konta' && is_file($f)) { @copy($f, data_dir() . '/konta-' . date('Y-m-d') . '.bak.json'); }
            if (!rename($tmp, $f)) { @unlink($tmp); throw new RuntimeException('Zapis nieudany'); }
        }
        return $out;
    } finally {
        flock($lock, LOCK_UN); fclose($lock);
    }
}

// ---------- names ----------
/** Unicode NFKC, no control/invisible characters, single spaces */
function clean_name(string $s): string {
    if (class_exists('Normalizer')) { $s = (string)Normalizer::normalize($s, Normalizer::FORM_KC); }
    $s = (string)preg_replace('/[\p{C}]+/u', '', $s);
    $s = (string)preg_replace('/[\p{Z}\s]+/u', ' ', $s);
    return trim($s);
}
function name_ok(string $s): bool { return (bool)preg_match('/^[\p{L}\p{N} .,\'"„”()&+\/-]{3,80}$/u', $s); }
function cinema_key(string $city, string $name): string { return mb_strtolower(clean_name($city) . '|' . clean_name($name)); }

// ---------- cinemas ----------
function kina(): array {
    static $k = null;
    if ($k === null) { $k = json_decode((string)file_get_contents(__DIR__ . '/kina.json'), true) ?: []; }
    return $k;
}
function cinema_group(string $city, string $name): ?string {
    foreach (kina()[$city] ?? [] as $row) { if ($row[0] === $name) { return $row[1]; } }
    return null;
}
/** true if a typed name is really a cinema from M2's list (in that city, or anywhere when the city is typed) */
function on_list(string $city, string $name): bool {
    $key = mb_strtolower(clean_name($name));
    foreach (kina() as $c => $list) {
        if (mb_strtolower(clean_name($c)) !== mb_strtolower(clean_name($city)) && isset(kina()[$city])) { continue; }
        foreach ($list as $row) { if (mb_strtolower(clean_name($row[0])) === $key) { return true; } }
    }
    return false;
}
/** e-mails M2 has for a cinema on its list (kina-emaile.json, only on the live server, never in the browser) */
function m2_emails(string $city, string $name): array {
    static $m = null;
    if ($m === null) { $f = __DIR__ . '/kina-emaile.json'; $m = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; }
    return array_values(array_filter($m[cinema_key($city, $name)] ?? [], fn($e) => is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL)));
}
/** addresses Brevo reported as dead for the contest mails (hard bounce, block, or soft bounce never delivered); cache only */
function bounced_set(): array {
    static $b = null;
    if ($b !== null) { return $b; }
    $b = [];
    try { $ev = store_read('raport-brevo')['zdarzenia'] ?? []; } catch (Throwable $e) { $ev = []; }
    foreach ($ev as $m => $e) {
        if (!empty($e['hardBounces']) || !empty($e['blocked']) || (!empty($e['softBounces']) && empty($e['delivered']))) { $b[$m] = true; }
    }
    return $b;
}
function mask_email(string $e): string {
    [$u, $d] = explode('@', $e, 2) + [1 => ''];
    return mb_substr($u, 0, 2) . str_repeat('•', max(2, min(6, mb_strlen($u) - 2))) . '@' . $d;
}
function city_on_list(string $city): ?string {
    foreach (array_keys(kina()) as $c) { if (mb_strtolower(clean_name($c)) === mb_strtolower(clean_name($city))) { return $c; } }
    return null;
}

// ---------- results (in production imported every Monday from M2's file) ----------
function results(): array {
    $r = store_read('wyniki');
    if ($r || !PREVIEW) { return $r; }
    $rows = [];
    foreach (kina() as $city => $list) {
        foreach ($list as $row) {
            $h = crc32(cinema_key($city, $row[0]));
            $rows[cinema_key($city, $row[0])] = ['pct' => round((($h % 1000) / 10) - 55, 1), 'seanse' => ($h >> 8) % 14];
        }
    }
    $rows[cinema_key(DEMO['miasto'], DEMO['kino'])] = ['pct' => 34.8, 'seanse' => 9];
    $r = ['aktualizacja' => '2027-02-15T10:00:00+01:00', 'tydzien' => 7, 'przykladowe' => true, 'wiersze' => $rows];
    store_tx('wyniki', function (&$d) use ($r) { $d = $r; });
    return $r;
}
function panel_for(array $acc): array {
    $res = results();
    $g = $acc['grupa'];
    $prog = PROGI[$g];
    $key = $acc['klucz'];
    $mine = $res['wiersze'][$key] ?? null;
    $group = [];
    foreach (kina() as $city => $list) {   // ranking: cinemas over the threshold with enough screenings
        foreach ($list as $row) {
            if ($row[1] !== $g) { continue; }
            $w = $res['wiersze'][cinema_key($city, $row[0])] ?? null;
            if ($w && $w['pct'] >= 0 && $w['seanse'] >= MIN_SEANSE) { $group[cinema_key($city, $row[0])] = $w['pct']; }
        }
    }
    foreach (store_read('konta') as $k => $a) {   // confirmed cinemas outside M2's list
        if (empty($a['aktywne']) || $a['grupa'] !== $g || isset($group[$k])) { continue; }
        $w = $res['wiersze'][$k] ?? null;
        if ($w && $w['pct'] >= 0 && $w['seanse'] >= MIN_SEANSE) { $group[$k] = $w['pct']; }
    }
    $qualified = $mine && $mine['pct'] >= 0 && $mine['seanse'] >= MIN_SEANSE;
    if ($qualified) { $group[$key] = $mine['pct']; }
    arsort($group);
    $leader = $group ? (float)reset($group) : null;
    return [
        'grupa' => $g, 'prog' => $prog, 'min_seanse' => MIN_SEANSE,
        'dane' => $mine !== null && !empty($res['aktualizacja']),
        'wynik' => $mine['pct'] ?? null, 'seanse' => $mine['seanse'] ?? 0,
        'zakwalifikowane' => (bool)$qualified,
        'pozycja' => $qualified ? array_search($key, array_keys($group), true) + 1 : null,
        'w_rankingu' => count($group), 'lider' => $leader,
        'do_lidera_widzow' => ($qualified && $leader !== null) ? max(0, (int)round($prog * ($leader - $mine['pct']) / 100)) : null,
        'do_progu_widzow' => ($mine && $mine['pct'] < 0) ? (int)ceil($prog * (-$mine['pct']) / 100) : 0,
        'brak_seansow' => $mine ? max(0, MIN_SEANSE - $mine['seanse']) : MIN_SEANSE,
        'aktualizacja' => $res['aktualizacja'] ?? null,
        'przykladowe' => !empty($res['przykladowe']),
    ];
}

// ---------- session ----------
function sess_start(bool $create): bool {
    if (session_status() === PHP_SESSION_ACTIVE) { return true; }
    if (!$create && empty($_COOKIE['piesiul_konto'])) { return false; }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string)(8 * 3600));
    session_name('piesiul_konto');
    session_set_cookie_params(['lifetime' => 0, 'path' => app_base(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    return true;
}
function login_session(array $acc): void {
    sess_start(true); session_regenerate_id(true);
    $_SESSION['konto'] = $acc['klucz']; $_SESSION['v'] = $acc['wersja'] ?? 1;
    if (function_exists('grant_access')) { grant_access(); }   // zalogowane kino ma dostęp do strony
}
function current_account(): ?array {
    if (!sess_start(false)) { return null; }
    $k = $_SESSION['konto'] ?? null;
    if (!is_string($k)) { return null; }
    $acc = store_read('konta')[$k] ?? null;
    // a password reset bumps the version and ends every older session
    if (!$acc || empty($acc['aktywne']) || ($acc['wersja'] ?? 1) !== ($_SESSION['v'] ?? 0)) { return null; }
    return $acc;
}
function public_account(array $a): array {
    return ['miasto' => $a['miasto'], 'kino' => $a['kino'], 'grupa' => $a['grupa'], 'spoza_listy' => !empty($a['spoza_listy']), 'demo' => !empty($a['demo'])];
}

// ---------- throttling (failures only; IPv4 /32, IPv6 /64; plus per cinema) ----------
function ip_id(): string {
    $bin = @inet_pton(s($_SERVER['REMOTE_ADDR'] ?? '')) ?: '';
    return strlen($bin) === 16 ? substr($bin, 0, 8) : $bin;
}
function limit_hit(string $id, int $max, int $window, bool $add): bool {
    $id = hash('sha256', $id);
    return store_tx('limity', function (&$d) use ($id, $max, $window, $add) {
        $now = time();
        foreach ($d as $k => $v) { if (!is_array($v) || ($v['od'] ?? 0) < $now - $window) { unset($d[$k]); } }
        $e = $d[$id] ?? ['od' => $now, 'n' => 0];
        if ($add) { $e['n']++; $d[$id] = $e; }
        if (count($d) > 20000) { $d = array_slice($d, -20000, null, true); }
        return $e['n'] >= $max;
    });
}

// ---------- http helpers ----------
function out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void { out(['ok' => false, 'blad' => $msg] + $extra, $code); }
function input(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { fail('Zła metoda.', 405); }
    // custom header: a cross-site form cannot send it without a CORS preflight, which we never allow
    if (s($_SERVER['HTTP_X_PIESIUL'] ?? '') !== '1') { fail('Brak nagłówka.', 403); }
    $raw = (string)file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
    if (strlen($raw) > MAX_BODY) { fail('Za duże zapytanie.', 413); }
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}
function str(array $in, string $k, int $max = 200): string { return trim(mb_substr(s($in[$k] ?? ''), 0, $max)); }
function password_problem(string $p): ?string {
    if (strpos($p, "\0") !== false) { return 'Hasło zawiera niedozwolony znak.'; }
    if (mb_strlen($p) < 8) { return 'Hasło musi mieć co najmniej 8 znaków.'; }
    if (strlen($p) > 72) { return 'Hasło może mieć najwyżej 72 znaki.'; }
    if (in_array(mb_strtolower($p), ['12345678', '123456789', '1234567890', 'password', 'haslo123', 'qwertyui', 'qwerty123', 'piesiul1', 'kino1234', '11111111', '00000000'], true)) { return 'To hasło jest zbyt popularne. Wymyśl inne.'; }
    return null;
}
/** HTML e-mail in the film's style (poster on top, orange button), same look as the invitation to cinemas */
function mail_html(array $paras, ?array $button = null, string $small = ''): string {
    $img = SITE . '/assets/img/mail/';
    $o = '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GRAJ Z M2 FILMS</title></head>'
       . '<body style="margin:0;padding:0;background:#F5F5F4"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F5F5F4"><tr><td align="center" style="padding:24px 12px">'
       . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#1C1917;font-size:16px;line-height:1.55">'
       . '<tr><td style="padding:0;line-height:0"><img src="' . $img . 'mail-plakat.jpg" alt="Uroczo brzydki PIESIUL. W kinach od 8 stycznia" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>'
       . '<tr><td style="padding:28px">';
    foreach ($paras as $para) { $o .= '<p style="margin:0 0 14px">' . $para . '</p>'; }
    if ($button) {
        $o .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:8px 0 10px"><tr><td style="background:#F2661C;border-radius:12px"><a href="' . htmlspecialchars($button[1]) . '" style="display:inline-block;padding:14px 26px;color:#ffffff;font-weight:bold;text-decoration:none;font-size:17px">' . htmlspecialchars($button[0]) . '</a></td></tr></table>'
            . '<p style="margin:0 0 18px;font-size:13px;color:#57534E;word-break:break-all">' . htmlspecialchars($button[1]) . '</p>';
    }
    if ($small !== '') { $o .= '<p style="margin:0 0 14px;font-size:14px;color:#57534E">' . $small . '</p>'; }
    $o .= '<p style="margin:0">Zespół M2 Films</p></td></tr>'
        . '<tr><td style="padding:16px 28px;background:#FAF7F2;font-size:12px;color:#78716C">Organizator: M2 Films sp. z o.o. · <a href="' . SITE . '/regulamin" style="color:#C2410C">Regulamin konkursu</a> · <a href="' . SITE . '/polityka-prywatnosci" style="color:#C2410C">Polityka prywatności</a></td></tr>'
        . '</table></td></tr></table></body></html>';
    return $o;
}
function send_mail(string $to, string $subject, string $body, ?string $html = null): bool {
    $list = array_map(fn($e) => ['email' => trim($e)], explode(',', $to));
    if (brevo_key() !== '' && brevo_send(['to' => $list, 'subject' => $subject, 'textContent' => $body] + ($html !== null ? ['htmlContent' => $html] : []))) { return true; }
    $headers = "From: Konkurs Piesiul <" . MAIL_FROM . ">\r\nMIME-Version: 1.0\r\n";
    if ($html !== null) {
        $b = 'piesiul-' . bin2hex(random_bytes(8));
        $headers .= "Content-Type: multipart/alternative; boundary=\"$b\"";
        $body = "--$b\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $body . "\r\n"
              . "--$b\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$b--\r\n";
    } else {
        $headers .= "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit";
    }
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . MAIL_FROM);
    if (!$ok) { error_log('piesiul: mail() nie wysłał wiadomości'); }
    return $ok;
}
function site_url(string $path = ''): string { return SITE . '/' . $path; }
function new_token(): array { $t = bin2hex(random_bytes(24)); return [$t, hash('sha256', $t)]; }

// demo account so the client can see the panel without registering (preview only, city outside M2's list)
function seed_demo(): void {
    if (!PREVIEW) { return; }
    $key = cinema_key(DEMO['miasto'], DEMO['kino']);
    if (isset(store_read('konta')[$key])) { return; }
    store_tx('konta', function (&$d) use ($key) {
        $d[$key] = ['klucz' => $key, 'miasto' => DEMO['miasto'], 'kino' => DEMO['kino'], 'grupa' => 'B', 'spoza_listy' => true, 'demo' => true,
                    'email' => 'demo@patoagencja.com', 'haslo' => password_hash(DEMO['haslo'], PASSWORD_DEFAULT), 'aktywne' => true, 'wersja' => 1, 'utworzone' => date('c')];
    });
}

// ---------- actions ----------
function api(string $action): void {
    try {
        seed_demo();
        api_action($action);
    } catch (Throwable $e) {
        error_log('piesiul api: ' . $e->getMessage());
        fail('Chwilowy problem po naszej stronie. Spróbuj za kilka minut.', 503);
    }
}
function api_action(string $action): void {
    switch ($action) {
        case 'me':
            $a = current_account();
            if (!$a) { out(['ok' => true, 'zalogowane' => false]); }
            out(['ok' => true, 'zalogowane' => true, 'konto' => public_account($a), 'panel' => panel_for($a)]);

        case 'rejestracja':
            $in = input();
            $cityIn = clean_name(str($in, 'miasto', 80)); $cityOwn = clean_name(str($in, 'miasto_wlasne', 80));
            $name = str($in, 'kino', 120); $own = clean_name(str($in, 'kino_wlasne', 120));
            $email = mb_strtolower(str($in, 'email', 190)); $pass = s($in['haslo'] ?? '');
            $errors = [];
            $cityOutside = $cityIn === '__inne';
            if ($cityOutside) {
                $city = $cityOwn;
                if (!name_ok($city)) { $errors['miasto_wlasne'] = 'Wpisz nazwę miejscowości (litery, cyfry, spacje).'; }
                elseif (city_on_list($city)) { $errors['miasto_wlasne'] = 'Ta miejscowość jest na liście. Wybierz ją z listy.'; }
                $name = '__inne';
            } else {
                $city = $cityIn;
                if (!isset(kina()[$city])) { $errors['miasto'] = 'Wybierz miasto z listy.'; }
            }
            $outside = $name === '__inne';
            if ($outside) {
                $name = $own; $group = 'A';
                if (!name_ok($name)) { $errors['kino_wlasne'] = 'Wpisz nazwę kina (3 do 80 znaków: litery, cyfry, spacje i zwykła interpunkcja).'; }
                elseif (on_list($city, $name)) { $errors['kino_wlasne'] = 'To kino jest na liście M2. Wybierz je z listy kin.'; }
            } else {
                $group = cinema_group($city, $name);
                if ($group === null && empty($errors['miasto'])) { $errors['kino'] = 'Wybierz kino z listy.'; }
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'Sprawdź adres e-mail, np. kino@domena.pl.'; }
            if ($pp = password_problem($pass)) { $errors['haslo'] = $pp; }
            if (empty($in['regulamin'])) { $errors['regulamin'] = 'Zaakceptuj regulamin, żeby zgłosić kino.'; }
            if ($errors) { fail('Popraw zaznaczone pola.', 422, ['pola' => $errors]); }
            if (limit_hit('rej|' . ip_id(), 10, 3600, true)) { fail('Za dużo zgłoszeń z tej sieci. Spróbuj za godzinę.', 429); }
            $key = cinema_key($city, $name);
            // option A: a cinema from M2's list confirms from the address M2 has for it; others from the typed address
            $to = $outside ? [] : array_values(array_filter(m2_emails($city, $name), fn($m) => !isset(bounced_set()[mb_strtolower($m)])));
            $fromList = (bool)$to;
            if (!$to) { $to = [$email]; }
            [$tok, $tokHash] = new_token();
            $acc = ['klucz' => $key, 'miasto' => $city, 'kino' => $name, 'grupa' => $group, 'spoza_listy' => $outside, 'miasto_spoza_listy' => $cityOutside,
                    'email' => $email, 'email_potwierdzenia' => $to, 'haslo' => password_hash($pass, PASSWORD_DEFAULT), 'aktywne' => false, 'wersja' => 1,
                    'potwierdzenie' => ['hash' => $tokHash, 'do' => time() + CONFIRM_TTL],
                    'zgoda' => ['regulamin' => true, 'kiedy' => date('c'), 'wersja' => 'robocza-2026-11'], 'utworzone' => date('c')];
            $res = store_tx('konta', function (&$d) use ($key, $acc) {
                $old = $d[$key] ?? null;
                // an unconfirmed claim older than the confirm window can be taken over; an active account cannot
                $deadLink = $old && empty($old['aktywne']) && !empty($old['email_potwierdzenia']) && !array_filter($old['email_potwierdzenia'], fn($m) => !isset(bounced_set()[mb_strtolower($m)]));
                if ($old && !$deadLink && (!empty($old['aktywne']) || ($old['potwierdzenie']['do'] ?? 0) > time())) { return false; }
                $d[$key] = $acc; return true;
            });
            if (!$res) { fail('To kino ma już konto albo czeka na potwierdzenie. Zaloguj się albo ustaw nowe hasło.', 409, ['pola' => ['kino' => 'To kino ma już konto.']]); }
            $link = site_url('potwierdz?t=' . $tok);
            $e = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES);
            send_mail(implode(', ', $to), 'Potwierdź zgłoszenie kina do konkursu GRAJ Z M2 FILMS',
                "Cześć!\n\nDostaliśmy zgłoszenie kina {$name} ({$city}) do konkursu GRAJ Z M2 FILMS, zgodnie z regulaminem twoje kino zostało przypisane do grupy {$group}.\n\n"
                . ($fromList ? "Adres kontaktowy podany w zgłoszeniu: {$email}\n\n" : '')
                . "Potwierdź zgłoszenie, klikając link (ważny 7 dni):\n{$link}\n\nJeśli to nie Ty, zignoruj tę wiadomość.\n\nZespół M2 Films",
                mail_html(['Cześć!', 'Dostaliśmy zgłoszenie kina <strong>' . $e($name) . ' (' . $e($city) . ')</strong> do konkursu <strong>GRAJ Z M2 FILMS</strong>, zgodnie z regulaminem twoje kino zostało przypisane do <strong style="color:#C2410C">grupy ' . $e($group) . '</strong>.']
                    + ($fromList ? [2 => 'Adres kontaktowy podany w zgłoszeniu: ' . $e($email)] : [])
                    + [3 => 'Potwierdź zgłoszenie, klikając przycisk (link ważny 7 dni):'],
                    ['Potwierdź zgłoszenie', $link], 'Jeśli to nie Ty, zignoruj tę wiadomość.'));
            out(['ok' => true, 'potwierdz' => true, 'email' => $fromList ? implode(', ', array_map('mask_email', $to)) : $email, 'z_listy' => $fromList] + (PREVIEW ? ['link_podglad' => app_base() . 'potwierdz?t=' . $tok] : []));

        case 'logowanie':
            $in = input();
            $key = cinema_key(str($in, 'miasto', 80), str($in, 'kino', 120)); $pass = s($in['haslo'] ?? '');
            if (limit_hit('log|' . ip_id(), 12, 900, false) || limit_hit('logk|' . $key, 10, 900, false)) { fail('Za dużo nieudanych prób. Spróbuj za 15 minut.', 429); }
            $acc = store_read('konta')[$key] ?? null;
            $hash = $acc['haslo'] ?? '$2y$10$wou3ua.pp8WZxGM.GG3uJO64J7dvbdyB2LmZtd9EITxNkeD3ipICa'; // same cost for missing accounts
            $good = strpos($pass, "\0") === false && password_verify($pass, $hash) && $acc;
            if (!$good) {
                limit_hit('log|' . ip_id(), 12, 900, true); limit_hit('logk|' . $key, 10, 900, true);
                fail('Nie pasuje kino albo hasło. Sprawdź i spróbuj jeszcze raz.', 401);
            }
            if (empty($acc['aktywne'])) { fail('Potwierdź najpierw zgłoszenie linkiem z maila. Nie dotarł? Sprawdź spam albo zgłoś kino jeszcze raz za 7 dni.', 403); }
            login_session($acc);
            out(['ok' => true, 'konto' => public_account($acc), 'panel' => panel_for($acc)]);

        case 'wyloguj':
            input();
            if (sess_start(false)) { $_SESSION = []; session_destroy(); }
            setcookie('piesiul_konto', '', ['expires' => time() - 3600, 'path' => app_base(), 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
            out(['ok' => true]);

        case 'spoza-listy':
            // confirmed cities and cinemas outside M2's list, so they can pick themselves at login; never e-mails
            $out = [];
            foreach (store_read('konta') as $a) {
                if (!empty($a['aktywne']) && (!empty($a['spoza_listy']) || !empty($a['miasto_spoza_listy']))) { $out[$a['miasto']][] = $a['kino']; }
            }
            out(['ok' => true, 'kina' => $out]);

        case 'przypomnij':
            $in = input();
            $key = cinema_key(str($in, 'miasto', 80), str($in, 'kino', 120));
            if (limit_hit('rst|' . ip_id(), 6, 3600, true)) { fail('Za dużo próśb o nowe hasło. Spróbuj za godzinę.', 429); }
            [$tok, $tokHash] = new_token();
            $acc = store_tx('konta', function (&$d) use ($key, $tokHash) {
                if (empty($d[$key]['aktywne'])) { return null; }
                $d[$key]['reset'] = ['hash' => $tokHash, 'do' => time() + TOKEN_TTL];
                return $d[$key];
            });
            if ($acc) {
                $rl = site_url('nowe-haslo?t=' . $tok);
                send_mail(implode(', ', $acc['email_potwierdzenia'] ?? [$acc['email']]), 'Nowe hasło do konkursu GRAJ Z M2 FILMS',
                    "Cześć!\n\nKtoś (pewnie Ty) poprosił o nowe hasło dla {$acc['kino']} ({$acc['miasto']}).\nUstaw je tutaj, link działa przez godzinę:\n" . $rl . "\n\nJeśli to nie Ty, zignoruj tę wiadomość. Dotychczasowe hasło nadal działa.\n\nZespół M2 Films",
                    mail_html(['Cześć!', 'Ktoś (pewnie Ty) poprosił o nowe hasło dla <strong>' . htmlspecialchars($acc['kino'] . ' (' . $acc['miasto'] . ')') . '</strong>. Ustaw je przyciskiem poniżej, link działa przez godzinę.'],
                        ['Ustaw nowe hasło', $rl], 'Jeśli to nie Ty, zignoruj tę wiadomość. Dotychczasowe hasło nadal działa.'));
            }
            // same answer either way, so nobody can probe which cinemas have accounts or what e-mail they use
            out(['ok' => true, 'info' => 'Jeśli to kino ma konto, wysłaliśmy link do ustawienia nowego hasła na adres, na który przyszło potwierdzenie zgłoszenia.']);

        default:
            fail('Nie ma takiej akcji.', 404);
    }
}

// ---------- pages opened from e-mail links ----------
function page_start(string $title): void {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>' . htmlspecialchars($title) . ' · Piesiul</title><style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:#F5F5F4;color:#1C1917;font:16px/1.5 system-ui,-apple-system,sans-serif}form,.box{width:100%;max-width:420px;background:#fff;border-radius:20px;padding:28px;display:flex;flex-direction:column;gap:14px;box-shadow:0 20px 50px rgba(0,0,0,.08)}h1{margin:0;font-size:28px}label{font-weight:600}input{width:100%;min-height:52px;padding:0 14px;border:1.5px solid #D6D3D1;border-radius:12px;font:inherit;font-size:16px}input:focus{outline:none;border-color:#F2661C;box-shadow:0 0 0 4px rgba(242,102,28,.18)}button,a.b{min-height:52px;border:0;border-radius:12px;background:#C2410C;color:#fff;font:700 16px system-ui;cursor:pointer;text-decoration:none;display:flex;align-items:center;justify-content:center}.err{color:#B42318;font-weight:600;margin:0}p{margin:0;color:#57534E}</style></head><body>';
}
function token_key(string $field, string $token): ?string {
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) { return null; }
    $h = hash('sha256', $token);
    foreach (store_read('konta') as $k => $a) {
        if (!empty($a[$field]['hash']) && hash_equals($a[$field]['hash'], $h) && ($a[$field]['do'] ?? 0) > time()) { return $k; }
    }
    return null;
}
function confirm_page(): void {
    try {
        $token = s($_GET['t'] ?? '');
        $key = token_key('potwierdzenie', $token);
        $acc = $key ? store_tx('konta', function (&$d) use ($key, $token) {
            $a = $d[$key] ?? null;
            if (!$a || empty($a['potwierdzenie']) || !hash_equals($a['potwierdzenie']['hash'], hash('sha256', $token))) { return null; }
            $d[$key]['aktywne'] = true; unset($d[$key]['potwierdzenie']);
            return $d[$key];
        }) : null;
    } catch (Throwable $e) { error_log('piesiul confirm: ' . $e->getMessage()); $acc = null; }
    page_start('Potwierdzenie');
    if ($acc) {
        login_session($acc);
        echo '<div class="box"><h1>Dziękujemy za zgłoszenie!</h1><p>' . htmlspecialchars($acc['kino'] . ' bierze udział w konkursie. Naszą zabawę zaczynamy już w styczniu, trzymamy kciuki!') . (!empty($acc['spoza_listy']) || !empty($acc['miasto_spoza_listy']) ? ' Kino spoza listy M2 sprawdzimy jeszcze ręcznie.' : '') . '</p><a class="b" href="' . htmlspecialchars(app_base()) . '">Przejdź do panelu kina</a></div>';
    } else {
        echo '<div class="box"><h1>Link nie działa</h1><p>Link wygasł albo był już użyty. Jeśli kino jest już potwierdzone, po prostu się zaloguj.</p><a class="b" href="' . htmlspecialchars(app_base()) . '">Wróć na stronę</a></div>';
    }
    echo '</body></html>';
    exit;
}
function reset_page(): void {
    $token = s($_GET['t'] ?? '') ?: s($_POST['t'] ?? '');
    $err = ''; $ok = false;
    try {
        $key = token_key('reset', $token);
        if ($key && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $p1 = s($_POST['haslo'] ?? ''); $p2 = s($_POST['haslo2'] ?? '');
            if ($pp = password_problem($p1)) { $err = $pp; }
            elseif ($p1 !== $p2) { $err = 'Hasła się różnią.'; }
            else {
                $ok = (bool)store_tx('konta', function (&$d) use ($key, $token, $p1) {
                    $r = $d[$key]['reset'] ?? null;   // check again under the lock: one token, one use
                    if (!$r || !hash_equals($r['hash'], hash('sha256', $token)) || $r['do'] <= time()) { return false; }
                    $d[$key]['haslo'] = password_hash($p1, PASSWORD_DEFAULT);
                    $d[$key]['wersja'] = ($d[$key]['wersja'] ?? 1) + 1;   // logs out every other session
                    unset($d[$key]['reset']);
                    return true;
                });
                if (!$ok) { $key = null; }
            }
        }
    } catch (Throwable $e) { error_log('piesiul reset: ' . $e->getMessage()); $key = null; }
    page_start('Nowe hasło');
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES);
    if ($ok) {
        if (function_exists('grant_access')) { grant_access(); }
        echo '<div class="box"><h1>Gotowe</h1><p>Nowe hasło jest ustawione. Zaloguj się: miasto, kino i nowe hasło.</p><a class="b" href="' . $e(app_base()) . '">Przejdź do logowania</a></div>';
    } elseif (!$key) {
        echo '<div class="box"><h1>Link nie działa</h1><p>Link wygasł albo był już użyty. Poproś o nowy w oknie logowania (Nie pamiętam hasła).</p><a class="b" href="' . $e(app_base()) . '">Wróć na stronę</a></div>';
    } else {
        echo '<form method="post"><h1>Ustaw nowe hasło</h1><input type="hidden" name="t" value="' . $e($token) . '"><label for="h1">Nowe hasło</label><input id="h1" name="haslo" type="password" minlength="8" maxlength="72" autocomplete="new-password" required autofocus aria-describedby="hh"><p id="hh">Co najmniej 8 znaków.</p><label for="h2">Powtórz hasło</label><input id="h2" name="haslo2" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>' . ($err ? '<p class="err" role="alert">' . $e($err) . '</p>' : '') . '<button type="submit">Zapisz hasło</button></form>';
    }
    echo '</body></html>';
    exit;
}

// ---------- strona dla M2: lista zgłoszeń (za osobnym hasłem) ----------
const ADMIN_HASH = '$2y$12$ixHQSJUjCVsm0WnGkyBAl.n0AlHPhDYcXForPzUV7oIKkKy6TKdv.';
const ADMIN_TTL = 12 * 3600;
function admin_token(int $exp): string { return $exp . '.' . hash_hmac('sha256', 'm2-admin|' . $exp, ADMIN_HASH); }
function admin_ok(): bool {
    $c = s($_COOKIE['m2_admin'] ?? '');
    if (!preg_match('/^(\d{10})\.[a-f0-9]{64}$/', $c, $m) || (int)$m[1] < time()) { return false; }
    return hash_equals(admin_token((int)$m[1]), $c);
}
function admin_csrf(): string { return hash_hmac('sha256', 'csrf|' . s($_COOKIE['m2_admin'] ?? ''), ADMIN_HASH); }
function admin_head(string $title): void {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!DOCTYPE html><html lang="pl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>' . htmlspecialchars($title) . '</title><style>'
       . ':root{--ink:#1C1917;--mut:#57534E;--acc:#C2410C;--line:#E7E5E4;--bg:#F5F5F4}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif}'
       . '.wrap{max-width:1280px;margin:0 auto;padding:20px 16px 60px}h1{font-size:26px;margin:0 0 4px}.mut{color:var(--mut)}'
       . '.box{background:#fff;border-radius:16px;padding:18px;margin:16px 0;box-shadow:0 8px 24px rgba(0,0,0,.05)}'
       . '.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px}.st{background:#fff;border-radius:14px;padding:14px}.st b{display:block;font-size:28px;line-height:1.1}.st span{color:var(--mut);font-size:13px}'
       . '.tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center}input,select,button,.btn{font:inherit;min-height:40px;border-radius:10px;border:1.5px solid #D6D3D1;padding:0 12px;background:#fff;color:var(--ink)}'
       . 'button,.btn{cursor:pointer;font-weight:700;text-decoration:none;display:inline-flex;align-items:center}.pri{background:var(--acc);border-color:var(--acc);color:#fff}'
       . '.tw{overflow-x:auto;background:#fff;border-radius:16px}table{border-collapse:collapse;width:100%;min-width:900px}th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--mut);background:#FAFAF9;position:sticky;top:0}'
       . '.tag{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap}.ok{background:#DCF3E6;color:#0B5D3B}.wait{background:#FEF3C7;color:#92400E}.out{background:#FFE9DC;color:#9A3A06}.chk{background:#E0E7FF;color:#3730A3}'
       . 'td form{display:inline-flex;gap:4px;margin:2px 0}td button,td select{min-height:32px;padding:0 8px;font-size:13px}.msg{background:#DCF3E6;border-radius:12px;padding:10px 14px;margin:12px 0}.err{color:#B42318;font-weight:600}'
       . '.login{max-width:380px;margin:12vh auto;background:#fff;border-radius:20px;padding:28px;display:flex;flex-direction:column;gap:12px}.login input,.login button{min-height:50px}'
       . '</style></head><body>';
}
function admin_page(): void {
    $self = app_base() . 'panel-m2';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    try {
        // dla wysyłki przypomnień z GitHub Actions (nie dla klienta): które kina już się zgłosiły; bez e-maili
        if (isset($_GET['zgloszone'])) {
            $want = brevo_key() !== '' ? hash_hmac('sha256', 'zgloszone', brevo_key()) : '';
            if ($want === '' || !hash_equals($want, s($_SERVER['HTTP_X_PIESIUL_KLUCZ'] ?? ''))) { http_response_code(403); exit; }
            $out = [];
            foreach (store_read('konta') as $a) {
                if (!empty($a['aktywne']) || ($a['potwierdzenie']['do'] ?? 0) > time()) { $out[] = [$a['miasto'], $a['kino']]; }
            }
            header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
            echo json_encode(['zgloszone' => $out], JSON_UNESCAPED_UNICODE); exit;
        }
        // logowanie
        if (!admin_ok()) {
            $err = '';
            if ($method === 'POST' && isset($_POST['haslo'])) {
                usleep(300000);
                if (limit_hit('adm|' . ip_id(), 8, 900, false)) { $err = 'Za dużo prób. Spróbuj za 15 minut.'; }
                elseif (password_verify(s($_POST['haslo']), ADMIN_HASH)) {
                    $exp = time() + ADMIN_TTL;
                    setcookie('m2_admin', admin_token($exp), ['expires' => $exp, 'path' => app_base(), 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
                    header('Location: ' . $self, true, 303); exit;
                } else { limit_hit('adm|' . ip_id(), 8, 900, true); $err = 'Złe hasło.'; }
            }
            admin_head('Zgłoszenia kin · M2 Films');
            echo '<form class="login" method="post" action="' . htmlspecialchars($self) . '"><h1>Zgłoszenia kin</h1><p class="mut">Strona dla zespołu M2 Films.</p><label for="h"><b>Hasło</b></label><input id="h" name="haslo" type="password" autocomplete="current-password" required autofocus>'
               . ($err ? '<p class="err" role="alert">' . htmlspecialchars($err) . '</p>' : '') . '<button class="pri" type="submit">Wejdź</button></form></body></html>';
            exit;
        }
        // akcje
        if ($method === 'POST') {
            if (!hash_equals(admin_csrf(), s($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Odśwież stronę i spróbuj jeszcze raz.'); }
            $act = s($_POST['akcja'] ?? ''); $key = s($_POST['klucz'] ?? ''); $msg = '';
            if ($act === 'wyloguj') {
                setcookie('m2_admin', '', ['expires' => time() - 3600, 'path' => app_base(), 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
                header('Location: ' . $self, true, 303); exit;
            }
            if (($m = admin_results_action($act)) !== null) {
                store_tx('dziennik-m2', function (&$d) use ($m) { $d[] = ['kiedy' => date('c'), 'co' => $m]; return true; });
                header('Location: ' . $self . '?ok=' . rawurlencode($m), true, 303); exit;
            }
            $res = store_tx('konta', function (&$d) use ($act, $key, &$msg) {
                if (!isset($d[$key]) || $key === cinema_key(DEMO['miasto'], DEMO['kino'])) { return false; }
                $a = &$d[$key];
                if ($act === 'zatwierdz') { $a['sprawdzone'] = date('c'); $msg = 'Zatwierdzono: ' . $a['kino']; }
                elseif ($act === 'grupa' && in_array($_POST['grupa'] ?? '', ['A', 'B', 'C', 'D'], true)) { $a['grupa'] = $_POST['grupa']; $msg = $a['kino'] . ': grupa ' . $a['grupa']; }
                elseif ($act === 'usun') { $msg = 'Usunięto zgłoszenie: ' . $a['kino'] . ' (' . $a['miasto'] . ')'; unset($d[$key]); }
                else { return false; }
                return true;
            });
            if ($res) {
                store_tx('dziennik-m2', function (&$d) use ($msg) { $d[] = ['kiedy' => date('c'), 'co' => $msg]; if (count($d) > 2000) { $d = array_slice($d, -2000); } return true; });
            }
            header('Location: ' . $self . '?ok=' . rawurlencode($res ? $msg : 'Nie udało się (odśwież stronę).'), true, 303); exit;
        }
        if (brevo_key() !== '') { invite_events(isset($_GET['odswiez'])); }   // najpierw dane z Brevo, żeby lista zgłoszeń znała odbite adresy
        $konta = store_read('konta');
        unset($konta[cinema_key(DEMO['miasto'], DEMO['kino'])]);
        $rows = [];
        foreach ($konta as $k => $a) {
            $active = !empty($a['aktywne']);
            if (!$active && ($a['potwierdzenie']['do'] ?? 0) < time()) { $stan = 'wygasło'; }
            else { $stan = $active ? 'potwierdzone' : 'czeka'; }
            $rows[] = ['klucz' => $k, 'kino' => $a['kino'], 'miasto' => $a['miasto'], 'grupa' => $a['grupa'], 'stan' => $stan,
                       'spoza' => !empty($a['spoza_listy']) || !empty($a['miasto_spoza_listy']), 'sprawdzone' => !empty($a['sprawdzone']),
                       'email' => $a['email'] ?? '', 'potw' => implode(', ', $a['email_potwierdzenia'] ?? []), 'odbity' => empty($a['aktywne']) && !empty($a['email_potwierdzenia']) && (bool)array_filter($a['email_potwierdzenia'], fn($m) => isset(bounced_set()[mb_strtolower($m)])), 'kiedy' => $a['utworzone'] ?? ''];
        }
        usort($rows, fn($x, $y) => strcmp($y['kiedy'], $x['kiedy']));
        if (isset($_GET['raport'])) { invite_report_csv(); }
        if (isset($_GET['mail'])) { invite_mail_page(s($_GET['mail'])); }
        if (isset($_GET['odbite'])) { bounced_csv(); }
        if (isset($_GET['linki'])) { links_csv(); }
        if (isset($_GET['szablon'])) {
            header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="wyniki-szablon.csv"');
            $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF"); fputcsv($f, ['Miasto', 'Kino', 'Grupa', 'Widzowie', 'Seanse'], ';');
            foreach (kina() as $city => $list) { foreach ($list as $row) { fputcsv($f, [$city, $row[0], $row[1], '', ''], ';'); } }
            exit;
        }
        // eksport
        if (isset($_GET['csv'])) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="zgloszenia-kin-' . date('Y-m-d-Hi') . '.csv"');
            header('Cache-Control: no-store');
            $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Kino', 'Miasto', 'Grupa', 'Stan', 'Spoza listy M2', 'Sprawdzone przez M2', 'E-mail kontaktowy', 'Potwierdzenie wysłane na', 'Data zgłoszenia'], ';');
            foreach ($rows as $r) {
                $cells = [$r['kino'], $r['miasto'], $r['grupa'], $r['stan'], $r['spoza'] ? 'tak' : 'nie', $r['spoza'] ? ($r['sprawdzone'] ? 'tak' : 'nie') : '', $r['email'], $r['potw'], $r['kiedy'] ? date('Y-m-d H:i', strtotime($r['kiedy'])) : ''];
                fputcsv($f, array_map(fn($c) => preg_match('/^[=+\-@]/', (string)$c) ? "'" . $c : $c, $cells), ';');
            }
            exit;
        }
        $cnt = ['potwierdzone' => 0, 'czeka' => 0, 'wygasło' => 0]; $grp = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0]; $out = 0; $todo = 0;
        foreach ($rows as $r) { $cnt[$r['stan']]++; if ($r['stan'] === 'potwierdzone') { $grp[$r['grupa']]++; if ($r['spoza']) { $out++; if (!$r['sprawdzone']) { $todo++; } } } }
        $all = 0; $inGroup = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0];
        foreach (kina() as $list) { foreach ($list as $row) { $all++; $inGroup[$row[1]] = ($inGroup[$row[1]] ?? 0) + 1; } }
        $csrf = admin_csrf(); $h = 'htmlspecialchars';
        admin_head('Zgłoszenia kin · M2 Films');
        echo '<div class="wrap"><div class="tools" style="justify-content:space-between"><div><h1>Zgłoszenia kin</h1><div class="mut">Stan na ' . date('d.m.Y, H:i') . '. Kino jest w konkursie po kliknięciu linku z maila (stan „potwierdzone”).</div></div>'
           . '<form method="post" action="' . $h($self) . '"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="akcja" value="wyloguj"><button type="submit">Wyloguj</button></form></div>';
        if (isset($_GET['ok'])) { echo '<div class="msg" role="status">' . $h(s($_GET['ok'])) . '</div>'; }
        echo '<div class="stats" style="margin-top:16px">'
           . '<div class="st"><b>' . $cnt['potwierdzone'] . '</b><span>potwierdzonych kin (z ' . $all . ' na liście M2)</span></div>'
           . '<div class="st"><b>' . $cnt['czeka'] . '</b><span>czeka na kliknięcie linku</span></div>';
        foreach ($grp as $g => $n) { echo '<div class="st"><b>' . $n . '</b><span>grupa ' . $g . ' (na liście ' . $inGroup[$g] . ')</span></div>'; }
        echo '<div class="st"><b>' . $out . '</b><span>spoza listy' . ($todo ? ', <strong style="color:#9A3A06">' . $todo . ' do sprawdzenia</strong>' : '') . '</span></div></div>';
        echo invite_report_html($self, $csrf) . links_html($self) . admin_results_html($self, $csrf) . '<h2 style="margin:28px 0 6px">Zgłoszone kina</h2>';
        echo '<div class="box tools"><input id="q" type="search" placeholder="Szukaj kina, miasta, e-maila" aria-label="Szukaj" style="flex:1;min-width:200px">'
           . '<select id="fs" aria-label="Stan"><option value="">Wszystkie</option><option value="potwierdzone">Potwierdzone</option><option value="czeka">Czeka na link</option><option value="wygasło">Wygasło</option><option value="spoza">Spoza listy</option><option value="dosprawdzenia">Do sprawdzenia</option><option value="odbity">Link na odbity adres</option></select>'
           . '<a class="btn pri" href="' . $h($self) . '?csv=1">Pobierz do Excela (CSV)</a></div>';
        echo '<div class="tw"><table><thead><tr><th>Kino</th><th>Miasto</th><th>Grupa</th><th>Stan</th><th>E-mail kontaktowy</th><th>Zgłoszone</th><th>Spoza listy M2</th></tr></thead><tbody>';
        if (!$rows) { echo '<tr><td colspan="7" class="mut">Jeszcze nie ma zgłoszeń.</td></tr>'; }
        foreach ($rows as $r) {
            $tag = ['potwierdzone' => '<span class="tag ok">potwierdzone</span>', 'czeka' => '<span class="tag wait">czeka na link</span>', 'wygasło' => '<span class="tag">link wygasł</span>'][$r['stan']];
            $flt = $r['stan'] . ($r['spoza'] ? ' spoza' . ($r['sprawdzone'] ? '' : ' dosprawdzenia') : '') . ($r['odbity'] ? ' odbity' : '');
            if ($r['odbity']) { $tag .= '<br><span class="tag out" title="Link potwierdzający poszedł na adres, który się odbił. Kino może zgłosić się ponownie, link pójdzie wtedy na adres z formularza.">link na odbity adres</span>'; }
            $hid = '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="klucz" value="' . $h($r['klucz']) . '">';
            $act = '';
            if ($r['spoza']) {
                $act = ($r['sprawdzone'] ? '<span class="tag chk">sprawdzone</span><br>' : '<span class="tag out">do sprawdzenia</span><br>'
                       . '<form method="post" action="' . $h($self) . '">' . $hid . '<input type="hidden" name="akcja" value="zatwierdz"><button type="submit">Zostaw</button></form> ')
                     . '<form method="post" action="' . $h($self) . '">' . $hid . '<input type="hidden" name="akcja" value="grupa"><select name="grupa" aria-label="Grupa">'
                     . implode('', array_map(fn($g) => '<option' . ($g === $r['grupa'] ? ' selected' : '') . '>' . $g . '</option>', ['A', 'B', 'C', 'D'])) . '</select><button type="submit">Zmień grupę</button></form> '
                     . '<form method="post" action="' . $h($self) . '" onsubmit="return confirm(\'Usunąć zgłoszenie tego kina? Kino zniknie z konkursu.\')">' . $hid . '<input type="hidden" name="akcja" value="usun"><button type="submit">Odrzuć</button></form>';
            }
            echo '<tr data-f="' . $h($flt) . '" data-q="' . $h(mb_strtolower($r['kino'] . ' ' . $r['miasto'] . ' ' . $r['email'])) . '"><td><b>' . $h($r['kino']) . '</b></td><td>' . $h($r['miasto']) . '</td><td>' . $h($r['grupa']) . '</td><td>' . $tag . '</td><td>'
               . $h($r['email']) . ($r['potw'] && $r['potw'] !== $r['email'] ? '<br><span class="mut" style="font-size:12px">link wysłany na: ' . $h($r['potw']) . '</span>' : '') . '</td><td>' . ($r['kiedy'] ? date('d.m.Y H:i', strtotime($r['kiedy'])) : '') . '</td><td>' . ($act ?: '<span class="mut">nie</span>') . '</td></tr>';
        }
        echo '</tbody></table></div><p class="mut" style="margin-top:14px">Kina spoza listy trafiają do grupy A. „Zostaw” oznacza, że je sprawdziliście, „Odrzuć” usuwa zgłoszenie.</p></div>'
           . '<script>(function(){var q=document.getElementById("q"),fs=document.getElementById("fs"),tr=[].slice.call(document.querySelectorAll("tbody tr[data-f]"));function go(){var t=q.value.trim().toLowerCase(),f=fs.value;tr.forEach(function(r){r.hidden=!((!t||r.dataset.q.indexOf(t)>-1)&&(!f||(" "+r.dataset.f+" ").indexOf(" "+f+" ")>-1));});}q.addEventListener("input",go);fs.addEventListener("change",go);})();</script></body></html>';
        exit;
    } catch (Throwable $e) {
        error_log('piesiul admin: ' . $e->getMessage());
        http_response_code(503); admin_head('Błąd'); echo '<div class="wrap"><h1>Chwilowy błąd</h1><p>Odśwież stronę za chwilę.</p></div></body></html>'; exit;
    }
}

// ---------- Brevo (maile przez API, klucz tylko na serwerze w _app/brevo.json) ----------
function brevo_key(): string {
    static $k = null;
    if ($k === null) { $f = __DIR__ . '/brevo.json'; $k = is_file($f) ? s((json_decode((string)file_get_contents($f), true) ?: [])['klucz'] ?? '') : ''; }
    return $k;
}
function brevo_send(array $payload): bool {
    if (brevo_key() === '' || !function_exists('curl_init')) { return false; }
    $payload += ['sender' => ['name' => 'Konkurs Piesiul · M2 Films', 'email' => MAIL_FROM]];
    $ch = curl_init((getenv('PIESIUL_BREVO_API') ?: 'https://api.brevo.com/v3') . '/smtp/email');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['api-key: ' . brevo_key(), 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code < 200 || $code >= 300) { error_log('piesiul brevo ' . $code . ' ' . substr((string)$r, 0, 300)); return false; }
    return true;
}

// ---------- wyniki od M2: plik CSV/XLSX -> wersja robocza -> publikacja -> maile do kin ----------
function sheet_rows(string $path, string $name): array {
    if (preg_match('/\.xlsx$/i', $name)) {
        $z = new ZipArchive();
        if ($z->open($path) !== true) { throw new RuntimeException('Nie da się otworzyć pliku Excela.'); }
        $shared = [];
        if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = simplexml_load_string($x, 'SimpleXMLElement', LIBXML_NONET);
            foreach ($sx->si as $si) { $t = ''; foreach ($si->xpath('.//*[local-name()="t"]') as $n) { $t .= (string)$n; } $shared[] = $t; }
        }
        $x = $z->getFromName('xl/worksheets/sheet1.xml'); $z->close();
        if ($x === false) { throw new RuntimeException('W pliku nie ma pierwszego arkusza.'); }
        $sx = simplexml_load_string($x, 'SimpleXMLElement', LIBXML_NONET);
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            $r = [];
            foreach ($row->c as $c) {
                $col = 0; foreach (str_split(preg_replace('/\d+/', '', (string)$c['r'])) as $ch) { $col = $col * 26 + ord($ch) - 64; }
                $t = (string)$c['t'];
                $v = $t === 's' ? ($shared[(int)$c->v] ?? '') : ($t === 'inlineStr' ? (string)$c->is->t : (string)$c->v);
                $r[$col - 1] = $v;
            }
            if ($r) { $max = max(array_keys($r)); $rows[] = array_map(fn($i) => $r[$i] ?? '', range(0, $max)); }
        }
        return $rows;
    }
    $raw = (string)file_get_contents($path);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) { $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1250'); }
    $first = strtok($raw, "\n");
    $sep = substr_count($first, ';') >= substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    $rows = [];
    foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) { if (trim($line) !== '') { $rows[] = str_getcsv($line, $sep); } }
    return $rows;
}
function num($v): ?float {
    $v = str_replace([' ', "\xC2\xA0"], '', trim((string)$v));
    if ($v === '') { return null; }
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? (float)$v : null;
}
/** parse M2's weekly file: columns Miasto, Kino, Widzowie (łącznie od 1.01), Seanse (łącznie od 1.01) */
function parse_results(string $path, string $file): array {
    $rows = sheet_rows($path, $file);
    $hdr = null; $cols = [];
    foreach ($rows as $i => $r) {
        $c = [];
        foreach ($r as $j => $v) {
            $v = mb_strtolower(trim((string)$v));
            if (strpos($v, 'miast') !== false || strpos($v, 'miejsc') !== false) { $c['miasto'] = $c['miasto'] ?? $j; }
            elseif (strpos($v, 'kino') !== false || strpos($v, 'nazwa') !== false) { $c['kino'] = $c['kino'] ?? $j; }
            elseif (strpos($v, 'widz') !== false || strpos($v, 'frekw') !== false) { $c['widzowie'] = $c['widzowie'] ?? $j; }
            elseif (strpos($v, 'seans') !== false) { $c['seanse'] = $c['seanse'] ?? $j; }
        }
        if (count($c) === 4) { $hdr = $i; $cols = $c; break; }
        if ($i > 10) { break; }
    }
    if ($hdr === null) { throw new RuntimeException('Nie znalazłem nagłówków. Pierwszy wiersz musi mieć kolumny: Miasto, Kino, Widzowie, Seanse.'); }
    // lookup: list cinemas + confirmed cinemas outside the list
    $idx = [];
    foreach (kina() as $city => $list) { foreach ($list as $row) { $idx[cinema_key($city, $row[0])] = [$city, $row[0], $row[1]]; } }
    foreach (store_read('konta') as $k => $a) { if (!empty($a['aktywne']) && !isset($idx[$k])) { $idx[$k] = [$a['miasto'], $a['kino'], $a['grupa']]; } }
    $out = []; $bad = []; $miss = [];
    foreach (array_slice($rows, $hdr + 1, null, true) as $i => $r) {
        $city = clean_name((string)($r[$cols['miasto']] ?? '')); $name = clean_name((string)($r[$cols['kino']] ?? ''));
        if ($city === '' && $name === '') { continue; }
        $k = cinema_key($city, $name);
        $w = num($r[$cols['widzowie']] ?? ''); $sn = num($r[$cols['seanse']] ?? '');
        if (!isset($idx[$k])) { $miss[] = 'wiersz ' . ($i + 1) . ': ' . $name . ' (' . $city . ')'; continue; }
        if ($w === null || $sn === null || $w < 0 || $sn < 0) { $bad[] = 'wiersz ' . ($i + 1) . ': ' . $name . ' (' . $city . '), brak liczby widzów albo seansów'; continue; }
        $p = PROGI[$idx[$k][2]];
        $out[$k] = ['pct' => round(($w - $p) / $p * 100, 2), 'seanse' => (int)$sn, 'widzowie' => (int)$w];
    }
    if (!$out) { throw new RuntimeException('Nie dopasowałem żadnego kina. Sprawdź nazwy miast i kin (jak na liście M2).'); }
    return ['wiersze' => $out, 'niedopasowane' => $miss, 'bledy' => $bad, 'plik' => $file, 'wczytano' => date('c')];
}
function leaders(array $wiersze): array {
    $idx = [];
    foreach (kina() as $city => $list) { foreach ($list as $row) { $idx[cinema_key($city, $row[0])] = [$row[0] . ' (' . $city . ')', $row[1]]; } }
    foreach (store_read('konta') as $k => $a) { if (!isset($idx[$k])) { $idx[$k] = [$a['kino'] . ' (' . $a['miasto'] . ')', $a['grupa']]; } }
    $g = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
    foreach ($wiersze as $k => $w) { if (isset($idx[$k]) && $w['pct'] >= 0 && $w['seanse'] >= MIN_SEANSE) { $g[$idx[$k][1]][] = [$idx[$k][0], $w['pct'], $w['widzowie'] ?? null, $w['seanse']]; } }
    foreach ($g as &$l) { usort($l, fn($a, $b) => $b[1] <=> $a[1] ?: $b[3] <=> $a[3]); $l = array_slice($l, 0, 3); }
    return $g;
}
function fmt_pct(float $v): string { return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), 2, ',', '') . '%'; }
/** weekly results e-mail body; values are already HTML-safe (escaped text or Brevo placeholders) */
function results_html(array $v): string {
    return mail_html(array_values(array_filter(['Cześć!', trim($v['EXTRA']) !== '' ? '<span style="white-space:pre-line">' . $v['EXTRA'] . '</span>' : '', 'Są nowe wyniki konkursu <strong>GRAJ Z M2 FILMS</strong> (stan na ' . $v['DATA'] . ').',
        '<span style="display:block;background:#FFF1E8;border-radius:12px;padding:14px 16px"><strong>' . $v['KINO'] . '</strong><br>' . $v['WYNIK'] . '</span>',
        'Pełny wynik i ranking grupy zobaczysz po zalogowaniu.'])), ['Zobacz wyniki w panelu', site_url(function_exists('access_query') ? access_query() : '')]);
}
/** weekly e-mail to every confirmed cinema (contact address + the address the confirmation went to) */
function send_results_mail(string $subject, string $extra): array {
    $res = results(); $sent = 0; $fail = 0; $versions = [];
    foreach (store_read('konta') as $k => $a) {
        if (empty($a['aktywne']) || $k === cinema_key(DEMO['miasto'], DEMO['kino'])) { continue; }
        $p = panel_for($a);
        $line = !$p['dane'] ? 'Twoje kino nie ma jeszcze wyników w tym zestawieniu.'
              : ($p['zakwalifikowane'] ? 'Wzrost: ' . fmt_pct((float)$p['wynik']) . ', miejsce ' . $p['pozycja'] . '. w grupie ' . $p['grupa'] . '.'
              : 'Do progu w grupie ' . $p['grupa'] . ' brakuje jeszcze ' . $p['do_progu_widzow'] . ' widzów' . ($p['brak_seansow'] ? ' i ' . $p['brak_seansow'] . ' seansów' : '') . '.');
        $to = array_values(array_unique(array_merge([$a['email'] ?? ''], $a['email_potwierdzenia'] ?? [])));
        $to = array_values(array_filter($to, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if (!$to) { continue; }
        $body = "Cześć!\n\n" . ($extra !== '' ? $extra . "\n\n" : '') . "Są nowe wyniki konkursu GRAJ Z M2 FILMS (stan na " . date('d.m.Y', strtotime($res['aktualizacja'] ?? 'now')) . ").\n\n"
              . "{$a['kino']} ({$a['miasto']}): {$line}\n\nPełny wynik i ranking grupy zobaczysz po zalogowaniu:\n" . site_url() . "\n\nZespół M2 Films";
        $prm = ['KINO' => $a['kino'] . ' (' . $a['miasto'] . ')', 'WYNIK' => $line, 'DATA' => date('d.m.Y', strtotime($res['aktualizacja'] ?? 'now')), 'EXTRA' => $extra];
        if (brevo_key() !== '') {
            $versions[] = ['to' => array_map(fn($e) => ['email' => $e], array_slice($to, 0, 50)), 'params' => $prm + ['TRESC' => $body]];
        } else {
            send_mail(implode(', ', $to), $subject, $body, results_html(array_map('htmlspecialchars', $prm))) ? $sent++ : $fail++;
        }
    }
    foreach (array_chunk($versions, 500) as $chunk) {
        // Brevo: one call, a personal text per cinema through params; on error each mail goes separately
        @set_time_limit(300);
        $tpl = results_html(['KINO' => '{{ params.KINO }}', 'WYNIK' => '{{ params.WYNIK }}', 'DATA' => '{{ params.DATA }}', 'EXTRA' => htmlspecialchars($extra)]);
        $ok = brevo_send(['subject' => $subject, 'textContent' => '{{ params.TRESC }}', 'htmlContent' => $tpl, 'messageVersions' => $chunk]);
        if (!$ok) { foreach ($chunk as $v) { $pp = $v['params']; unset($pp['TRESC']); send_mail(implode(', ', array_column($v['to'], 'email')), $subject, $v['params']['TRESC'], results_html(array_map('htmlspecialchars', $pp))) ? $sent++ : $fail++; } }
        else { $sent += count($chunk); }
    }
    return [$sent, $fail];
}
function admin_results_action(string $act): ?string {
    if ($act === 'wyniki-wczytaj') {
        $f = $_FILES['plik'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 5 * 1024 * 1024) { return 'Nie udało się wgrać pliku (CSV albo XLSX, do 5 MB).'; }
        if (!preg_match('/\.(csv|xlsx|txt)$/i', s($f['name']))) { return 'Plik musi być w formacie CSV albo XLSX.'; }
        $d = parse_results($f['tmp_name'], s($f['name']));
        store_tx('wyniki-robocze', function (&$x) use ($d) { $x = $d; return true; });
        return 'Wczytano ' . count($d['wiersze']) . ' kin z pliku ' . $d['plik'] . '. Sprawdź podsumowanie niżej i opublikuj.';
    }
    if ($act === 'wyniki-odrzuc') { store_tx('wyniki-robocze', function (&$x) { $x = []; return true; }); return 'Wersja robocza usunięta.'; }
    if ($act === 'wyniki-opublikuj') {
        $d = store_read('wyniki-robocze');
        if (!$d) { return 'Nie ma wczytanego pliku.'; }
        $week = max(1, min(12, (int)($_POST['tydzien'] ?? 1)));
        store_tx('wyniki', function (&$x) use ($d, $week) { $x = ['aktualizacja' => date('c'), 'tydzien' => $week, 'wiersze' => $d['wiersze'], 'plik' => $d['plik']]; return true; });
        store_tx('wyniki-robocze', function (&$x) { $x = []; return true; });
        @copy(store_file('wyniki'), data_dir() . '/wyniki-tydzien-' . $week . '-' . date('Y-m-d-His') . '.json');
        return 'Wyniki opublikowane (tydzień ' . $week . '). Kina widzą je już w panelu.';
    }
    if ($act === 'maile-wyslij') {
        $res = results();
        if (!$res || !empty($res['przykladowe'])) { return 'Najpierw opublikuj wyniki.'; }
        $subject = trim(s($_POST['temat'] ?? '')) ?: 'Nowe wyniki konkursu GRAJ Z M2 FILMS';
        [$ok, $bad] = send_results_mail(mb_substr($subject, 0, 150), mb_substr(trim(s($_POST['tekst'] ?? '')), 0, 2000));
        store_tx('wyniki', function (&$x) use ($ok) { $x['maile'] = ['kiedy' => date('c'), 'ile' => $ok]; return true; });
        return 'Wysłano maile do ' . $ok . ' kin' . ($bad ? ', nie udało się: ' . $bad : '') . '.';
    }
    return null;
}
function admin_results_html(string $self, string $csrf): string {
    $h = 'htmlspecialchars'; $o = '<h2 style="margin:28px 0 6px">Wyniki tygodniowe</h2>';
    $hid = '<input type="hidden" name="csrf" value="' . $csrf . '">';
    $res = store_read('wyniki'); $draft = store_read('wyniki-robocze');
    $o .= '<div class="box"><p style="margin:0 0 10px">' . ($res && empty($res['przykladowe'])
        ? 'Opublikowane: <b>tydzień ' . (int)$res['tydzien'] . '</b>, ' . date('d.m.Y H:i', strtotime($res['aktualizacja'])) . ' (' . count($res['wiersze']) . ' kin, plik ' . $h($res['plik'] ?? '') . ').' . (!empty($res['maile']) ? ' Maile wysłane ' . date('d.m.Y H:i', strtotime($res['maile']['kiedy'])) . ' do ' . (int)$res['maile']['ile'] . ' kin.' : ' <b>Maile do kin jeszcze nie wysłane.</b>')
        : 'Nic jeszcze nie opublikowano.') . '</p>'
        . '<form class="tools" method="post" enctype="multipart/form-data" action="' . $h($self) . '">' . $hid . '<input type="hidden" name="akcja" value="wyniki-wczytaj"><input type="file" name="plik" accept=".csv,.xlsx" required aria-label="Plik z wynikami" style="padding-top:8px"><button type="submit" class="pri">Wczytaj plik</button>'
        . '<a class="btn" href="' . $h($self) . '?szablon=1">Pobierz szablon</a></form>'
        . '<p class="mut" style="margin:10px 0 0;font-size:13px">Kolumny: Miasto, Kino, Widzowie, Seanse (łącznie od 1 stycznia). Nazwy jak na liście kin M2. Wzrost liczymy wg regulaminu: (W − P) / P × 100%.</p></div>';
    if ($draft) {
        $o .= '<div class="box" style="border:2px solid #F2661C"><h3 style="margin:0 0 8px">Do sprawdzenia przed publikacją: ' . $h($draft['plik']) . '</h3><p>Dopasowano <b>' . count($draft['wiersze']) . '</b> kin.'
            . ($draft['niedopasowane'] ? ' <b style="color:#B42318">Nie dopasowano ' . count($draft['niedopasowane']) . ':</b></p><ul style="max-height:160px;overflow:auto;margin:6px 0">' . implode('', array_map(fn($x) => '<li>' . $h($x) . '</li>', $draft['niedopasowane'])) . '</ul>' : '</p>')
            . ($draft['bledy'] ? '<p><b style="color:#B42318">Błędne wiersze:</b></p><ul style="margin:6px 0">' . implode('', array_map(fn($x) => '<li>' . $h($x) . '</li>', $draft['bledy'])) . '</ul>' : '');
        $o .= '<div class="stats">';
        foreach (leaders($draft['wiersze']) as $g => $l) {
            $o .= '<div class="st"><span>Grupa ' . $g . ', prowadzą:</span>' . ($l ? '<ol style="margin:6px 0 0;padding-left:18px">' . implode('', array_map(fn($x) => '<li>' . $h($x[0]) . ' <span style="font-weight:700;color:#0B5D3B">' . fmt_pct($x[1]) . '</span></li>', $l)) . '</ol>' : '<p class="mut">nikt nad progiem</p>') . '</div>';
        }
        $o .= '</div><div class="tools" style="margin-top:14px"><form class="tools" method="post" action="' . $h($self) . '">' . $hid . '<input type="hidden" name="akcja" value="wyniki-opublikuj"><label>Tydzień <input name="tydzien" type="number" min="1" max="12" value="' . (min(12, (int)($res['tydzien'] ?? 0) + 1)) . '" style="width:80px"></label><button class="pri" type="submit">Opublikuj na stronie</button></form>'
            . '<form method="post" action="' . $h($self) . '">' . $hid . '<input type="hidden" name="akcja" value="wyniki-odrzuc"><button type="submit">Odrzuć plik</button></form></div></div>';
    }
    if ($res && empty($res['przykladowe'])) {
        $o .= '<div class="box"><h3 style="margin:0 0 8px">Mail do zgłoszonych kin</h3><form method="post" action="' . $h($self) . '" style="display:flex;flex-direction:column;gap:8px" onsubmit="return confirm(\'Wysłać mail do wszystkich potwierdzonych kin?\')">' . $hid . '<input type="hidden" name="akcja" value="maile-wyslij">'
            . '<input name="temat" value="Nowe wyniki konkursu GRAJ Z M2 FILMS" aria-label="Temat"><textarea name="tekst" rows="3" placeholder="Dodatkowy tekst na początku maila (opcjonalnie, np. ogłoszenie zwycięzców)" style="font:inherit;border:1.5px solid #D6D3D1;border-radius:10px;padding:10px"></textarea>'
            . '<p class="mut" style="margin:0;font-size:13px">Każde kino dostaje swój wynik (wzrost i miejsce albo ile brakuje do progu) i link do panelu.' . (brevo_key() !== '' ? ' Wysyłka przez Brevo.' : ' Wysyłka z serwera (Brevo nie jest podpięte).') . '</p><button class="pri" type="submit" style="align-self:flex-start">Wyślij maile</button></form></div>';
    }
    return $o;
}

// ---------- raport wysyłki zaproszeń: zdarzenia z Brevo (otwarcia, kliknięcia, odbicia) zestawione ze zgłoszeniami ----------
const RAPORT_TAG = 'zaproszenie-01-12';
function brevo_get(string $path, array $q): ?array {
    if (brevo_key() === '' || !function_exists('curl_init')) { return null; }
    for ($try = 0; $try < 5; $try++) {   // Brevo ogranicza liczbę zapytań o statystyki: przy 429 czekamy i ponawiamy
        $ch = curl_init((getenv('PIESIUL_BREVO_API') ?: 'https://api.brevo.com/v3') . $path . '?' . http_build_query($q));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['api-key: ' . brevo_key(), 'Accept: application/json']]);
        $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code === 429) { sleep(5 * ($try + 1)); continue; }
        if ($code < 200 || $code >= 300) { error_log('piesiul brevo GET ' . $code . ' ' . substr((string)$r, 0, 300)); return null; }
        usleep(1200000);
        return json_decode((string)$r, true) ?: [];
    }
    error_log('piesiul brevo GET 429 po 5 próbach'); return null;
}
/** email => [event => first date] for the invitation tag; refreshed once a day (or with „Odśwież teraz”) */
function invite_events(bool $fresh = false): ?array {
    static $mem = null;   // jedno pobranie na wejście, nawet gdy funkcję woła kilka sekcji panelu
    if ($mem !== null) { return $mem; }
    $mem = invite_events_load($fresh);
    return $mem;
}
function invite_events_load(bool $fresh): ?array {
    $c = store_read('raport-brevo');
    // raz dziennie: dane pobrane po ostatniej 10:00 (po porannej wysyłce przypomnień) są aktualne, starsze pobieramy od nowa
    $prog = strtotime('today 10:00'); if (time() < $prog) { $prog -= 86400; }
    if (!$fresh && $c && isset($c['fale']) && ($c['kiedy'] ?? 0) >= $prog) { return $c; }
    if ($fresh && $c && ($c['kiedy'] ?? 0) > time() - 900) { $c['swieze'] = true; return $c; }   // Brevo ogranicza zapytania: najwyżej co 15 min
    $lock = @fopen(data_dir() . '/raport-brevo.pobieranie', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($c) { $c['trwa'] = true; } return $c ?: null; }   // inne okno już pobiera
    @set_time_limit(600);
    $ev = []; $fale = [];
    // wszystkie maile konkursu naraz (zaproszenie i przypomnienia), rozdzielane po tagu wysyłki; potwierdzenia ze strony pomijamy
    $od = max('2026-12-01', date('Y-m-d', time() - 89 * 86400));
    foreach (['requests', 'delivered', 'opened', 'loadedByProxy', 'clicks', 'hardBounces', 'softBounces', 'blocked', 'spam'] as $type) {
        for ($off = 0; $off < 100000; $off += 2500) {
            $r = brevo_get('/smtp/statistics/events', ['event' => $type, 'limit' => 2500, 'offset' => $off, 'startDate' => $od, 'endDate' => date('Y-m-d'), 'sort' => 'asc']);
            if ($r === null) { flock($lock, LOCK_UN); if ($c) { $c['nieudane'] = time(); } return $c ?: null; }
            $list = $r['events'] ?? [];
            foreach ($list as $e) {
                $m = mb_strtolower((string)($e['email'] ?? ''));
                $tag = (string)($e['tag'] ?? (is_array($e['tags'] ?? null) ? ($e['tags'][0] ?? '') : ''));
                if ($m === '' || !preg_match('/^(zaproszenie|przypomnienie)-/', $tag)) { continue; }
                $fale[$tag][$type][$m] = true;
                if ($type !== 'requests' && !isset($ev[$m][$type])) { $ev[$m][$type] = (string)($e['date'] ?? ''); }
            }
            if (count($list) < 2500) { break; }
        }
    }
    uksort($fale, fn($a, $b) => strcmp($a === 'zaproszenie-01-12' ? '0' : $a, $b === 'zaproszenie-01-12' ? '0' : $b));   // zaproszenie, potem przypomnienia po dacie
    $c = ['kiedy' => time(), 'zdarzenia' => $ev, 'fale' => array_map(fn($t) => array_map('count', $t), $fale)];
    store_tx('raport-brevo', function (&$d) use ($c) { $d = $c; return true; });
    flock($lock, LOCK_UN);
    return $c;
}
/** one row per cinema on M2's list: what happened to the invitation and whether it registered */
function invite_report(array $events): array {
    $f = __DIR__ . '/kina-emaile.json';
    $mails = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $konta = store_read('konta'); $rows = [];
    foreach (kina() as $city => $list) {
        foreach ($list as $row) {
            $k = cinema_key($city, $row[0]); $em = $mails[$k] ?? [];
            $has = function (string $t) use ($em, $events) { foreach ($em as $m) { if (!empty($events[mb_strtolower($m)][$t])) { return true; } } return false; };
            $opened = $has('opened') || $has('clicks'); $proxy = $has('loadedByProxy'); $clicked = $has('clicks');
            $bounce = $has('hardBounces') ? 'twarde' : ($has('softBounces') && !$has('delivered') ? 'miękkie' : ($has('blocked') ? 'zablokowany' : ''));
            $a = $konta[$k] ?? null;
            $stan = !$a ? 'brak zgłoszenia' : (!empty($a['aktywne']) ? 'potwierdzone' : ((($a['potwierdzenie']['do'] ?? 0) < time()) ? 'link wygasł' : 'czeka na link'));
            $rows[] = ['kino' => $row[0], 'miasto' => $city, 'grupa' => $row[1], 'emaile' => implode(', ', $em), 'doreczony' => $has('delivered'),
                       'otwarty' => $opened, 'apple' => !$opened && $proxy, 'klik' => $clicked, 'odbicie' => $bounce, 'stan' => $stan, 'kod' => invite_codes()[$k] ?? ''];
        }
    }
    return $rows;
}
function invite_report_csv(): void {
    $c = invite_events(); $rows = invite_report($c['zdarzenia'] ?? []);
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="raport-zaproszenia-' . date('Y-m-d-Hi') . '.csv"'); header('Cache-Control: no-store');
    $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, ['Kino', 'Miasto', 'Grupa', 'Adresy z listy M2', 'Doręczony', 'Otworzył', 'Kliknął', 'Odbity adres', 'Zgłoszenie'], ';');
    foreach ($rows as $r) { fputcsv($f, [$r['kino'], $r['miasto'], $r['grupa'], $r['emaile'], $r['doreczony'] ? 'tak' : 'nie', $r['otwarty'] ? 'tak' : ($r['apple'] ? 'możliwe (Apple)' : 'nie'), $r['klik'] ? 'tak' : 'nie', $r['odbicie'], $r['stan']], ';'); }
    exit;
}
function invite_report_html(string $self, string $csrf): string {
    $h = 'htmlspecialchars';
    $o = '<h2 style="margin:28px 0 6px">Raport wysyłek: zaproszenie i przypomnienia</h2>';
    if (brevo_key() === '') { return $o . '<div class="box mut">Brevo nie jest podpięte, raport niedostępny.</div>'; }
    $c = invite_events(isset($_GET['odswiez']));
    if (!$c) { return $o . '<div class="box err">Nie udało się pobrać danych z Brevo. Spróbuj za chwilę.</div>'; }
    $rows = invite_report($c['zdarzenia'] ?? []);
    $cnt = fn($fn) => count(array_filter($rows, $fn));
    $notReg = fn($r) => in_array($r['stan'], ['brak zgłoszenia', 'link wygasł'], true);
    $hot = array_values(array_filter($rows, fn($r) => $r['otwarty'] && $notReg($r)));
    usort($hot, fn($a, $b) => $b['klik'] <=> $a['klik'] ?: strcmp($a['miasto'], $b['miasto']));
    $o .= '<div class="stats">'
        . '<div class="st"><b>' . count($rows) . '</b><span>kin na liście M2</span></div>'
        . '<div class="st"><b>' . $cnt(fn($r) => $r['doreczony']) . '</b><span>doręczono</span></div>'
        . '<div class="st"><b>' . $cnt(fn($r) => $r['otwarty']) . '</b><span>otworzyło maila</span></div>'
        . '<div class="st"><b>' . $cnt(fn($r) => $r['klik']) . '</b><span>kliknęło link</span></div>'
        . '<div class="st"><b>' . $cnt(fn($r) => $r['stan'] !== 'brak zgłoszenia') . '</b><span>zgłosiło się</span></div>'
        . '<div class="st"><b style="color:#C2410C">' . count($hot) . '</b><span>otworzyło, ale się nie zgłosiło</span></div>'
        . '<div class="st"><b>' . count(bounced_rows($c['zdarzenia'] ?? [])) . '</b><span>odbite adresy</span></div></div>';
    $o .= '<div class="box tools" style="justify-content:space-between"><span class="mut">' . (!empty($c['nieudane']) ? '<b style="color:#B42318">Nie udało się pobrać nowych danych (Brevo ogranicza liczbę zapytań), pokazuję ostatnie. Spróbuj za 15 minut.</b> ' : (!empty($c['swieze']) ? '<b>Dane są świeże, kolejne odświeżenie możliwe 15 minut po poprzednim.</b> ' : (!empty($c['trwa']) ? '<b>Dane właśnie się pobierają w innym oknie, odśwież stronę za minutę.</b> ' : ''))) . 'Dane z Brevo z ' . date('d.m.Y H:i', (int)$c['kiedy']) . ' (odświeżane codziennie po 10:00). „Otworzyło” liczy tylko pewne otwarcia; Apple Mail otwiera maile automatycznie, takie kina są osobno w pliku.</span>'
        . '<span class="tools"><a class="btn" href="' . $h($self) . '?odswiez=1">Odśwież teraz</a><a class="btn pri" href="' . $h($self) . '?raport=1">Pełny raport do Excela (CSV)</a></span></div>';
    $fl = $c['fale'] ?? [];
    if ($fl) {
        $name = fn($t) => $t === 'zaproszenie-01-12' ? 'Zaproszenie 1.12' : 'Przypomnienie ' . date('j.m', strtotime(substr($t, 14)));
        $o .= '<div class="tw" style="margin:12px 0 16px"><table style="min-width:640px"><thead><tr><th>Wysyłka</th><th>Wysłane</th><th>Doręczone</th><th>Otwarte</th><th>Kliknięte</th><th>Odbite</th></tr></thead><tbody>';
        foreach ($fl as $t => $n) {
            $o .= '<tr><td><b>' . $h($name($t)) . '</b></td><td>' . (int)($n['requests'] ?? 0) . '</td><td>' . (int)($n['delivered'] ?? 0) . '</td><td>' . (int)($n['opened'] ?? 0) . '</td><td>' . (int)($n['clicks'] ?? 0) . '</td><td>' . ((int)($n['hardBounces'] ?? 0) + (int)($n['softBounces'] ?? 0)) . '</td></tr>';
        }
        $o .= '</tbody></table></div><p class="mut" style="margin:-6px 0 14px;font-size:13px">Liczby to unikalne adresy w danej wysyłce. Kafelki niżej łączą wszystkie wysyłki: „otworzyło” znaczy, że kino otworzyło którykolwiek mail.</p>';
    }
    $o .= '<div class="tw"><table><thead><tr><th>Otworzyło, nie zgłosiło się</th><th>Miasto</th><th>Grupa</th><th>Adres z listy M2</th><th>Kliknęło link</th><th>Status</th></tr></thead><tbody>';
    if (!$hot) { $o .= '<tr><td colspan="6" class="mut">Brak takich kin.</td></tr>'; }
    foreach ($hot as $r) {
        $o .= '<tr><td><b>' . $h($r['kino']) . '</b></td><td>' . $h($r['miasto']) . '</td><td>' . $h($r['grupa']) . '</td><td>' . $h($r['emaile']) . '</td><td>' . ($r['klik'] ? '<span class="tag out">tak</span>' : 'nie') . '</td><td>' . $h($r['stan']) . '</td></tr>';
    }
    $bounced = bounced_rows($c['zdarzenia'] ?? []);
    $o .= '</tbody></table></div>';
    if ($bounced) {
        $o .= '<details class="box" open><summary style="cursor:pointer;font-weight:700">Odbite adresy (' . count($bounced) . '): do poprawienia na liście M2</summary>'
            . '<p style="margin:10px 0"><a class="btn pri" href="' . $h($self) . '?odbite=1">Pobierz odbite adresy do Excela (CSV)</a></p>'
            . '<p class="mut" style="margin:8px 0 10px">Każde kino ma własny link do formularza. „Pobierz .eml” otwiera w Outlooku gotowy szkic maila (temat i treść), wystarczy wpisać adres. „Podgląd maila” pokazuje maila w przeglądarce do skopiowania (Ctrl+A, Ctrl+C) i wklejenia w nową wiadomość.</p>'
            . '<div class="tw"><table><thead><tr><th>Kino</th><th>Odbity adres z listy M2</th><th>Indywidualny link</th><th>Mail</th></tr></thead><tbody>'
            . implode('', array_map(fn($r) => '<tr><td><b>' . $h($r['kino']) . '</b><br><span class="mut">' . $h($r['miasto'] . ', grupa ' . $r['grupa']) . '</span></td><td>' . $h($r['email']) . '<br><span class="mut">' . $h($r['rodzaj'] . ($r['data'] ? ', ' . $r['data'] : '')) . ($r['inne'] !== '' ? '<br>inne adresy kina: ' . $h($r['inne']) : '') . '</span></td>'
                . ($r['kod'] !== '' ? '<td><code style="font-size:12px">' . $h(SITE . '/?kino=' . $r['kod']) . '</code><br><button type="button" onclick="navigator.clipboard.writeText(\'' . $h(SITE . '/?kino=' . $r['kod']) . '\');this.textContent=\'Skopiowano\'">Kopiuj link</button></td>'
                  . '<td style="white-space:nowrap"><a class="btn" href="' . $h($self) . '?mail=' . $h($r['kod']) . '" target="_blank" rel="noopener">Podgląd maila</a> <a class="btn" href="' . $h($self) . '?mail=' . $h($r['kod']) . '&amp;eml=1">Pobierz .eml</a></td>'
                  : '<td colspan="2" class="mut">brak linku</td>') . '</tr>', $bounced)) . '</tbody></table></div></details>';
    }
    return $o;
}

// ---------- pojedyncze zaproszenie dla kina (dla M2 do ręcznej wysyłki z własnej skrzynki) ----------
function invite_codes(): array {
    static $k = null;
    if ($k !== null) { return $k; }
    $js = (string)@file_get_contents(__DIR__ . '/../assets/kina.js'); $k = [];
    $i = strpos($js, 'window.KINA_KODY = ');
    if ($i !== false) { $j = json_decode(rtrim(trim(substr($js, $i + 19)), ';'), true) ?: []; foreach ($j as $code => $cn) { $k[cinema_key($cn[0], $cn[1])] = $code; } }
    return $k;
}
function invite_mail_page(string $code): void {
    $key = array_search($code, invite_codes(), true);
    $tpl = (string)@file_get_contents(__DIR__ . '/zaproszenie.html');
    if ($key === false || $tpl === '') { http_response_code(404); exit('Nie ma takiego kina albo szablonu.'); }
    $name = '';
    foreach (kina() as $city => $list) { foreach ($list as $row) { if (cinema_key($city, $row[0]) === $key) { $name = $row[0]; } } }
    $link = SITE . '/?kino=' . $code;
    $html = str_replace(['{{ params.LINK }}', '{{ params.KINO }}'], [htmlspecialchars($link), htmlspecialchars($name)], $tpl);
    header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
    if (isset($_GET['eml'])) {
        $file = 'zaproszenie-' . preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: 'kino')) . '.eml';
        header('Content-Type: message/rfc822'); header('Content-Disposition: attachment; filename="' . trim($file, '-') . '"');
        echo "X-Unsent: 1\r\nTo: \r\nSubject: =?UTF-8?B?" . base64_encode('Konkurs GRAJ Z M2 FILMS: zgłoście swoje kino') . "?=\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html));
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo $html; exit;
}
/** one row per dead ADDRESS (hard bounce, block, or soft bounce never delivered), like Brevo counts them */
function bounced_rows(array $ev): array {
    $f = __DIR__ . '/kina-emaile.json';
    $mails = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $konta = store_read('konta'); $codes = invite_codes(); $out = [];
    foreach (kina() as $city => $list) {
        foreach ($list as $row) {
            $k = cinema_key($city, $row[0]); $em = $mails[$k] ?? [];
            foreach ($em as $m) {
                $e = $ev[mb_strtolower($m)] ?? [];
                $kind = !empty($e['hardBounces']) ? 'twarde (adres nie istnieje)' : (!empty($e['blocked']) ? 'zablokowany' : (!empty($e['softBounces']) && empty($e['delivered']) ? 'miękkie (np. pełna skrzynka, serwer odrzucił)' : ''));
                if ($kind === '') { continue; }
                $date = $e['hardBounces'] ?? $e['blocked'] ?? $e['softBounces'] ?? '';
                $a = $konta[$k] ?? null;
                $out[] = ['kino' => $row[0], 'miasto' => $city, 'grupa' => $row[1], 'email' => $m, 'rodzaj' => $kind, 'data' => $date ? date('d.m.Y H:i', strtotime($date)) : '',
                          'inne' => implode(', ', array_diff($em, [$m])), 'kod' => $codes[$k] ?? '', 'stan' => !$a ? 'brak zgłoszenia' : (!empty($a['aktywne']) ? 'potwierdzone' : 'czeka na link')];
            }
        }
    }
    return $out;
}
function bounced_csv(): void {
    $c = invite_events(); $rows = bounced_rows($c['zdarzenia'] ?? []);
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="odbite-adresy-' . date('Y-m-d') . '.csv"'); header('Cache-Control: no-store');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Kino', 'Miasto', 'Grupa', 'Odbity adres (z listy M2)', 'Rodzaj odbicia', 'Data', 'Inne adresy tego kina', 'Indywidualny link kina', 'Zgłoszenie'], ';');
    foreach ($rows as $r) { fputcsv($o, [$r['kino'], $r['miasto'], $r['grupa'], $r['email'], $r['rodzaj'], $r['data'], $r['inne'], $r['kod'] !== '' ? SITE . '/?kino=' . $r['kod'] : '', $r['stan']], ';'); }
    exit;
}

// ---------- indywidualne linki wszystkich kin z listy M2 (dla M2: do ręcznej korespondencji) ----------
function links_rows(): array {
    $f = __DIR__ . '/kina-emaile.json';
    $mails = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $konta = store_read('konta'); $codes = invite_codes(); $out = [];
    foreach (kina() as $city => $list) {
        foreach ($list as $row) {
            $k = cinema_key($city, $row[0]); $a = $konta[$k] ?? null;
            $out[] = ['kino' => $row[0], 'miasto' => $city, 'grupa' => $row[1], 'emaile' => implode(', ', $mails[$k] ?? []),
                      'link' => isset($codes[$k]) ? SITE . '/?kino=' . $codes[$k] : '', 'kod' => $codes[$k] ?? '',
                      'stan' => !$a ? 'brak zgłoszenia' : (!empty($a['aktywne']) ? 'potwierdzone' : 'czeka na link')];
        }
    }
    return $out;
}
function links_csv(): void {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="linki-do-kin-' . date('Y-m-d') . '.csv"'); header('Cache-Control: no-store');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Kino', 'Miasto', 'Grupa', 'Adresy z listy M2', 'Indywidualny link', 'Zgłoszenie'], ';');
    foreach (links_rows() as $r) { fputcsv($o, [$r['kino'], $r['miasto'], $r['grupa'], $r['emaile'], $r['link'], $r['stan']], ';'); }
    exit;
}
function links_html(string $self): string {
    $h = 'htmlspecialchars'; $rows = links_rows();
    $o = '<h2 style="margin:28px 0 6px">Linki do kin</h2><details class="box"><summary style="cursor:pointer;font-weight:700">Indywidualne linki wszystkich ' . count($rows) . ' kin z listy M2 (rozwiń)</summary>'
       . '<p class="mut" style="margin:8px 0 10px">Link otwiera stronę konkursu z wybranym kinem w formularzu zgłoszenia. Możecie go wysłać kinu z własnej skrzynki. „Podgląd maila” i „.eml” dają gotowe zaproszenie z tym linkiem.</p>'
       . '<div class="tools" style="margin-bottom:10px"><input id="lq" type="search" placeholder="Szukaj kina, miasta, adresu" aria-label="Szukaj kina" style="flex:1;min-width:220px">'
       . '<select id="ls" aria-label="Zgłoszenie"><option value="">Wszystkie</option><option value="brak zgłoszenia">Bez zgłoszenia</option><option value="czeka na link">Czeka na link</option><option value="potwierdzone">Potwierdzone</option></select>'
       . '<a class="btn pri" href="' . $h($self) . '?linki=1">Pobierz wszystkie linki do Excela (CSV)</a></div>'
       . '<div class="tw" style="max-height:520px;overflow:auto"><table><thead><tr><th>Kino</th><th>Grupa</th><th>Adresy z listy M2</th><th>Indywidualny link</th><th>Zgłoszenie</th><th>Mail</th></tr></thead><tbody id="lt">';
    foreach ($rows as $r) {
        $o .= '<tr data-s="' . $h($r['stan']) . '" data-q="' . $h(mb_strtolower($r['kino'] . ' ' . $r['miasto'] . ' ' . $r['emaile'])) . '"><td><b>' . $h($r['kino']) . '</b><br><span class="mut">' . $h($r['miasto']) . '</span></td><td>' . $h($r['grupa']) . '</td>'
            . '<td style="font-size:13px">' . $h($r['emaile']) . '</td>'
            . '<td><code style="font-size:12px">' . $h($r['link']) . '</code><br><button type="button" data-copy="' . $h($r['link']) . '">Kopiuj link</button></td>'
            . '<td>' . ($r['stan'] === 'potwierdzone' ? '<span class="tag ok">potwierdzone</span>' : ($r['stan'] === 'czeka na link' ? '<span class="tag wait">czeka na link</span>' : '<span class="mut">brak</span>')) . '</td>'
            . '<td style="white-space:nowrap">' . ($r['kod'] !== '' ? '<a class="btn" href="' . $h($self) . '?mail=' . $h($r['kod']) . '" target="_blank" rel="noopener">Podgląd maila</a> <a class="btn" href="' . $h($self) . '?mail=' . $h($r['kod']) . '&amp;eml=1">.eml</a>' : '') . '</td></tr>';
    }
    $o .= '</tbody></table></div></details>'
        . '<script>(function(){var q=document.getElementById("lq"),s=document.getElementById("ls"),rows=[].slice.call(document.querySelectorAll("#lt tr"));function go(){var t=q.value.trim().toLowerCase(),f=s.value;rows.forEach(function(r){r.hidden=!((!t||r.dataset.q.indexOf(t)>-1)&&(!f||r.dataset.s===f));});}q.addEventListener("input",go);s.addEventListener("change",go);'
        . 'document.getElementById("lt").addEventListener("click",function(e){var b=e.target.closest("[data-copy]");if(!b)return;navigator.clipboard.writeText(b.dataset.copy).then(function(){b.textContent="Skopiowano";setTimeout(function(){b.textContent="Kopiuj link";},1500);});});})();</script>';
    return $o;
}
