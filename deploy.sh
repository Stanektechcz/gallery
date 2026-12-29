#!/usr/bin/env bash
#
# Nasazení MAKI Gallery na produkci.
#
# Vznikl proto, že se nasazení jednou zaseklo v půlce: příkazy byly zřetězené přes &&
# za `npm run build`, ten na serveru spadnout musel — a migrace, které stály za ním, se
# tím pádem nespustily. Nahrávání pak den hlásilo SQL chybu, protože kód čekal sloupec,
# který v databázi nebyl.
#
# Pořadí kroků z toho vychází dodnes: **nejdřív se udělá to, bez čeho aplikace neběží**
# (závislosti, migrace, cache) a teprve pak to, co se dá přežít (build assetů, kontrola
# stavu). Build ani doctor nesmí zabránit migraci.
#
# Použití:
#     ./deploy.sh
#     PHP_BIN=/cesta/k/php ./deploy.sh          # když se PHP nenajde samo
#     COMPOSER_BIN=/cesta/k/composer ./deploy.sh
set -euo pipefail

# ——— chyba a údržba ———
#
# `set -e` zastaví skript na první chybě, ale sám o sobě neřekne nic o tom,
# v jakém stavu aplikaci nechal. Nejhorší možný konec je ten uprostřed: schéma
# napůl migrované a `artisan up` spuštěný omylem někým, kdo nevěděl, že se
# nasazení nedokončilo — právě tak vznikla chyba SQL popsaná v úvodu souboru.
#
# `DOLE` říká pasti, jestli už proběhl `artisan down`. Když ano, aplikace musí
# v údržbě zůstat — půl nasazení nesmí sloužit návštěvníkům. Když ne, chybí
# ještě míň: nic se nezměnilo a stačí normální selhání.
DOLE=0
KROK="příprava"

na_chybu() {
    local exit_kod=$?
    echo >&2
    echo "!!! Nasazení selhalo v kroku: ${KROK} (exit ${exit_kod})" >&2

    if [ "$DOLE" = "1" ]; then
        echo "!!! Aplikace ZŮSTÁVÁ v režimu údržby — napůl migrovaná aplikace nesmí" >&2
        echo "!!! obsloužit návštěvníka. Opravte příčinu a spusťte nasazení znovu," >&2
        echo "!!! nebo aplikaci ručně vraťte nahoru příkazem:" >&2
        echo "!!!     \"$PHP\" artisan up" >&2
    fi

    exit "$exit_kod"
}
trap na_chybu ERR

# ——— PHP ———
#
# Systémové `php` je na tomhle serveru 8.1 a aplikace potřebuje aspoň 8.4.1
# (`bootstrap/preflight.php`). Bez tohohle hledání spadne každý `artisan` na hlášku
# o starém PHP — a `composer`, který je jen PHAR, by se spustil pod tímtéž starým
# PHP a odmítl by nainstalovat balíčky.
#
# Vybírá se **nejnovější** vyhovující, ne první nalezené: na panelu bývá vedle sebe
# několik verzí a po upgradu má nasazení jet na té nové, aniž by to někdo přepisoval.
PHP_MIN=80401

# Číslo verze, nebo 0.
#
# `-n` je tu podstatné: bez něj PHP načte php.ini, a když v něm stojí rozšíření
# zkompilované pro jinou verzi (na tomhle serveru jich je pět), vypíše před odpověď
# odstavec varování. Ta varování chodí na výstup, ne na chybový výstup, takže by se
# do proměnné dostalo „PHP Warning: … 20210902 … 80401" — a porovnání čísel by pod
# `set -e` celý skript shodilo. `-n` php.ini přeskočí; verze je zkompilovaná uvnitř
# a žádné rozšíření k jejímu zjištění není potřeba.
verze_php() {
    local vysledek
    vysledek="$("$1" -n -r 'echo PHP_VERSION_ID;' 2>/dev/null || true)"

    case "$vysledek" in
        '' | *[!0-9]*) echo 0 ;;
        *) echo "$vysledek" ;;
    esac
}

