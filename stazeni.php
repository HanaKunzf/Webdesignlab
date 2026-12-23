<?php
// Stažení pluginů (WDL Rezervace, WDL Ke stažení): vlastní potvrzení e-mailu (double opt-in) v češtině.
//
// 1) Formulář na /demo/rezervace/ pošle akce=zadost -> sem přijde e-mail s podepsaným odkazem (platí 3 dny).
// 2) Odkaz vede na /demo/rezervace/potvrzeni/?t=..., stránka pošle akce=potvrdit.
// 3) Teprve po potvrzení se kontakt zapíše do MailerLite (formulář se skupinou „Plugin Rezervace – stažení“),
//    což spustí automatizaci s odkazem ke stažení.
//
// Žádné heslo ani klíč tu není. Tajný klíč pro podpis odkazů si skript vytvoří sám ve složce
// o úroveň výš než web (mimo public_html): ~/wdl-stazeni/. Tam je i záznam potvrzení (potvrzeni.csv).
// Zápis do MailerLite přes API: token v souboru ~/wdl-stazeni/mailerlite-token.txt (nebo 'mailerlite_token' v ~/wdl-config.php).
// Bez tokenu se zkouší vložený formulář, ten ale MailerLite chrání reCAPTCHA, takže ze serveru neprojde.
// Soubor neupravujte v TextEditu ani Wordu (rozbije uvozovky).

const OD_EMAIL   = 'info@webdesignlab.cz';
const OD_JMENO   = 'Hana Kunzfeldová – Webdesignlab';
const ML_FORM    = 'https://assets.mailerlite.com/jsonp/2308103/forms/207551854365640177/subscribe';
const ML_API     = 'https://connect.mailerlite.com/api/subscribers';
const ML_SKUPINA = '207551850464937719';
const PLATNOST   = 259200; // 3 dny
const STRANKA    = 'https://webdesignlab.cz/demo/rezervace/potvrzeni/';

// Produkty ke stažení. Bez parametru „produkt“ jde o Rezervace (původní chování).
// Skupinu pro Ke stažení lze zadat i v ~/wdl-config.php: 'skupina_ke_stazeni' => '...'.
// Dokud skupina chybí, formulář Ke stažení slušně odmítne.
const PRODUKTY = [
    'rezervace'  => ['nazev' => 'rezervační plugin WDL Rezervace', 'skupina' => ML_SKUPINA, 'stranka' => '/demo/rezervace/'],
    // Skupina „Plugin Ke stažení – stažení“ = 207643086645364716. Zapne se po vydání pluginu: sem místo '' (nebo 'skupina_ke_stazeni' v ~/wdl-config.php).
    'ke-stazeni' => ['nazev' => 'plugin WDL Ke stažení', 'skupina' => '', 'stranka' => '/demo/ke-stazeni/'],
];

