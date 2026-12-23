<?php
// Dotazník pro klienty webdesignlab.cz. Otevře se jen přes osobní odkaz, který klientovi pošle Obchodník.
//
// Odkaz:  /dotaznik/?k=<obsah>.<podpis>
//   obsah  = base64("e-mail|platnost do (unix čas)|jméno")
//   podpis = HMAC-SHA256("dotaznik." + obsah), klíčem je kód webhooku Obchodníka z ~/wdl-config.php (zná ho jen web a Make)
// Bez platného odkazu se formulář vůbec nevykreslí, takže ho robot nemá jak najít ani odeslat.
//
// Odpovědi jdou do Make (adresa webhooku je níže zašifrovaná, repozitář je veřejný) a vždy i e-mailem na info@.
// Každý odkaz jde odeslat jen jednou. Soubor neupravujte v TextEditu ani Wordu (rozbije uvozovky).

const EMAIL = 'info@webdesignlab.cz';
// Z mail@ proto, že třídění e-mailů v Make tuhle adresu přeskakuje. Jinak by vyplněný dotazník zpracovalo jako novou poptávku.
const OD_EMAIL = 'mail@webdesignlab.cz';
// Adresa webhooku scénáře „Dotazník pro klienty → Brief“, AES-256-GCM, klíč z ~/wdl-config.php (viz webhook_dotazniku).
// Když se změní webhook Obchodníka nebo tohoto scénáře, je potřeba hodnotu zašifrovat znovu.
const WEBHOOK_SIFRA = 'v0Tjh+HhiHCAi/rfatLqUy7dh89gcHab3A7yqZ2rn/msvI1xhJqwSH4Sj+qqSCxkJEbkS4zjo3S1jKjZiFz+dzQmhVCrjXX3uMlOrDshzu8HINYmw4Y=';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* ---------- Otázky (jediné místo, kde se mění znění) ---------- */
// cast: vse = vidí každý, web / app = jen podle první otázky. typ: volba, vic (více možností), text, radek.
$OTAZKY = [
    'typ' => ['krok' => 0, 'cast' => 'vse', 'typ' => 'volba', 'povinne' => 1, 'q' => 'Co potřebujete?',
        'volby' => ['web' => 'Web', 'app' => 'Aplikaci nebo nástroj', 'oboje' => 'Web i nástroj'],
        'pozn' => 'Nástroj je třeba kalkulačka, rezervace, evidence nebo automatizace.'],
    'firma' => ['krok' => 0, 'cast' => 'vse', 'typ' => 'radek', 'q' => 'Název firmy nebo projektu'],
    'co' => ['krok' => 0, 'cast' => 'vse', 'typ' => 'text', 'povinne' => 1, 'q' => 'Čím se zabýváte a co nabízíte?',
        'pozn' => 'Stačí pár vět, klidně v bodech. Napište i hlavní služby nebo produkty.'],
    'zakaznik' => ['krok' => 0, 'cast' => 'vse', 'typ' => 'text', 'povinne' => 1, 'q' => 'Kdo jsou vaši zákazníci?',
        'pozn' => 'Například rodiny s dětmi z Berouna nebo stavební firmy z celé republiky.'],

    'stav' => ['krok' => 1, 'cast' => 'web', 'typ' => 'volba', 'povinne' => 1, 'q' => 'Máte už nějaký web?',
        'volby' => ['ne' => 'Ne, chci první', 'novy' => 'Ano, chci ho nahradit novým', 'uprava' => 'Ano, chci ho jen upravit']],
    'adresa' => ['krok' => 1, 'cast' => 'web', 'typ' => 'radek', 'q' => 'Adresa současného webu', 'jen_kdyz' => ['stav', ['novy', 'uprava']]],
    'cil' => ['krok' => 1, 'cast' => 'web', 'typ' => 'volba', 'povinne' => 1, 'q' => 'Co má web hlavně přinést?',
        'volby' => ['Poptávky' => 'Poptávky', 'Rezervace' => 'Rezervace', 'Prodej' => 'Prodej', 'Informace / důvěra' => 'Informace a důvěru']],
    'stranky' => ['krok' => 1, 'cast' => 'web', 'typ' => 'vic', 'q' => 'Co na webu určitě chcete?',
        'volby' => ['sluzby' => 'Služby', 'cenik' => 'Ceník', 'omne' => 'O mně / o nás', 'ukazky' => 'Ukázky práce', 'reference' => 'Reference', 'formular' => 'Poptávkový formulář', 'rezervace' => 'Rezervace termínu', 'kalkulacka' => 'Kalkulačka ceny', 'blog' => 'Blog / aktuality', 'jazyky' => 'Další jazyk', 'nevim' => 'Nevím, poraďte']],
    'hotovo' => ['krok' => 1, 'cast' => 'web', 'typ' => 'vic', 'q' => 'Co už máte hotové?',
        'volby' => ['logo' => 'Logo', 'fotky' => 'Fotky', 'texty' => 'Texty', 'domena' => 'Doménu', 'hosting' => 'Hosting'],
        'pozn' => 'Nemáte nic? Nevadí, nechte prázdné.'],
    'ton' => ['krok' => 1, 'cast' => 'web', 'typ' => 'volba', 'q' => 'Jak má web působit?',
        'volby' => ['Přátelský' => 'Přátelsky', 'Profesionální' => 'Profesionálně', 'Hravý' => 'Hravě', 'Prémiový' => 'Luxusně']],
    'inspirace' => ['krok' => 1, 'cast' => 'web', 'typ' => 'text', 'q' => 'Které weby se vám líbí a co na nich?',
        'pozn' => 'Může to být i web konkurence.'],

    'problem' => ['krok' => 1, 'cast' => 'app', 'typ' => 'text', 'povinne' => 1, 'q' => 'Co vám má nástroj usnadnit?',
        'pozn' => 'Popište, co vás dnes zdržuje nebo kde vznikají chyby.'],
    'uzivatele' => ['krok' => 1, 'cast' => 'app', 'typ' => 'text', 'povinne' => 1, 'q' => 'Kdo ho bude používat a jak často?',
        'pozn' => 'Například já a dva kolegové každý den nebo zákazníci na webu.'],
    'ted' => ['krok' => 1, 'cast' => 'app', 'typ' => 'vic', 'q' => 'Jak to řešíte teď?',
        'volby' => ['excel' => 'Excel nebo tabulka', 'papir' => 'Papír', 'email' => 'E-mail a telefon', 'aplikace' => 'Jiná aplikace', 'nijak' => 'Zatím nijak']],
    'propojeni' => ['krok' => 1, 'cast' => 'app', 'typ' => 'radek', 'q' => 'S čím se má propojit?',
        'pozn' => 'Například Google Kalendář, fakturace, e-mail, web.'],

    'termin' => ['krok' => 2, 'cast' => 'vse', 'typ' => 'volba', 'povinne' => 1, 'q' => 'Kdy to potřebujete?',
        'volby' => ['mesic' => 'Do měsíce', '3mesice' => 'Do tří měsíců', 'pozdeji' => 'Později', 'nespecha' => 'Nespěchá to']],
    'rozpocet' => ['krok' => 2, 'cast' => 'vse', 'typ' => 'volba', 'povinne' => 1, 'q' => 'S jakým rozpočtem počítáte?',
        'volby' => ['15' => 'Do 15 000 Kč', '30' => '15 000 až 30 000 Kč', '50' => '30 000 až 50 000 Kč', '50+' => 'Nad 50 000 Kč', 'nevim' => 'Nevím, poraďte'],
        'pozn' => 'Stačí odhad. Pomůže mi navrhnout řešení ve správném rozsahu.'],
    'rozhoduje' => ['krok' => 2, 'cast' => 'vse', 'typ' => 'volba', 'povinne' => 1, 'q' => 'Kdo bude o zakázce rozhodovat?',
        'volby' => ['ja' => 'Já', 'spolu' => 'Já s někým dalším', 'jiny' => 'Někdo jiný']],
    'podklady' => ['krok' => 2, 'cast' => 'vse', 'typ' => 'radek', 'q' => 'Odkaz na podklady',
        'pozn' => 'Logo, fotky nebo texty třeba na Google Disku nebo v Úschovně. Můžete je poslat i později.'],
    'dalsi' => ['krok' => 2, 'cast' => 'vse', 'typ' => 'text', 'q' => 'Chcete ještě něco doplnit?'],
];
$KROKY = ['O vás', 'Co má vzniknout', 'Termín a rozpočet'];