popis_php() {
    "$1" -n -r 'echo PHP_VERSION;' 2>/dev/null || echo '?'
}

najdi_php() {
    if [ -n "${PHP_BIN:-}" ]; then
        echo "$PHP_BIN"
        return
    fi

    local nejlepsi=''
    local nejvyssi=0
    local kandidat verze

    for kandidat in /www/server/php/*/bin/php /usr/local/php/*/bin/php "$(command -v php || true)"; do
        [ -x "$kandidat" ] || continue
        verze="$(verze_php "$kandidat")"

        if [ "$verze" -gt "$nejvyssi" ]; then
            nejvyssi="$verze"
            nejlepsi="$kandidat"
        fi
    done

    echo "$nejlepsi"
}

# ——— cron ———
#
# `schedule:run` musí běžet každou minutu pod PHP >= 8.4.1 — stejná hranice
# jako pro `$PHP` výš. Řádka s holým `php` sáhne na systémové 8.1, spadne na
# `bootstrap/preflight.php` a tiše přestanou chodit připomínky, noční zálohy,
# úklid koše i fronta: `queue-drain` v `routes/console.php` neběží jako
# samostatný démon, ale jen jako naplánovaná úloha volaná přes `schedule:run`.
#
# Nesmí zastavit nasazení — chybějící/nesprávný cron je věc k opravě na
# serveru, ne důvod nechat aplikaci v údržbě. Volá se proto vždy s `|| true`
# kolem každého kroku, který může selhat na oprávněních (root-only crontaby,
# aaPanel adresář).
zkontroluj_cron_radek() {
    local zdroj="$1" radek="$2"
    local binarka verze

    binarka="$(echo "$radek" | grep -oE '(/[^ ]*/)?php[0-9.]*' | head -n1)"

    if [ -z "$binarka" ]; then
        echo "  ? ${zdroj}: řádka se schedule:run, ale binárku php v ní nepoznávám:"
        echo "        ${radek}"
    elif [ "$binarka" = "php" ]; then
        echo "  ! ${zdroj}: volá holé \"php\" — poběží pod systémovým PHP (obvykle staré), spadne na preflight:"
        echo "        ${radek}"
    elif [ ! -x "$binarka" ]; then
        echo "  ? ${zdroj}: binárka \"${binarka}\" nejde spustit odsud — nejde ověřit verzi:"
        echo "        ${radek}"
    else
        verze="$(verze_php "$binarka")"
        if [ "$verze" -lt "$PHP_MIN" ]; then
            echo "  ! ${zdroj}: ${binarka} je staré ($(popis_php "$binarka")) — potřeba aspoň 8.4.1:"
            echo "        ${radek}"
        else
            echo "  ✓ ${zdroj}: ${binarka} ($(popis_php "$binarka"))"
        fi
    fi
}