function produkt($klic) {
    $klic = isset(PRODUKTY[$klic]) ? $klic : 'rezervace';
    $p = PRODUKTY[$klic];
    if ($p['skupina'] === '') {
        $cfg = @include dirname(__DIR__) . '/wdl-config.php';
        $k = 'skupina_' . str_replace('-', '_', $klic);
        $p['skupina'] = is_array($cfg) && !empty($cfg[$k]) ? (string) $cfg[$k] : '';
    }
    $p['klic'] = $klic;
    return $p;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

function odpoved($kod, $data) {
    http_response_code($kod);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    odpoved(405, ['ok' => false, 'chyba' => 'Použijte formulář na webu.']);
}

// Složka mimo web pro tajný klíč, limity a záznam potvrzení.
function slozka() {
    static $d = null;
    if ($d !== null) {
        return $d;
    }
    foreach ([dirname(__DIR__) . '/wdl-stazeni', sys_get_temp_dir() . '/wdl-stazeni'] as $k) {
        if ((is_dir($k) || @mkdir($k, 0700, true)) && is_writable($k)) {
            if (!is_file($k . '/.htaccess')) {
                @file_put_contents($k . '/.htaccess', "Require all denied\n");
            }
            return $d = $k;
        }
    }
    odpoved(500, ['ok' => false, 'chyba' => 'Na serveru se nepodařilo uložit data. Napište mi prosím na ' . OD_EMAIL . '.']);
}

function tajny_klic() {
    $cfg = @include dirname(__DIR__) . '/wdl-config.php';
    if (is_array($cfg) && !empty($cfg['stazeni_secret'])) {
        return (string) $cfg['stazeni_secret'];
    }
    $f = slozka() . '/klic.php';
    $k = is_file($f) ? @include $f : '';
    if (!is_string($k) || strlen($k) < 32) {
        $k = bin2hex(random_bytes(32));
        @file_put_contents($f, "<?php return '" . $k . "';\n", LOCK_EX);
        @chmod($f, 0600);
    }
    return $k;
}

function b64u($s)  { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function ub64u($s) { return base64_decode(strtr($s, '-_', '+/')); }

function podepis($data) {
    $p = b64u(json_encode($data, JSON_UNESCAPED_UNICODE));
    return $p . '.' . b64u(hash_hmac('sha256', $p, tajny_klic(), true));
}

function over($token) {
    $c = explode('.', (string) $token);
    if (count($c) !== 2) {
        return null;
    }
    $ocek = b64u(hash_hmac('sha256', $c[0], tajny_klic(), true));
    if (!hash_equals($ocek, $c[1])) {
        return null;
    }
    $d = json_decode((string) ub64u($c[0]), true);
    return is_array($d) ? $d : null;
}

// Limit: nejvýš $max záznamů klíče $klic za $okno sekund.
function limit($klic, $max, $okno) {
    $f = slozka() . '/limit_' . md5($klic);
    $t = is_file($f) ? array_filter(explode(',', (string) @file_get_contents($f)), fn($x) => (int) $x > time() - $okno) : [];
    if (count($t) >= $max) {
        return false;
    }
    $t[] = time();
    @file_put_contents($f, implode(',', $t), LOCK_EX);
    return true;
}

function http_post($url, $telo, $hlavicky) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $telo,
            CURLOPT_HTTPHEADER     => $hlavicky,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $out = curl_exec($ch);
        $kod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$kod, (string) $out];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $hlavicky), 'content' => $telo, 'timeout' => 10, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    $kod = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $kod = (int) $m[1];
    }
    return [$kod, (string) $out];
}

function zapis_mailerlite($email, $jmeno, $novinky, $potvrzeno, $ip, $skupina = ML_SKUPINA) {
    $cfg = @include dirname(__DIR__) . '/wdl-config.php';
    $token = is_array($cfg) && !empty($cfg['mailerlite_token']) ? (string) $cfg['mailerlite_token'] : '';
    if ($token === '') {
        // Nejjednodušší cesta: textový soubor ~/wdl-stazeni/mailerlite-token.txt jen s tokenem API.
        $f = slozka() . '/mailerlite-token.txt';
        $token = is_file($f) ? trim((string) @file_get_contents($f)) : '';
    }
    if ($token !== '') {
        $telo = json_encode([
            'email'        => $email,
            'fields'       => ['name' => $jmeno, 'novinky_k_pluginu' => $novinky ? 'ano' : '', 'potvrzeno' => $potvrzeno],
            'groups'       => [$skupina],
            'status'       => 'active',
            'opted_in_at'  => gmdate('Y-m-d H:i:s'),
            'optin_ip'     => $ip,
        ], JSON_UNESCAPED_UNICODE);
        [$kod] = http_post(ML_API, $telo, ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $token]);
        return $kod >= 200 && $kod < 300;
    }
    if ($skupina !== ML_SKUPINA) {
        return false; // vložený formulář patří jen ke skupině Rezervací
    }
    // Bez klíče: vložený formulář MailerLite (v jeho nastavení musí být double opt-in VYPNUTÝ, potvrzení dělá tento skript).
    $telo = http_build_query([
        'fields[email]'             => $email,
        'fields[name]'              => $jmeno,
        'fields[novinky_k_pluginu]' => $novinky ? 'ano' : '',
        'fields[potvrzeno]'         => $potvrzeno,
        'ml-submit'                 => '1',
        'anticsrf'                  => 'true',
    ]);
    [$kod, $out] = http_post(ML_FORM, $telo, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']);
    $j = json_decode($out, true);
    return $kod >= 200 && $kod < 300 && is_array($j) && !empty($j['success']);
}

function posli_mail($komu, $predmet, $html, $text) {
    $hranice = 'wdl' . bin2hex(random_bytes(8));
    $od = '=?UTF-8?B?' . base64_encode(OD_JMENO) . '?= <' . OD_EMAIL . '>';
    $hlav = "From: $od\r\nReply-To: " . OD_EMAIL . "\r\nMIME-Version: 1.0\r\n"
          . "Content-Type: multipart/alternative; boundary=\"$hranice\"\r\n";
    $telo = "--$hranice\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($text))
          . "--$hranice\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($html))
          . "--$hranice--\r\n";
    return @mail($komu, '=?UTF-8?B?' . base64_encode($predmet) . '?=', $telo, $hlav, '-f' . OD_EMAIL);
}