/* ---------- Odkaz a úložiště ---------- */
$domu = dirname(__DIR__, 2);

function klic($domu) {
    $c = @include $domu . '/wdl-config.php';
    if (!is_array($c) || empty($c['webhook'])) {
        return '';
    }
    return basename((string) parse_url(trim($c['webhook']), PHP_URL_PATH));
}

// Vrátí [stav, údaje]: ok / neplatny / vyprsel.
function over_odkaz($k, $klic) {
    $c = explode('.', $k);
    if (strlen($klic) < 16 || strlen($k) > 1500 || count($c) !== 2) {
        return ['neplatny', null];
    }
    // Mezera místo + vznikne, když poštovní program odkaz přepíše.
    $obsah = str_replace(' ', '+', $c[0]);
    if (!hash_equals(hash_hmac('sha256', 'dotaznik.' . $obsah, $klic), strtolower($c[1]))) {
        return ['neplatny', null];
    }
    $d = explode('|', (string) base64_decode($obsah), 3);
    if (count($d) !== 3 || !filter_var($d[0], FILTER_VALIDATE_EMAIL)) {
        return ['neplatny', null];
    }
    if ((int) $d[1] < time()) {
        return ['vyprsel', null];
    }
    return ['ok', ['email' => $d[0], 'jmeno' => mb_substr(trim(preg_replace('/\s+/u', ' ', $d[2])), 0, 120)]];
}

function slozka($domu) {
    foreach ([$domu . '/wdl-dotaznik', sys_get_temp_dir() . '/wdl-dotaznik'] as $s) {
        if ((is_dir($s) || @mkdir($s, 0700, true)) && is_writable($s)) {
            return $s;
        }
    }
    return '';
}

