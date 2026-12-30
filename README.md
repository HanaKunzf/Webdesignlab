# webdesignlab.cz

Hotový statický web (bez build kroku). Obsah repozitáře se nasazuje 1:1 do kořenové složky webu na Webkitty (Git Version Control → Deploy).

- `index.html` – celý web na jedné stránce
- `obchodni-podminky/`, `ochrana-osobnich-udaju/`, `cookies/` – právní stránky
- `cenik/` – ceník webů a práce na míru s výpočtem ceny
- `kalkulacka-na-web/` – nabídka kalkulačky: co umí, cena, otázky
- `demo/kalkulacka/` – ukázka kalkulačky s administrací
- `kontakt.php` – formulář → Make webhook (Agent 1 Obchodník), záloha e-mailem
- `dotaznik/` – dotazník pro klienty po poptávce (`index.php`). Otevře se jen přes podepsaný osobní odkaz z e-mailu, není v menu, sitemapě ani vyhledávačích. Otázky jsou v poli `$OTAZKY` nahoře v souboru. Odpovědi jdou e-mailem na info@ a přes Make do Notionu; na hostingu stačí stávající `wdl-config.php`.
- `fonts/` – písma na vlastním serveru (bez Google Fonts)
- `.htaccess` – HTTPS, bez www, 404, cache, blokace `.git`

Adresa webhooku NENÍ v repozitáři. Na hostingu musí existovat soubor `wdl-config.php` o složku výš než web (mimo public_html):

```php
<?php return ['webhook' => 'https://hook.eu1.make.com/...'];
```