zkontroluj_cron() {
    local nalezeno=0 zdroj radek web_uzivatel

    while IFS= read -r radek; do
        case "$radek" in
            \#*) continue ;;
            *schedule:run*) nalezeno=1; zkontroluj_cron_radek "crontab -l" "$radek" ;;
        esac
    done < <(crontab -l 2>/dev/null || true)

    # Root vidí i crontab uživatele, pod kterým běží web server.
    web_uzivatel="$(stat -c '%U' public/index.php 2>/dev/null || echo '')"
    if [ "$(id -u)" = "0" ] && [ -n "$web_uzivatel" ]; then
        while IFS= read -r radek; do
            case "$radek" in
                \#*) continue ;;
                *schedule:run*) nalezeno=1; zkontroluj_cron_radek "crontab -l -u ${web_uzivatel}" "$radek" ;;
            esac
        done < <(crontab -l -u "$web_uzivatel" 2>/dev/null || true)
    fi

    # Systémové cronty a aaPanel (ten drží úlohy jako shellové skripty, ne
    # v crontab formátu — proto se prohledávají jako obyčejné soubory).
    for zdroj in /etc/cron.d/* /var/spool/cron/* /var/spool/cron/crontabs/* /www/server/cron/*; do
        [ -f "$zdroj" ] || continue
        while IFS= read -r radek; do
            case "$radek" in
                \#*) continue ;;
                *schedule:run*) nalezeno=1; zkontroluj_cron_radek "$zdroj" "$radek" ;;
            esac
        done < <(cat "$zdroj" 2>/dev/null || true)
    done

    if [ "$nalezeno" = "0" ]; then
        echo "  !!! Nikde jsem nenašel řádku se schedule:run — plánovač pravděpodobně neběží."
        echo "  !!! Bez něj nechodí připomínky, noční zálohy, úklid koše ani fronta (queue-drain)."
    fi

    echo "  Doporučená řádka:"
    echo "      * * * * * $PHP $(pwd)/artisan schedule:run >> /dev/null 2>&1"
}

PHP="$(najdi_php)"

if [ -z "$PHP" ] || [ ! -x "$PHP" ]; then
    echo "PHP nenalezeno — nastavte PHP_BIN=cesta/k/php" >&2
    exit 1
fi

PHP_VERZE="$(verze_php "$PHP")"

if [ "$PHP_VERZE" -lt "$PHP_MIN" ]; then
    echo "PHP $(popis_php "$PHP") na $PHP je staré — aplikace potřebuje aspoň 8.4.1." >&2
    echo "Nastavte PHP_BIN na novější instalaci." >&2
    exit 1
fi

echo "== PHP =="
echo "$PHP ($(popis_php "$PHP"))"

# Příkazy načítá i package:discover. Chybný namespace (např. UTF-8 BOM)
# by tak shodil úplně každý příkaz Artisan včetně přechodu do údržby.
over_prikazy() {
    local vysledek
    if ! vysledek=$("$PHP" -n -l app/Console/Commands/*.php app/Services/Planning/*.php 2>&1); then
        echo "$vysledek" >&2
        echo "Zkontrolujte syntaxi a uložení chybného souboru v UTF-8 bez BOM." >&2
        return 1
    fi
}
KROK="syntaxe příkazů před údržbou"
over_prikazy

# ——— údržba ———
#
# Nasazení začíná tím, že aplikace přestane brát návštěvníky — **dřív než
# `git pull`**, aby nový kód nikdy neběžel proti starému schématu nebo
# `vendor/`. `--retry=60` posílá `Retry-After: 60`, takže klient (i
# `galerie-api.js`, viz jeho zpracování chyby zápisu) ví, že se má ozvat znovu
# za minutu, ne že je to natrvalo.
#
# Spuštění, když už aplikace v údržbě je (z předchozího nedokončeného
# nasazení), musí projít — `artisan down` je bezpečné spustit znovu, jen
# přepíše týž soubor.
echo
echo "== Údržba =="
KROK="přepnutí do údržby (artisan down)"
"$PHP" artisan down --retry=60
DOLE=1
echo "Aplikace v režimu údržby."

# ——— assety, které vznikají buildem ———
#
# `public/build` je verzovaný v gitu: hotové assety přináší `git pull` a server je
# vyrábět nemusí. Když si je ale někdo přesto přebuildoval, má pracovní strom změněný
# a `git pull --ff-only` by odmítl. Vyhazují se proto rovnou — autoritativní kopie je
# ta v gitu.
KROK="reset public/build před stažením"
git checkout -- public/build 2>/dev/null || true
# A soubory, které po buildu zůstaly navíc: vite dává do jména otisk obsahu, takže
# přebuildováním vzniknou nové soubory vedle starých. Adresář je celý generovaný.
git clean -qfd public/build 2>/dev/null || true

PRED="$(git rev-parse HEAD)"
# Kam se vrátit, kdyby nový kód nešel: `git checkout <tohle>`, `optimize:clear`,
# reload PHP-FPM. Bez zápisu se to po `git pull` hledá v reflogu.
echo "Předchozí verze (pro návrat): $PRED"

echo
echo "== Stahuji kód a assety =="
KROK="git pull"
git pull --ff-only
KROK="syntaxe příkazů po aktualizaci"
over_prikazy

# ——— závislosti ———
#
# Instaluje se, **jen když se `composer.lock` opravdu změnil**. Jinak by každé
# nasazení čekalo minutu na to, aby composer zjistil, že nemá co dělat.
#
# Když se lock změnil a composer chybí, je to důvod nasazení zastavit: kód by běžel
# proti starému `vendor/` a chyběla by mu třída, o které neví, že ji nemá.
if ! git diff --quiet "$PRED" HEAD -- composer.lock composer.json; then
    COMPOSER="${COMPOSER_BIN:-$(command -v composer || true)}"

    if [ -z "$COMPOSER" ]; then
        for kandidat in /usr/local/bin/composer /www/server/php/composer.phar ./composer.phar; do
            [ -f "$kandidat" ] && COMPOSER="$kandidat" && break
        done
    fi

    if [ -z "$COMPOSER" ]; then
        echo "composer.lock se změnil, ale composer se nenašel — nastavte COMPOSER_BIN." >&2
        # Ne `exit 1`: past `ERR` na vlastní `exit` builtin v bashi nereaguje,
        # takže by zpráva o tom, že aplikace zůstává v údržbě, nikdy nevypsala.
        # `false` je obyčejný neúspěšný příkaz, na který past ERR reaguje normálně.
        false
    fi

    echo
    echo "== Závislosti (composer.lock se změnil) =="
    KROK="composer install"
    # Přes `$PHP`, ne přímo: composer je PHAR a sám by se spustil pod systémovým
    # PHP 8.1, které balíčky pro 8.4 odmítne nainstalovat.
    "$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction
else
    echo
    echo "== Závislosti =="
    echo "composer.lock beze změny — přeskakuji."
fi

# Konfigurace z mezipaměti pryč hned po kódu. Kdyby ji někdo někdy uložil
# ručně (`config:cache`, `optimize`), kontrola před nasazením, záloha i migrace
# by běžely se starými hodnotami — `optimize:clear` přichází až po migraci.
KROK="config:clear"
"$PHP" artisan config:clear

echo
echo "== Veřejný disk =="
# `public/storage` (odkaz z `artisan storage:link`) vydává originály fotek webovým
# serverem bez přihlášení — mimo kontrolu aplikace. Soubory chodí přes `/files`,
# kde se ověřuje podpis nebo členství; přímý odkaz se proto odstraňuje.
#
# **Před** kontrolou: `galerie:pred-nasazenim` existující odkaz považuje za vážnou
# chybu. Kdyby se mazal až za ní, první nasazení na serveru, kde odkaz ještě je,
# by skončilo v kontrole — s aplikací v údržbě a odkazem pořád na místě.
# Skutečný adresář (ne odkaz) se nemaže: v něm by mohla být data, a kontrola
# pak nasazení zastaví, aby se na to podíval člověk.
KROK="odstranění public/storage"
if [ -L public/storage ]; then
    rm public/storage
    echo "Odkaz public/storage odstraněn — fotky jdou jen přes /files."
elif [ -e public/storage ]; then
    echo "public/storage je skutečný adresář, ne odkaz — nemažu ho; kontrola níž nasazení zastaví." >&2
else
    echo "Odkaz public/storage není — v pořádku."
fi

echo
echo "== Kontrola před nasazením =="
# `galerie:pred-nasazenim` vrací FAILURE při zapnutém ladění, chybějícím APP_KEY,
# HTTP adrese, nešifrovaných sezeních, frontě v režimu `sync` nebo chybějícím
# prototypu. Příkaz existoval a měl vlastní test, jen ho nikdo nespouštěl —
# takže z brány zbyla věta v dokumentu. Díky `set -e` nasazení opravdu zastaví.
KROK="kontrola před nasazením (galerie:pred-nasazenim)"
"$PHP" artisan galerie:pred-nasazenim

echo
echo "== Záloha před migrací =="
# Migrace je jediný krok tohoto skriptu, který nejde vzít zpět — a do kola 2ag
# před ní žádná záloha neběžela (žádná ani nebyla). Když se záloha nepovede,
# `set -e` nasazení zastaví dřív, než se schéma změní. Obnova: BACKUP_AND_RESTORE.md.
KROK="záloha (gallery:zaloha)"
"$PHP" artisan gallery:zaloha

echo
echo "== Migrace =="
KROK="migrace (artisan migrate)"
"$PHP" artisan migrate --force

echo
echo "== Úpravy fotek ze stavu =="
# Popisky, místa, data a štítky upravené v prototypu dřív zůstaly jen ve
# společném stavu — průběžný zápis propisuje jen to, co se od minulého zápisu
# změnilo, takže starší úpravy by v databázi neskončily nikdy. Příkaz je dožene.
#
# Jeho docblock říká „jednou po nasazení", a přesně sem tedy patří. Opakování
# nevadí: zapisuje tytéž hodnoty a od kola 27 se srovnává proti databázi,
# takže druhý běh nemá co dělat.
"$PHP" artisan gallery:upravy-ze-stavu || true

echo
echo "== Čistím cache =="
# Kód se změnil, takže config, routy i pohledy uložené v cache jsou zastaralé.
KROK="optimize:clear"
"$PHP" artisan optimize:clear

# Běžícím workerům se řekne, ať doběhnou a nastartují znovu — jinak by až do
# příštího restartu serveru zpracovávali úlohy starým kódem. Když žádný neběží,
# je to prázdná operace.
"$PHP" artisan queue:restart >/dev/null 2>&1 || true

echo
echo "== Práva a PHP-FPM =="
# `artisan` běží pod tím, kdo nasazuje (často root), takže nově vzniklé soubory
# v `storage/framework` patří jemu. PHP-FPM do nich pak nesmí zapisovat a
# aplikace odpoví 500 — na obrazovce to nevypadá jako chyba nasazení, ale jako
# rozbitá aplikace. Uživatele webu bere z vlastníka `public/index.php`, aby se
# nemuselo hádat mezi `www-data`, `www` a jménem podle panelu.
WEB_USER="$(stat -c '%U:%G' public/index.php 2>/dev/null || echo '')"

KROK="práva storage/bootstrap-cache"
if [ -n "$WEB_USER" ] && [ "$(id -u)" = "0" ]; then
    chown -R "$WEB_USER" storage bootstrap/cache
    echo "Vlastník storage a bootstrap/cache: $WEB_USER"
else
    echo "Práva neměním (nejsem root nebo neznám uživatele webu) — zkontrolujte ručně."
fi

# Při `opcache.validate_timestamps=0` se nový kód **vůbec** neprojeví, dokud se
# PHP-FPM nenačte znovu: `route:list` ukazuje novou cestu, ale přes HTTP pořád
# běží ta stará. Reload je bezpečný, požadavky doběhnou. A dělá se **před**
# `artisan up`: jinak by opcache ještě chvíli po ukončení údržby podávala
# starý kód pod novým schématem.
KROK="reload PHP-FPM"
# Hledá se FPM **té verze PHP, se kterou nasazení běží** — na serveru jich bývá
# víc a první nalezená jednotka mohla být 8.1. aaPanel nemá jednotky systemd,
# ale init skript `/etc/init.d/php-fpm-84`; Debian/Ubuntu `php8.4-fpm.service`.
PHP_VER="$("$PHP" -r 'echo PHP_MAJOR_VERSION.PHP_MINOR_VERSION;' 2>/dev/null || true)"
PHP_VER_TECKA="$("$PHP" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
FPM_HOTOVO=0

if [ "$(id -u)" = "0" ]; then
    if [ -n "$PHP_VER" ] && [ -x "/etc/init.d/php-fpm-$PHP_VER" ]; then
        "/etc/init.d/php-fpm-$PHP_VER" reload && FPM_HOTOVO=1 \
            && echo "PHP-FPM načten znovu: /etc/init.d/php-fpm-$PHP_VER"
    elif command -v systemctl >/dev/null 2>&1; then
        FPM_UNIT=""
        for kandidat in "php$PHP_VER_TECKA-fpm.service" "php-fpm-$PHP_VER.service"; do
            if [ -n "$PHP_VER" ] && systemctl list-unit-files --no-legend "$kandidat" 2>/dev/null | grep -q .; then
                FPM_UNIT="$kandidat"
                break
            fi
        done

        if [ -n "$FPM_UNIT" ]; then
            systemctl reload "$FPM_UNIT" && FPM_HOTOVO=1 && echo "PHP-FPM načten znovu: $FPM_UNIT"
        fi
    fi
fi

if [ "$FPM_HOTOVO" != "1" ]; then
    echo "PHP-FPM $PHP_VER_TECKA jsem nenačetl (nejsem root, nebo jsem jeho službu nenašel)."
    echo "Načtěte ho ručně, jinak může poběžet starý kód (aaPanel: /etc/init.d/php-fpm-$PHP_VER reload)."
fi

echo
echo "== Konec údržby =="
# Až tady — opcache je po reloadu na novém kódu a schéma je migrované, takže
# první požadavek po `up` už dostane odpověď, se kterou nový kód počítá.
KROK="ukončení údržby (artisan up)"
"$PHP" artisan up
DOLE=0
echo "Aplikace zase přijímá návštěvníky."

# ——— build assetů ———
#
# Až za migracemi, a schválně: kvůli tomuhle kroku se kdysi nasazení zaseklo v půlce.
# Když spadne, aplikace tím nepřijde o nic — `public/build` už dorazil s `git pull`.
#
# Node se kontroluje předem. Vite 8 a Tailwind 4 potřebují Node 20; na serveru bývá
# starší a `npm run build` na něm skončí hláškou „bad interpreter", která vypadá
# hůř, než co se opravdu stalo.
echo
echo "== Assety =="

NODE_MIN=20
NODE="${NODE_BIN:-$(command -v node || true)}"
NODE_VERZE=0

if [ -n "$NODE" ] && [ -x "$NODE" ]; then
    NODE_VERZE="$("$NODE" -p 'process.versions.node.split(".")[0]' 2>/dev/null || true)"

    # Totéž pojištění jako u PHP: co není číslo, je nula.
    case "$NODE_VERZE" in
        '' | *[!0-9]*) NODE_VERZE=0 ;;
    esac
fi

if [ "$NODE_VERZE" -ge "$NODE_MIN" ]; then
    echo "Node $("$NODE" -v) — sestavuji."

    if ! (npm ci --no-audit --no-fund && npm run build); then
        echo "Build selhal — jede se dál s assety z gitu (public/build)." >&2
        git checkout -- public/build 2>/dev/null || true
    fi
else
    echo "Node ${NODE_VERZE}.x je starý (potřeba ${NODE_MIN}+) — přeskakuji."
    echo "Nevadí: hotové assety přinesl git pull, v repozitáři je public/build verzovaný."
fi

echo
echo "== Kontrola stavu =="
# Neblokuje nasazení: hlásí, co server neumí (typicky HEIC náhledy), ne co je rozbité.
"$PHP" artisan gallery:doctor || true

echo
echo "== Ukázková data v databázi =="
# Jen výpis, nic se nemaže. Řádky, které dřív zápis stavu vložil z ukázky
# prototypu („Dune: Part Two", „Máma, Olomouc"), se odstraní až ručně:
#     "$PHP" artisan gallery:ukazkova-data --smazat
"$PHP" artisan gallery:ukazkova-data || true

echo
echo "== Cron (schedule:run) =="
zkontroluj_cron || true

echo
echo "Hotovo."