function webhook_dotazniku($klic) {
    if (!function_exists('openssl_decrypt')) {
        return ''; // odpovědi pak přijdou aspoň e-mailem
    }
    $b = base64_decode(WEBHOOK_SIFRA);
    return (string) openssl_decrypt(substr($b, 28), 'aes-256-gcm', hash('sha256', 'dotaznik-webhook.' . $klic, true), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
}

function posli_mail($komu, $predmet, $telo, $odpoved) {
    return @mail($komu, '=?UTF-8?B?' . base64_encode($predmet) . '?=', chunk_split(base64_encode($telo)),
        'From: ' . OD_EMAIL . "\r\nReply-To: " . $odpoved . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64");
}

function posli_webhook($url, $data) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        curl_exec($ch);
        $kod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $kod >= 200 && $kod < 300;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => $json, 'timeout' => 10, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    return $out !== false && isset($http_response_header[0]) && preg_match('/\s2\d\d\b/', $http_response_header[0]) === 1;
}

/* ---------- Odpovědi ---------- */
function plati($o, $v) {
    $t = $v['typ'] ?? '';
    if ($o['cast'] !== 'vse' && $t !== $o['cast'] && $t !== 'oboje') {
        return false;
    }
    return empty($o['jen_kdyz']) || in_array($v[$o['jen_kdyz'][0]] ?? '', $o['jen_kdyz'][1], true);
}

// Vrátí [hodnoty, chyby]. Projdou jen známé volby, texty mají limit (pole v Notionu unese 2000 znaků).
function nacti($otazky, $post) {
    $v = [];
    $chyby = [];
    foreach ($otazky as $id => $o) {
        $x = $post[$id] ?? '';
        if ($o['typ'] === 'vic') {
            $v[$id] = array_values(array_filter(array_map('strval', array_filter((array) $x, 'is_scalar')), fn($i) => isset($o['volby'][$i])));
            continue;
        }
        $x = is_string($x) ? trim(str_replace(["\r", "\0"], '', $x)) : '';
        if ($o['typ'] === 'volba') {
            $v[$id] = isset($o['volby'][$x]) ? $x : '';
        } else {
            $v[$id] = mb_substr($o['typ'] === 'radek' ? str_replace("\n", ' ', $x) : $x, 0, $o['typ'] === 'radek' ? 300 : 1800);
        }
    }
    foreach ($otazky as $id => $o) {
        if (!plati($o, $v)) {
            $v[$id] = $o['typ'] === 'vic' ? [] : '';
        } elseif (!empty($o['povinne']) && $v[$id] === '') {
            $chyby[$id] = $o['typ'] === 'volba' ? 'Vyberte prosím jednu možnost.' : 'Tohle prosím vyplňte.';
        }
    }
    return [$v, $chyby];
}

function odpoved_textem($o, $x) {
    if ($o['typ'] === 'vic') {
        return implode(', ', array_map(fn($i) => $o['volby'][$i], $x));
    }
    return $o['typ'] === 'volba' ? ($o['volby'][$x] ?? '') : $x;
}

// Data pro Make: hotové vlastnosti a obsah stránky briefu ve formátu Notion API.
function data_pro_make($otazky, $v, $klient) {
    $txt = fn($s) => ['rich_text' => [['text' => ['content' => $s]]]];
    $jmeno = $v['firma'] !== '' ? $v['firma'] : ($klient['jmeno'] !== '' ? $klient['jmeno'] : $klient['email']);
    $p = [
        'Brief' => ['title' => [['text' => ['content' => $jmeno . ' – ' . ['web' => 'Web', 'app' => 'Aplikace nebo nástroj', 'oboje' => 'Web i nástroj'][$v['typ']]]]]],
        'Stav' => ['status' => ['name' => 'Vyplněno']],
        'Vyplněno dne' => ['date' => ['start' => (new DateTime('now', new DateTimeZone('Europe/Prague')))->format('Y-m-d')]],
        'Co firma dělá' => $txt($v['co']),
        'Cílový zákazník' => $txt($v['zakaznik']),
    ];
    if ($v['cil'] !== '') {
        $p['Cíl webu'] = ['select' => ['name' => $v['cil']]];
        $mam = count(array_intersect(['logo', 'fotky'], $v['hotovo']));
        $p['Fotky a logo'] = ['select' => ['name' => ['Nemá', 'Částečně', 'Má vše'][$mam]]];
    }
    if ($v['ton'] !== '') {
        $p['Tón komunikace'] = ['select' => ['name' => $v['ton']]];
    }
    if ($v['inspirace'] !== '') {
        $p['Konkurence / inspirace'] = $txt($v['inspirace']);
    }
    if (preg_match('~^https?://\S+$~i', $v['podklady'])) {
        $p['Podklady'] = ['url' => $v['podklady']];
    }
    $bloky = [];
    $text = '';
    foreach ($otazky as $id => $o) {
        $a = odpoved_textem($o, $v[$id]);
        if ($a === '') {
            continue;
        }
        $bloky[] = ['type' => 'heading_3', 'heading_3' => $txt($o['q'])];
        $bloky[] = ['type' => 'paragraph', 'paragraph' => $txt($a)];
        $text .= $o['q'] . "\n" . $a . "\n\n";
    }
    $j = fn($x) => json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return [[
        'email' => $klient['email'],
        'jmeno' => $klient['jmeno'],
        'nazev' => $jmeno,
        // Bez vnějších závorek, aby Make mohl přidat relaci Klient.
        'notion_vlastnosti' => substr($j($p), 1, -1),
        'notion_obsah' => $j($bloky),
    ], $text];
}

/* ---------- Běh ---------- */
$k = $_GET['k'] ?? '';
$k = is_string($k) ? $k : '';
[$stav, $klient] = over_odkaz($k, klic($domu));
$v = [];
$chyby = [];
$hlaska = '';
$kopie = false;
$text = '';
$sl = $stav === 'ok' ? slozka($domu) : '';
$znacka = $sl !== '' ? $sl . '/odeslano_' . hash('sha256', $k) : '';

if ($stav === 'ok' && $znacka !== '' && is_file($znacka)) {
    $stav = 'hotovo';
} elseif ($stav === 'ok' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    [$v, $chyby] = nacti($OTAZKY, $_POST);
    $rychle = time() - (int) ($_POST['cas'] ?? 0) < 5;
    if (!empty($_POST['web2'])) {
        $stav = 'dekuji'; // skryté pole vyplní jen robot: nic se neodešle
    } elseif ($chyby) {
        $hlaska = 'Ještě chybí pár odpovědí. Najdete je označené níže.';
    } elseif ($rychle) {
        $hlaska = 'Odeslání proběhlo příliš rychle. Zkontrolujte prosím odpovědi a odešlete je znovu.';
    } elseif ($znacka !== '' && !($zamek = @fopen($znacka, 'x'))) {
        $stav = 'hotovo'; // druhé kliknutí ve stejnou chvíli
    } else {
        [$data, $text] = data_pro_make($OTAZKY, $v, $klient);
        $url = webhook_dotazniku(klic($domu));
        $vNotionu = strpos($url, 'https://hook.') === 0 && posli_webhook($url, $data);
        $telo = 'Klient: ' . $klient['jmeno'] . ' <' . $klient['email'] . ">\n"
            . ($vNotionu ? "Odpovědi jsou předané do Notionu (Briefy, stav Vyplněno).\n" : "POZOR: do Notionu se odpovědi nepředaly, založte brief ručně.\n")
            . "\n" . $text;
        $mail = posli_mail(EMAIL, 'Vyplněný dotazník: ' . mb_substr($data['nazev'], 0, 60), $telo, $klient['email']);
        if ($vNotionu || $mail) {
            $stav = 'dekuji';
            // Adresa je z podepsaného odkazu, takže kopii nejde nechat poslat někomu cizímu.
            $kopie = posli_mail($klient['email'], 'Kopie vašich odpovědí z dotazníku',
                "Dobrý den,\n\nděkuji za vyplnění dotazníku. Odpovědi si projdu a do 2 pracovních dnů se vám ozvu. Tady máte jejich kopii.\n\n"
                . "Chcete něco doplnit nebo změnit? Stačí odpovědět na tento e-mail.\n\nHana Kunzfeldová\nWebdesignlab.cz\n+420 774 635 599\n\n"
                . "----------\n\n" . $text, EMAIL);
        } else {
            if ($znacka !== '') {
                @unlink($znacka);
            }
            $hlaska = 'Odeslání se nepovedlo. Zkuste to prosím za chvíli znovu, odpovědi zůstaly vyplněné. Nebo mi napište na ' . EMAIL . '.';
        }
    }
}
if ($stav === 'neplatny') { http_response_code(404); }
if ($stav === 'vyprsel') { http_response_code(410); }

function pole($id, $o, $v, $chyby) {
    $x = $v[$id] ?? ($o['typ'] === 'vic' ? [] : '');
    $pov = !empty($o['povinne']);
    $attr = ' data-cast="' . h($o['cast']) . '"' . (empty($o['jen_kdyz']) ? '' : ' data-pole="' . h($o['jen_kdyz'][0]) . '" data-hodnoty="' . h(implode(',', $o['jen_kdyz'][1])) . '"');
    $popis = '<span class="q">' . h($o['q']) . ($pov ? '' : ' <small>nepovinné</small>') . '</span>';
    $pozn = empty($o['pozn']) ? '' : '<span class="pozn" id="p-' . h($id) . '">' . h($o['pozn']) . '</span>';
    $chyba = '<span class="chyba" id="e-' . h($id) . '">' . h($chyby[$id] ?? '') . '</span>';
    $aria = ' aria-describedby="' . (empty($o['pozn']) ? '' : 'p-' . h($id) . ' ') . 'e-' . h($id) . '"' . (isset($chyby[$id]) ? ' aria-invalid="true"' : '');
    $cls = 'ot' . (isset($chyby[$id]) ? ' spatne' : '');
    if ($o['typ'] === 'volba' || $o['typ'] === 'vic') {
        $vic = $o['typ'] === 'vic';
        echo '<fieldset class="' . $cls . '"' . $attr . $aria . '><legend>' . $popis . '</legend>' . $pozn . '<div class="chips">';
        foreach ($o['volby'] as $hod => $txt) {
            $je = $vic ? in_array((string) $hod, $x, true) : (string) $hod === (string) $x;
            echo '<label><input type="' . ($vic ? 'checkbox' : 'radio') . '" name="' . h($id) . ($vic ? '[]' : '') . '" value="' . h($hod) . '"' . ($je ? ' checked' : '') . ($pov ? ' data-pov' : '') . '>' . h($txt) . '</label>';
        }
        echo '</div>' . $chyba . '</fieldset>';
        return;
    }
    echo '<div class="' . $cls . '"' . $attr . '><label for="f-' . h($id) . '">' . $popis . '</label>' . $pozn;
    if ($o['typ'] === 'text') {
        echo '<textarea id="f-' . h($id) . '" name="' . h($id) . '" maxlength="1800" rows="3"' . ($pov ? ' data-pov' : '') . $aria . '>' . h($x) . '</textarea>';
    } else {
        echo '<input type="text" id="f-' . h($id) . '" name="' . h($id) . '" maxlength="300" value="' . h($x) . '"' . $aria . '>';
    }
    echo $chyba . '</div>';
}
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $text !== '' && $stav === 'dekuji' ? 'Odpovědi z dotazníku – ' . h($data['nazev']) : 'Dotazník | Webdesignlab.cz' ?></title>
<link rel="icon" href="/img/favicon-32.png" sizes="32x32">
<link rel="apple-touch-icon" href="/img/apple-touch-icon.png">
<meta name="theme-color" content="#2f7476">
<link rel="stylesheet" href="/fonts/fonts.css">
<style>
:root{color-scheme:light dark;--bg:light-dark(#f7f5f1,#161a1b);--ink:light-dark(#2b2826,#eef1f0);--mute:light-dark(#5c5753,#b4bcbb);--teal:#2f7476;--teal2:light-dark(#2f7476,#5fb3b5);--mus:#e2b23a;--line:light-dark(#8d8781,#66716f);--soft:light-dark(#e2e0da,#2c3435);--glass:light-dark(#ffffffc4,#1e2425c4);--field:light-dark(#fff,#161a1b);--err:light-dark(#a3301c,#ff9d8a)}
*{box-sizing:border-box;min-width:0}
[hidden]{display:none!important}
body{margin:0;min-height:100vh;display:flex;flex-direction:column;background:var(--bg);color:var(--ink);font:17px/1.6 "Nunito Sans",system-ui,sans-serif;overflow-x:clip}
h1,h2{font-family:"Josefin Sans","Nunito Sans",sans-serif;line-height:1.1;margin:0 0 .4em;font-weight:700}
h1{font-size:clamp(32px,5vw,50px)}h2{font-size:28px}h2:focus{outline:0}p{margin:0 0 1em}a{color:var(--teal2)}
.wrap{width:min(780px,100% - 32px);margin:0 auto}
#prog{position:fixed;top:0;left:0;height:4px;width:0;background:var(--mus);z-index:9;transition:width .5s}
header{position:sticky;top:0;z-index:5;background:color-mix(in srgb,var(--bg) 72%,transparent);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);border-bottom:1px solid var(--soft)}
header .wrap{display:flex;align-items:center;min-height:68px}
.logo{font-family:"Josefin Sans",sans-serif;color:inherit;text-decoration:none;line-height:1;display:flex;flex-direction:column;gap:2px}
.logo b{font-weight:400;font-size:22px;letter-spacing:.06em}.logo b i{font-style:normal;color:var(--teal2)}
.logo span{display:flex;align-items:center;gap:6px;color:var(--teal2);font-size:15px;letter-spacing:.35em}
.dots{display:inline-flex;gap:4px;margin-left:auto}.dots i{width:7px;height:7px;border-radius:50%;background:var(--mus)}.dots i+i{background:var(--ink)}.dots i+i+i{background:var(--teal2)}
main{flex:1;position:relative;isolation:isolate;overflow:clip;padding:clamp(32px,6vw,72px) 0}
.blob{position:absolute;border-radius:50%;filter:blur(70px);z-index:-1;pointer-events:none;will-change:transform}
.m1{width:460px;height:460px;background:#4a9fa1;opacity:.4;top:-120px;right:-140px}
.m2{width:360px;height:360px;background:#e2b23a;opacity:.28;top:560px;left:-180px}
.card{background:var(--glass);border:1px solid var(--soft);border-radius:26px;padding:clamp(20px,4vw,40px);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:0 24px 50px -34px #0006}
.kroky{list-style:none;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:26px 0 18px;padding:0;font-size:15px;font-weight:700;color:var(--mute)}
.kroky li{border-top:4px solid var(--soft);padding-top:8px;transition:border-color .3s,color .3s}
.kroky li.on{border-color:var(--teal2);color:var(--ink)}
.krok+.krok{margin-top:36px}.js .krok+.krok{margin-top:0}
.js .krok:not([hidden]){animation:in .5s cubic-bezier(.2,.8,.2,1)}
@keyframes in{from{opacity:0;transform:translateY(18px)}to{opacity:1;transform:none}}
.ot{border:0;margin:0 0 28px;padding:0}.ot legend{padding:0}
.q{font-weight:800;font-size:18px}.q small{font-weight:600;font-size:14px;color:var(--mute);margin-left:4px}
.pozn{display:block;color:var(--mute);font-size:15px;margin:2px 0 0}
.chyba{display:block;color:var(--err);font-weight:700;font-size:15px}.chyba:not(:empty){margin-top:6px}
input[type=text],textarea{width:100%;margin-top:8px;font:inherit;font-size:16px;padding:12px 14px;min-height:48px;border-radius:12px;border:1px solid var(--line);background:var(--field);color:var(--ink);transition:border-color .2s,box-shadow .2s}
textarea{resize:vertical;min-height:104px}
input[type=text]:hover,textarea:hover{border-color:var(--teal2)}
.spatne input[type=text],.spatne textarea,.spatne .chips label{border-color:var(--err)}
.chips{display:flex;flex-wrap:wrap;gap:10px;margin-top:10px}
.chips label{display:inline-flex;align-items:center;gap:8px;min-height:46px;padding:6px 16px;border-radius:999px;border:1px solid var(--line);background:var(--field);font-weight:700;font-size:16px;cursor:pointer;transition:transform .2s,background .2s,border-color .2s,box-shadow .2s}
.chips label:hover{transform:translateY(-2px);border-color:var(--teal2);box-shadow:0 8px 18px -10px #0007}
.chips label:has(input:checked){background:var(--teal);border-color:var(--teal);color:#fff}
.chips input{width:18px;height:18px;margin:0;accent-color:var(--mus);flex:none}
.chips label:has(input:focus-visible),input[type=text]:focus-visible,textarea:focus-visible,a:focus-visible,.btn:focus-visible{outline:3px solid var(--mus);outline-offset:2px}
.nav{display:flex;flex-wrap:wrap;gap:12px;align-items:center}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:50px;padding:0 26px;border-radius:999px;border:2px solid transparent;font:inherit;font-weight:800;cursor:pointer;text-decoration:none;transition:transform .2s,box-shadow .2s}
.btn:hover{transform:translateY(-2px);box-shadow:0 10px 22px -8px #0006}.btn:disabled{opacity:.6;cursor:wait;transform:none}
.b1{background:var(--mus);color:#2b2826}.b2{background:transparent;border-color:var(--line);color:inherit}
.hl{border-left:4px solid var(--err);padding:10px 14px;background:var(--field);border-radius:0 10px 10px 0;font-weight:700}
.mute{color:var(--mute);font-size:15px}
.past{position:absolute;left:-9999px}
.ico{width:60px;height:60px;border-radius:50%;display:grid;place-items:center;font-size:28px;font-weight:800;background:var(--mus);color:#2b2826;margin-bottom:18px}
footer{padding:24px 0;border-top:1px solid var(--soft);color:var(--mute);font-size:15px}
.kopie{margin-top:24px}.kopie dl{margin:0}.kopie dl div{padding:12px 0;border-top:1px solid var(--soft)}.kopie dt{font-weight:800}.kopie dd{margin:2px 0 0;overflow-wrap:anywhere}
.tisk{width:100%;border-collapse:collapse}.tisk td{padding:0}.jen-tisk{display:none}
/* PDF: vlastní okraje (@page 0 skryje i záhlaví prohlížeče), hlavička a patička na každé straně */
@page{size:A4;margin:0}
@media print{
:root{color-scheme:light}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{display:block;background:#f7f5f1;font-size:10.5pt;line-height:1.5}
body>header,body>footer,.blob,#prog,.card:not(.kopie){display:none}
main{padding:0;overflow:visible;isolation:auto}.wrap{width:100%}
.kopie{margin:0;padding:0;border:0;border-radius:0;background:none;box-shadow:none;backdrop-filter:none;-webkit-backdrop-filter:none}
div.jen-tisk{display:block}thead.jen-tisk{display:table-header-group}tfoot.jen-tisk{display:table-footer-group}
.tisk{position:relative;z-index:1}.tisk>tbody>tr>td{padding:0 18mm}
.t-pozadi{position:fixed;inset:0;background:radial-gradient(circle at 100% 0,#4a9fa159,#4a9fa100 85mm),radial-gradient(circle at 0 78%,#e2b23a3d,#e2b23a00 70mm),#f7f5f1}
.t-hlava{display:flex;justify-content:space-between;align-items:center;padding:11mm 18mm 6mm}.t-hlava .logo b{font-size:20pt}.t-hlava .logo span{font-size:13pt}
.t-misto{height:25mm}
.t-pata{position:fixed;z-index:2;left:18mm;right:18mm;bottom:9mm;padding-top:3.5mm;border-top:3px solid var(--teal);display:flex!important;justify-content:space-between;gap:8mm;font-size:9pt;line-height:1.45}
.t-pata b{font-size:10pt}.t-pata div+div{text-align:right}.t-pata a{color:var(--teal);text-decoration:none;font-weight:700}
.kopie h2{font-size:25pt;margin-bottom:.15em}.kopie .mute{font-size:10.5pt;margin-bottom:4mm}
.kopie dl div{break-inside:avoid;margin-bottom:1.7mm;padding:2mm 5mm;background:#ffffffd9;border:1px solid var(--soft);border-left:3px solid var(--mus);border-radius:3.5mm}
.kopie dt{color:var(--teal)}
}
@media(max-width:520px){.kroky{font-size:13px}.nav .btn{flex:1 1 auto}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}.btn:hover,.chips label:hover{transform:none}}
</style>
</head>
<body>
<div id="prog"></div>
<header><div class="wrap"><a class="logo" href="/" aria-label="Webdesign Lab"><b>WE<i>B</i>DESIGN</b><span>LAB <em class="dots" aria-hidden="true"><i></i><i></i><i></i></em></span></a></div></header>
<main>
<div class="blob m1" data-s=".25"></div><div class="blob m2" data-s="-.15"></div>
<div class="wrap">
<?php if ($stav === 'ok'): ?>
<h1>Pojďme zjistit, co přesně potřebujete</h1>
<p>Zabere to asi 5 minut a většinu jen naklikáte. Díky odpovědím půjdeme při hovoru rovnou k věci.</p>
<ol class="kroky" hidden><?php foreach ($KROKY as $n): ?><li><?= h($n) ?></li><?php endforeach ?></ol>
<form class="card" id="f" method="post" action="?k=<?= h(rawurlencode($k)) ?>" novalidate>
<?php if ($hlaska !== ''): ?><p class="hl" role="alert"><?= h($hlaska) ?></p><?php endif ?>
<div class="past" aria-hidden="true"><label>Nevyplňujte<input name="web2" tabindex="-1" autocomplete="off"></label></div>
<input type="hidden" name="cas" value="<?= time() ?>">
<?php foreach ($KROKY as $i => $n): ?>
<section class="krok"><h2 tabindex="-1"><?= h($n) ?></h2>
<?php foreach ($OTAZKY as $id => $o) { if ($o['krok'] === $i) { pole($id, $o, $v, $chyby); echo "\n"; } } ?>
</section>
<?php endforeach ?>
<p class="mute">Po odeslání vám přijde kopie odpovědí na e-mail. Odpovědi použiji jen k přípravě nabídky. Zpracovat mi je pomáhají Make, Notion a AI Claude, podrobnosti jsou v <a href="/ochrana-osobnich-udaju/" target="_blank" rel="noopener">zásadách ochrany osobních údajů</a>.</p>
<div class="nav"><button class="btn b2" type="button" id="zpet" hidden>Zpět</button><button class="btn b1" type="button" id="dal" hidden>Pokračovat</button><button class="btn b1" type="submit" id="odeslat">Odeslat odpovědi</button></div>
</form>
<?php else:
$txt = [
    'dekuji' => ['✓', 'Děkuji, mám to', 'Odpovědi dorazily. Projdu je a do 2 pracovních dnů se vám ozvu.'],
    'hotovo' => ['✓', 'Dotazník už je odeslaný', 'Odpovědi mám u sebe. Chcete něco doplnit nebo změnit? Stačí odpovědět na můj e-mail.'],
    'vyprsel' => ['!', 'Odkaz už neplatí', 'Napište mi a pošlu vám nový.'],
    'neplatny' => ['!', 'Dotazník se otevírá jen přes osobní odkaz', 'Posílám ho e-mailem po poptávce. Pokud ho máte a stejně nefunguje, zkuste na něj kliknout přímo v e-mailu, nebo mi napište.'],
][$stav]; ?>
<div class="card" role="status"><div class="ico" aria-hidden="true"><?= $txt[0] ?></div><h1><?= h($txt[1]) ?></h1><p><?= h($txt[2]) ?></p>
<?php if ($kopie): ?><p>Kopii odpovědí jsem vám poslala na <?= h($klient['email']) ?>. Kdyby nedorazila, podívejte se do spamu.</p><?php endif ?>
<p>Hana Kunzfeldová<br><a href="mailto:<?= EMAIL ?>"><?= EMAIL ?></a>, +420 774 635 599</p>
<div class="nav"><a class="btn b1" href="<?= $stav === 'neplatny' ? '/#kontakt' : '/' ?>"><?= $stav === 'neplatny' ? 'Poslat poptávku' : 'Na web Webdesignlab' ?></a><?php if ($stav === 'dekuji' && $text !== ''): ?><button class="btn b2" type="button" id="pdf" hidden>Uložit odpovědi do PDF</button><?php endif ?></div></div>
<?php if ($stav === 'dekuji' && $text !== ''): ?>
<section class="card kopie">
<div class="jen-tisk t-pozadi"></div>
<table class="tisk" role="presentation">
<thead class="jen-tisk"><tr><td><div class="t-hlava"><a class="logo" href="/" aria-label="Webdesign Lab"><b>WE<i>B</i>DESIGN</b><span>LAB <em class="dots" aria-hidden="true"><i></i><i></i><i></i></em></span></a></div></td></tr></thead>
<tfoot class="jen-tisk"><tr><td><div class="t-misto"></div></td></tr></tfoot>
<tbody><tr><td><h2>Vaše odpovědi</h2>
<p class="mute"><?= h($data['nazev']) ?>, <?= (new DateTime('now', new DateTimeZone('Europe/Prague')))->format('j. n. Y') ?></p>
<dl><?php foreach ($OTAZKY as $id => $o) { $a = odpoved_textem($o, $v[$id]); if ($a !== '') { echo '<div><dt>' . h($o['q']) . '</dt><dd>' . nl2br(h($a)) . "</dd></div>\n"; } } ?></dl>
</td></tr></tbody></table>
<div class="jen-tisk t-pata"><div><b>Hana Kunzfeldová</b><br>IČ 73119521 · Luční 174, 267 01 Králův Dvůr</div><div><a href="mailto:<?= EMAIL ?>"><?= EMAIL ?></a> · +420 774 635 599<br><a href="https://webdesignlab.cz/">webdesignlab.cz</a></div></div>
</section>
<?php endif ?>
<?php endif ?>
</div>
</main>
<footer><div class="wrap">Hana Kunzfeldová · Webdesignlab.cz</div></footer>
<script>
(function () {
	var bl = document.querySelectorAll('.blob');
	if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
		addEventListener('scroll', function () { requestAnimationFrame(function () { bl.forEach(function (b) { b.style.transform = 'translateY(' + scrollY * b.dataset.s + 'px)'; }); }); }, { passive: true });
	}
	var K = 'wdl-dotaznik:' + <?= json_encode(substr(hash('sha256', $k), 0, 16)) ?>;
	var f = document.getElementById('f'), pdf = document.getElementById('pdf');
	if (pdf && window.print) { pdf.hidden = false; pdf.onclick = function () { print(); }; } // v okně tisku se zvolí Uložit jako PDF
	if (!f) { <?= $stav === 'dekuji' ? 'try { localStorage.removeItem(K); } catch (e) {}' : '' ?> return; }

	var kroky = [].slice.call(f.querySelectorAll('.krok')), li = document.querySelectorAll('.kroky li');
	var zpet = document.getElementById('zpet'), dal = document.getElementById('dal'), odeslat = document.getElementById('odeslat'), prog = document.getElementById('prog'), krok = 0;
	var zServeru = <?= $_SERVER['REQUEST_METHOD'] === 'POST' ? 'true' : 'false' ?>;

	// Rozepsané odpovědi zůstávají jen v prohlížeči klienta, dokud je neodešle.
	function uloz() {
		var d = {};
		f.querySelectorAll('.ot input,.ot textarea').forEach(function (e) {
			if (e.type === 'radio' || e.type === 'checkbox') { if (e.checked) (d[e.name] = d[e.name] || []).push(e.value); }
			else if (e.value) d[e.name] = e.value;
		});
		try { localStorage.setItem(K, JSON.stringify(d)); } catch (e) {}
	}
	if (!zServeru) {
		try {
			var d = JSON.parse(localStorage.getItem(K)) || {};
			f.querySelectorAll('.ot input,.ot textarea').forEach(function (e) {
				if (!(e.name in d)) return;
				if (e.type === 'radio' || e.type === 'checkbox') e.checked = d[e.name].indexOf(e.value) > -1; else e.value = d[e.name];
			});
		} catch (e) {}
	}

	function hodnota(n) { var e = f.querySelector('[name="' + n + '"]:checked'); return e ? e.value : ''; }
	function podminky() {
		var t = hodnota('typ');
		f.querySelectorAll('.ot').forEach(function (o) {
			var ok = o.dataset.cast === 'vse' || t === o.dataset.cast || t === 'oboje';
			if (ok && o.dataset.pole) ok = o.dataset.hodnoty.split(',').indexOf(hodnota(o.dataset.pole)) > -1;
			o.hidden = !ok;
		});
	}
	function chyba(o, t) {
		o.classList.toggle('spatne', !!t);
		o.querySelector('.chyba').textContent = t;
		var c = o.matches('fieldset') ? o : o.querySelector('input,textarea');
		if (t) c.setAttribute('aria-invalid', 'true'); else c.removeAttribute('aria-invalid');
	}
	function vyplneno(o) {
		var e = o.querySelectorAll('[data-pov]');
		if (o.hidden || !e.length) return true;
		return e[0].type === 'radio' ? [].some.call(e, function (x) { return x.checked; }) : e[0].value.trim() !== '';
	}
	function zkontroluj(s) {
		var prvni = null;
		s.querySelectorAll('.ot').forEach(function (o) {
			var ok = vyplneno(o);
			chyba(o, ok ? '' : (o.matches('fieldset') ? 'Vyberte prosím jednu možnost.' : 'Tohle prosím vyplňte.'));
			if (!ok && !prvni) prvni = o;
		});
		if (prvni) { prvni.querySelector('input,textarea').focus({ preventScroll: true }); prvni.scrollIntoView({ block: 'center' }); }
		return !prvni;
	}
	function ukaz(i, posun) {
		krok = i;
		kroky.forEach(function (s, n) { s.hidden = n !== i; });
		li.forEach(function (e, n) { e.classList.toggle('on', n <= i); if (n === i) e.setAttribute('aria-current', 'step'); else e.removeAttribute('aria-current'); });
		prog.style.width = (i + 1) / kroky.length * 100 + '%';
		zpet.hidden = i === 0; dal.hidden = i === kroky.length - 1; odeslat.hidden = !dal.hidden;
		if (posun) { document.querySelector('.kroky').scrollIntoView({ block: 'center' }); kroky[i].querySelector('h2').focus({ preventScroll: true }); }
	}

	document.documentElement.classList.add('js');
	document.querySelector('.kroky').hidden = false;
	podminky();
	var spatny = f.querySelector('.spatne');
	ukaz(spatny ? kroky.indexOf(spatny.closest('.krok')) : (zServeru ? kroky.length - 1 : 0));
	f.addEventListener('input', function (e) { podminky(); uloz(); var o = e.target.closest('.ot'); if (o && o.classList.contains('spatne') && vyplneno(o)) chyba(o, ''); });
	dal.onclick = function () { if (zkontroluj(kroky[krok])) ukaz(krok + 1, true); };
	zpet.onclick = function () { ukaz(krok - 1, true); };
	f.addEventListener('submit', function (e) {
		if (krok < kroky.length - 1) { e.preventDefault(); dal.click(); return; } // Enter v textovém poli
		for (var i = 0; i < kroky.length; i++) {
			if ([].some.call(kroky[i].querySelectorAll('.ot'), function (o) { return !vyplneno(o); })) { e.preventDefault(); ukaz(i); zkontroluj(kroky[i]); return; }
		}
		odeslat.disabled = true; odeslat.textContent = 'Odesílám…';
	});
	addEventListener('pageshow', function (e) { if (e.persisted) { odeslat.disabled = false; odeslat.textContent = 'Odeslat odpovědi'; } });
})();
</script>
</body>
</html>