function potvrzovaci_email($odkaz, $nazev = 'rezervační plugin WDL Rezervace') {
    $o = htmlspecialchars($odkaz, ENT_QUOTES, 'UTF-8');
    $n = htmlspecialchars($nazev, ENT_QUOTES, 'UTF-8');
    $html = <<<HTML
<!DOCTYPE html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Potvrďte e-mail</title></head>
<body style="margin:0;padding:0;background:#f7f5f1;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f7f5f1;"><tr><td align="center" style="padding:32px 16px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:20px;">
<tr><td style="padding:32px 36px 8px;font-family:'Josefin Sans',Arial,sans-serif;color:#2b2826;">
<div style="font-size:22px;letter-spacing:.06em;line-height:1;">WE<span style="color:#4a9fa1;">B</span>DESIGN</div>
<div style="font-size:14px;letter-spacing:.35em;color:#4a9fa1;line-height:1.4;">LAB</div>
</td></tr>
<tr><td style="padding:20px 36px 8px;font-family:'Josefin Sans',Arial,sans-serif;color:#2b2826;font-size:26px;font-weight:700;line-height:1.2;">Potvrďte prosím e-mail</td></tr>
<tr><td style="padding:8px 36px 0;font-family:'Nunito Sans',Arial,sans-serif;color:#2b2826;font-size:16px;line-height:1.6;">
<p style="margin:0 0 14px;">Dobrý den,</p>
<p style="margin:0 0 22px;">děkuji za zájem o $n. Klikněte prosím na tlačítko níže. Tím potvrdíte e-mail a hned potom vám pošlu odkaz ke stažení.</p>
</td></tr>
<tr><td style="padding:0 36px 26px;" align="left">
<a href="$o" style="display:inline-block;background:#e2b23a;color:#2b2826;font-family:'Nunito Sans',Arial,sans-serif;font-weight:800;font-size:16px;text-decoration:none;padding:14px 26px;border-radius:24px;">Potvrdit a poslat plugin</a>
</td></tr>
<tr><td style="padding:0 36px 32px;font-family:'Nunito Sans',Arial,sans-serif;color:#6a6460;font-size:13px;line-height:1.6;">
<p style="margin:0 0 10px;">Odkaz platí 3 dny. Pokud tlačítko nefunguje, zkopírujte do prohlížeče tuto adresu:<br><a href="$o" style="color:#2f7476;word-break:break-all;">$o</a></p>
<p style="margin:0;">O plugin jste nežádali? Pak tento e-mail ignorujte, nic dalšího vám nepřijde.</p>
</td></tr>
</table>
<p style="margin:18px 0 0;font-family:'Nunito Sans',Arial,sans-serif;color:#6a6460;font-size:12px;">Hana Kunzfeldová · Webdesignlab · <a href="https://webdesignlab.cz" style="color:#2f7476;">webdesignlab.cz</a></p>
</td></tr></table>
</body></html>
HTML;
    $text = "Dobrý den,\n\nděkuji za zájem o $nazev. Kliknutím na odkaz níže potvrdíte e-mail a hned potom vám pošlu odkaz ke stažení:\n\n$odkaz\n\nOdkaz platí 3 dny. O plugin jste nežádali? Pak tento e-mail ignorujte, nic dalšího vám nepřijde.\n\nHana Kunzfeldová\nWebdesignlab · webdesignlab.cz\n";
    return [$html, $text];
}

$vstup = json_decode(file_get_contents('php://input'), true);
if (!is_array($vstup)) {
    $vstup = $_POST;
}
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'x';
$akce = isset($vstup['akce']) ? (string) $vstup['akce'] : '';

