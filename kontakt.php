<?php
// Kontaktní formulář webdesignlab.cz -> Make webhook (Agent 1 Obchodník).
// Když webhook neodpoví, pošle poptávku e-mailem na info@webdesignlab.cz.
// Soubor neupravujte v TextEditu ani Wordu (rozbije uvozovky).

// Adresa webhooku je mimo repozitář: soubor wdl-config.php o složku výš než web (mimo public_html).
// Obsah souboru: <?php return ['webhook' => 'https://hook.eu1.make.com/...'];
$cfg = @include dirname(__DIR__) . '/wdl-config.php';
define('WEBHOOK', is_array($cfg) && !empty($cfg['webhook']) ? $cfg['webhook'] : '');
const EMAIL = 'info@webdesignlab.cz';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function odpoved($kod, $data) {
    http_response_code($kod);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    odpoved(405, ['ok' => false, 'chyba' => 'Použijte formulář na webu.']);
}

$vstup = json_decode(file_get_contents('php://input'), true);
if (!is_array($vstup)) {
    $vstup = $_POST;
}

// Honeypot proti robotům: skryté pole musí zůstat prázdné.
if (!empty($vstup['web2'])) {
    odpoved(200, ['ok' => true]);
}

$cisti = function ($k, $max) use ($vstup) {
    $v = isset($vstup[$k]) ? trim((string) $vstup[$k]) : '';
    $v = str_replace(["\r", "\0"], '', $v);
    return mb_substr($v, 0, $max);
};
$jmeno   = $cisti('jmeno', 120);
$email   = $cisti('email', 160);
$telefon = $cisti('telefon', 40);
$zprava  = $cisti('zprava', 5000);

if ($jmeno === '' || $zprava === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    odpoved(422, ['ok' => false, 'chyba' => 'Vyplňte prosím jméno, platný e-mail a zprávu.']);
}

// Jednoduchá ochrana proti zahlcení: max. 5 odeslání z jedné IP za 10 minut.
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'x';
$soub = sys_get_temp_dir() . '/wdl_form_' . md5($ip);
$casy = is_file($soub) ? array_filter(explode(',', (string) @file_get_contents($soub)), fn($t) => $t > time() - 600) : [];
if (count($casy) >= 5) {
    odpoved(429, ['ok' => false, 'chyba' => 'Příliš mnoho odeslání. Zkuste to prosím za pár minut.']);
}
$casy[] = time();
@file_put_contents($soub, implode(',', $casy));

$payload = [
    'zdroj'    => 'webdesignlab.cz – kontaktní formulář',
    'jmeno'    => $jmeno,
    'email'    => $email,
    'telefon'  => $telefon,
    'zprava'   => $zprava,
    'odeslano' => gmdate('c'),
];

$ok = false;
$json = json_encode($payload, JSON_UNESCAPED_UNICODE);
if (WEBHOOK === '') {
    $ok = false;
} elseif (function_exists('curl_init')) {
    $ch = curl_init(WEBHOOK);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
    ]);
    curl_exec($ch);
    $kod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = $kod >= 200 && $kod < 300;
} else {
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $json, 'timeout' => 8]]);
    $ok = @file_get_contents(WEBHOOK, false, $ctx) !== false;
}

if (!$ok) {
    $predmet = '=?UTF-8?B?' . base64_encode('Poptávka z webu (záloha): ' . $jmeno) . '?=';
    $telo = "Webhook Make neodpověděl (nebo chybí wdl-config.php), poptávka jde e-mailem.\n\nJméno: $jmeno\nE-mail: $email\nTelefon: $telefon\n\n$zprava\n";
    $hlav = "From: web@webdesignlab.cz\r\nReply-To: $email\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    $ok = @mail(EMAIL, $predmet, $telo, $hlav);
}

if ($ok) {
    odpoved(200, ['ok' => true]);
}
odpoved(502, ['ok' => false, 'chyba' => 'Odeslání se nepovedlo. Napište mi prosím na info@webdesignlab.cz.']);
