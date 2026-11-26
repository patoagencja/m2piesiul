# m2films-konkurs.pl · konkurs GRAJ Z M2 FILMS („Piesiul”)

Strona konkursu M2 Films dla kin: zgłoszenie kina (z potwierdzeniem e-maila), logowanie miasto → kino → hasło,
reset hasła, panel wyników. Zwykły HTML/CSS/JS + PHP 8, bez bazy danych i bez builda na serwerze. Projekt: patoagencja.

- `public/`: wszystko, co leży na serwerze (wgrywa GitHub Actions, `.github/workflows/wdrozenie.yml`)
- `public/_app/api.php`: konta kin i panel; dane w plikach JSON w `dane-konkurs/` poza katalogiem publicznym (tylko na serwerze)
- `src/`: router `index.php` i `.htaccess` (kopiowane do `public/` przy budowaniu)
- Strona budowana z makiety (repo z makietami, `build_prod.py`)

## Start
`src/index.php`: `PRZED_STARTEM = true` trzyma stronę za hasłem dla M2. Na start ustawić `false` i wypchnąć.

## Sekrety repo
`FTP_HOST`, `FTP_USERNAME`, `FTP_PASSWORD` (konto FTP domeny na LH.pl).

## Po konkursie
Strona i dane są na serwerze klienta. Konta kin usuwamy po terminie z regulaminu (RODO), repo przekazujemy M2.