if ($akce === 'zadost') {
    // Honeypot a příliš rychlé odeslání (roboti): tváříme se, že je vše v pořádku.
    if (!empty($vstup['web2'])) {
        odpoved(200, ['ok' => true]);
    }
    $ms = isset($vstup['ms']) ? (int) $vstup['ms'] : -1; // jak dlouho byl formulář otevřený (ms)
    if ($ms >= 0 && $ms < 2500) {
        odpoved(200, ['ok' => true]);
    }
    $email   = mb_substr(trim(str_replace(["\r", "\n", "\0"], '', (string) ($vstup['email'] ?? ''))), 0, 160);
    $jmeno   = mb_substr(trim(str_replace(["\r", "\n", "\0"], '', (string) ($vstup['jmeno'] ?? ''))), 0, 80);
    $novinky = !empty($vstup['novinky']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        odpoved(422, ['ok' => false, 'chyba' => 'Zadejte prosím platný e-mail.']);
    }
    // Ochrana proti rozesílání cizím lidem: z jedné IP max. 3 za 10 minut a 10 za den, na jednu adresu max. 2 za den.
    if (!limit('ip10_' . $ip, 3, 600) || !limit('ipden_' . $ip, 10, 86400)) {
        odpoved(429, ['ok' => false, 'chyba' => 'Příliš mnoho pokusů. Zkuste to prosím později.']);
    }
    if (!limit('mail_' . strtolower($email), 2, 86400)) {
        // Neprozrazujeme, že adresa už žádala; jen se další e-mail nepošle.
        odpoved(200, ['ok' => true]);
    }
    $pr = produkt((string) ($vstup['produkt'] ?? ''));
    if ($pr['skupina'] === '') {
        odpoved(503, ['ok' => false, 'chyba' => 'Stahování spouštím během pár dní. Zatím mi prosím napište na ' . OD_EMAIL . '.']);
    }
    $token = podepis(['e' => $email, 'n' => $jmeno, 'w' => $novinky ? 1 : 0, 't' => time(), 'i' => $ip, 'p' => $pr['klic']]);
    [$html, $text] = potvrzovaci_email(STRANKA . '?t=' . rawurlencode($token), $pr['nazev']);
    if (!posli_mail($email, 'Potvrďte prosím e-mail a stáhněte si plugin', $html, $text)) {
        odpoved(502, ['ok' => false, 'chyba' => 'E-mail se nepodařilo odeslat. Napište mi prosím na ' . OD_EMAIL . '.']);
    }
    odpoved(200, ['ok' => true]);
}

if ($akce === 'potvrdit') {
    if (!limit('potvrdit_' . $ip, 20, 600)) {
        odpoved(429, ['ok' => false, 'stav' => 'chyba', 'chyba' => 'Příliš mnoho pokusů. Zkuste to prosím později.']);
    }
    $d = over($vstup['t'] ?? '');
    if (!$d || empty($d['e']) || !filter_var($d['e'], FILTER_VALIDATE_EMAIL)) {
        odpoved(400, ['ok' => false, 'stav' => 'neplatny']);
    }
    if ((int) ($d['t'] ?? 0) < time() - PLATNOST) {
        odpoved(410, ['ok' => false, 'stav' => 'vyprsel', 'stranka' => produkt((string) ($d['p'] ?? ''))['stranka']]);
    }
    $potvrzeno = gmdate('Y-m-d H:i:s') . ' UTC';
    $pr = produkt((string) ($d['p'] ?? ''));
    $ok = $pr['skupina'] !== '' && zapis_mailerlite($d['e'], (string) ($d['n'] ?? ''), !empty($d['w']), $potvrzeno, $ip, $pr['skupina']);

    // Záznam potvrzení (doklad souhlasu): kdy požádal, kdy potvrdil, z jaké IP, souhlas s novinkami, výsledek zápisu.
    $csv = slozka() . '/potvrzeni.csv';
    $novy = !is_file($csv);
    $fh = @fopen($csv, 'a');
    if ($fh) {
        if ($novy) {
            fputcsv($fh, ['zadost_utc', 'potvrzeno_utc', 'email', 'jmeno', 'novinky', 'ip_zadosti', 'ip_potvrzeni', 'mailerlite']);
        }
        fputcsv($fh, [gmdate('Y-m-d H:i:s', (int) $d['t']), $potvrzeno, $d['e'], $d['n'] ?? '', !empty($d['w']) ? 'ano' : 'ne', $d['i'] ?? '', $ip, $ok ? 'ok' : 'CHYBA', $pr['klic']]);
        fclose($fh);
    }

    if (!$ok) {
        // Záloha: dát vědět Hani, ať plugin pošle ručně.
        @mail(OD_EMAIL, '=?UTF-8?B?' . base64_encode('Stažení pluginu: zápis do MailerLite selhal') . '?=',
            "Potvrzený e-mail se nepodařilo zapsat do MailerLite, pošlete prosím odkaz ke stažení ručně (" . $pr['nazev'] . "):\n\n" . $d['e'] . "\nNovinky: " . (!empty($d['w']) ? 'ano' : 'ne') . "\n",
            "From: " . OD_EMAIL . "\r\nContent-Type: text/plain; charset=UTF-8\r\n");
    }
    odpoved(200, ['ok' => true, 'stav' => 'ok', 'stranka' => $pr['stranka']]);
}

odpoved(400, ['ok' => false, 'chyba' => 'Neznámá akce.']);
