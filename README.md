# webdesignlab.cz

Hotový statický web (bez build kroku). Obsah repozitáře se nasazuje 1:1 do kořenové složky webu na Webkitty (Git Version Control → Deploy).

- `index.html` – celý web na jedné stránce
- `obchodni-podminky/`, `ochrana-osobnich-udaju/`, `cookies/` – právní stránky
- `demo/kalkulacka/` – ukázka kalkulačky s administrací
- `kontakt.php` – formulář → Make webhook (Agent 1 Obchodník), záloha e-mailem
- `dotaznik/` – dotazník pro klienty po poptávce (`index.php`). Otevře se jen přes podepsaný osobní odkaz z e-mailu, není v menu, sitemapě ani vyhledávačích. Otázky jsou v poli `$OTAZKY` nahoře v souboru. Adresa webhooku pro Notion patří na hostingu do `~/wdl-dotaznik/webhook.txt` (mimo public_html); bez ní chodí odpovědi jen e-mailem na info@.
- `fonts/` – písma na vlastním serveru (bez Google Fonts)
- `.htaccess` – HTTPS, bez www, 404, cache, blokace `.git`

Adresa webhooku NENÍ v repozitáři. Na hostingu musí existovat soubor `wdl-config.php` o složku výš než web (mimo public_html):

```php
<?php return ['webhook' => 'https://hook.eu1.make.com/...'];
```
