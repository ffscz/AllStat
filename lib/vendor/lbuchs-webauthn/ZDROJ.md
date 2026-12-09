# lbuchs/WebAuthn 2.2.0

Ověření passkey (WebAuthn) na serveru. Soubory ve `src/` a `LICENSE` jsou beze změny z vydání:

- repozitář: https://github.com/lbuchs/WebAuthn
- tag `v2.2.0`, commit `20adb4a240c3997bd8cac7dc4dde38ab0bea0ed1` (4. 7. 2024), licence MIT
- tarball tagu z GitHub API, SHA-256 `fe06ea9f0f24e1f3de66dacdeb35222d964667bcefa242daceaa5058b8ab6eeb`

AllStat knihovnu volá jen přes `lib/passkeys.php`, která doplňuje kontroly, jež knihovna nedělá nebo dělá volněji
(přesná shoda origin, crossOrigin, tokenBinding, jen formát `none` s prázdným attStmt, příznaky BE/BS, délka
credential ID, limity velikosti vstupů, jen ES256 a RS256, jednorázová výzva) a varování PHP z knihovny mění
na odmítnutí. Při aktualizaci knihovny projít
změny proti tomuto vydání a spustit `tests/passkeys.php`.
