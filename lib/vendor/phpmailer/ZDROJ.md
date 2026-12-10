# PHPMailer 7.5.0

Odesílání e-mailů (SMTP a PHP `mail()`). Soubory ve `src/`, `LICENSE` a `VERSION` jsou beze změny z vydání:

- repozitář: https://github.com/PHPMailer/PHPMailer
- tag `v7.5.0` (7. 12. 2026), commit `1e4667f4341d9c084a5ab1f1cb8399f99f5a6741` (podpis ověřený GitHubem), licence LGPL 2.1
- tarball tagu z GitHub API, SHA-256 `404a5a09dc9bece3f22933b103353fd667f681edf6ef873638d7cb7b1f2a4e99`
- každý přibalený soubor má stejný git blob hash jako strom commitu tagu

Složka `language/` (překlady chybových hlášek) přibalená není: AllStat hlášky knihovny nezobrazuje, chybu
rozpozná podle kroku spojení (lib/delivery-transport.php) a popíše ji vlastním textem přes `t()`.

LGPL 2.1 je slučitelná s GPLv3 celého AllStatu. Knihovnu jde vyměnit za jinou verzi stejného API
nahrazením souborů ve `src/`. AllStat ji volá jen přes `lib/delivery-transport.php`; při aktualizaci projít
změny proti tomuto vydání a spustit `tests/delivery.php`.
