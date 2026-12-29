<?php

namespace App\Http\Controllers\Galerie;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\OtiskySkriptu;
use App\Support\PolitikaObsahu;
use App\Support\TrasyPrototypu;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

/**
 * Doručení prototypu.
 *
 * Dokumenty v `resources/galerie` jsou **beze změny** takové, jaké přišly ze
 * ZIPu — ani řádek. Backend do nich při odeslání vloží jednu hlavičku: adresu
 * API, token proti CSRF, veřejný klíč pro upozornění a registraci service
 * workera. Kdyby se to zapisovalo do souborů, byla by každá další verze
 * prototypu ruční sloučení; takhle se soubor jen přepíše.
 *
 * Rozvržení se vybírá podle šířky zařízení, ne podle cesty: prototyp má
 * telefonní a širokou verzi jako dva dokumenty a adresa je pro obě stejná.
 */
class PrototypController extends Controller
{
    private const SIROKE = 'galerie-desktop.dc.html';

    private const TELEFON = 'galerie-mobil.dc.html';

    /**
     * Co si worker ukládá do skořápky (`SHELL_FILES` v `sw.js`).
     *
     * Drží se tu proto, že podle nich se počítá název paměti. Kdyby seznam
     * v `sw.js` narostl a tady ne, nová položka by se po nasazení neobnovila
     * — a přesně tak v paměti přežila náhradní obrazovka se starým jménem
     * aplikace.
     *
     * @var list<string>
     */
    private const SKORAPKA = [
        'offline.html',
        'manifest.webmanifest',
        'icons/icon.svg',
        'icons/icon-192.png',
        'icons/icon-512.png',
    ];

    public function __invoke(Request $request, ?string $rozvrzeni = null): Response
    {
        return $this->podej($request, $rozvrzeni, null);
    }

    /**
     * Obrazovka s vlastní adresou — `/galerie/alba`.
     *
     * Vlastní metoda, ne další parametr `__invoke`: Laravel předává parametry
     * cesty podle **pořadí**, ne podle jména, takže `/galerie/alba` skončilo
     * v `$rozvrzeni` a `$trasa` zůstala prázdná. Vynucené rozvržení má vlastní
     * cestu, takže se ty dva parametry nikdy nepotkají.
     */
    public function obrazovka(Request $request, ?string $trasa = null): Response
    {
        // Neznámý kousek adresy je překlep v odkazu, ne úvodní obrazovka.
        $obrazovka = TrasyPrototypu::trasa($trasa);
        abort_if($trasa !== null && $obrazovka === null, 404, 'Taková obrazovka v galerii není.');

        return $this->podej($request, null, $obrazovka);
    }

    private function podej(Request $request, ?string $rozvrzeni, ?string $obrazovka): Response
    {
        $soubor = $this->cesta($this->rozvrzeni($request, $rozvrzeni));

        abort_unless(File::exists($soubor), 503,
            'Prototyp není nasazený — chybí dokumenty v resources/galerie.');

        $telo = $this->sHlavickou(File::get($soubor), $request, $obrazovka);

        $odpoved = response('')
            ->header('Content-Type', 'text/html; charset=utf-8')
            // Dokument se mění s každým nasazením a nese v sobě token proti CSRF.
            // Uložit ho do sdílené cache by znamenalo poslat cizí token cizímu
            // člověku. Worker při výpadku podává jen veřejnou offline.html.
            ->header('Cache-Control', 'private, no-cache, must-revalidate')
            ->header('Vary', 'Accept-Encoding, User-Agent')
            /*
             * Vlastní politika bez `'unsafe-inline'` u skriptů — inline bloky
             * jen podle otisku, spočítaného z téhož těla, ze kterého je `ETag`.
             * Nastavuje se před kontrolou 304: prohlížeč si u 304 přepíše
             * uložené hlavičky a se společnou politikou by uložený dokument
             * dál běžel s `'unsafe-inline'`. Viz `PolitikaObsahu`.
             */
            ->header('Content-Security-Policy', $this->politika($request, $telo));

        /*
         * Druhé stažení téhož dokumentu.
         *
         * Běhové prostředí prototypu si po startu žádá dokument ještě jednou
         * (`fetch(location.href)`) — potřebuje šablonu s původní velikostí písmen
         * v atributech, kterou prohlížeč při čtení stránky zapomene. Bez
         * validátoru to byly další dva megabajty při každém otevření.
         *
         * Otisk se počítá z odesílaného těla, tedy i s tokenem a s tím, kdo je
         * přihlášený: shoda znamená opravdu tentýž dokument, ne jen tentýž soubor.
         * Slabý je proto, že zabalené a nezabalené tělo je tatáž stránka.
         */
        $odpoved->setEtag(sha1($telo), true);

        if ($odpoved->isNotModified($request)) {
            return $odpoved;
        }

        return $this->zabaleno($request, $odpoved, $telo);
    }

    /**
     * Politika pro odesílaný dokument.
     *
     * Když otisky spočítat nejde (chyba PCRE nad dokumentem), dostane stránka
     * společnou politiku a do protokolu jde chyba: slabší ochrana do opravy je
     * menší zlo než aplikace, která se kvůli zablokované hlavičce nespustí.
     */
    private function politika(Request $request, string $telo): string
    {
        try {
            return PolitikaObsahu::proPrototyp($request, OtiskySkriptu::z($telo));
        } catch (\RuntimeException $e) {
            report($e);

            return PolitikaObsahu::spolecna($request);
        }
    }

    /**
     * Dokument má dva megabajty a jde po drátě při každém načtení.
     *
     * Zabalený má kolem dvou set kilobajtů — na mobilní síti je to rozdíl mezi
     * vteřinou a deseti. Balí se tady, ne až ve webovém serveru: prototyp má
     * běžet stejně rychle i tam, kde je před Laravelem jen `artisan serve`
     * nebo server bez zapnuté komprese.
     */
    private function zabaleno(Request $request, Response $odpoved, string $telo): Response
    {
        $umi = str_contains(strtolower((string) $request->header('Accept-Encoding')), 'gzip');

        if (! $umi || ! function_exists('gzencode')) {
            return $odpoved->setContent($telo);
        }

        // Stupeň 6: nad ním se poměr zlepšuje o jednotky procent a čas roste
        // znatelně, a tenhle výpočet je v každém načtení stránky.
        $zabalene = gzencode($telo, 6);

        if ($zabalene === false) {
            return $odpoved->setContent($telo);
        }

        return $odpoved
            ->header('Content-Encoding', 'gzip')
            ->header('Content-Length', (string) strlen($zabalene))
            ->setContent($zabalene);
    }

    /**
     * Service worker musí mít dosah na celý web, jinak neuvidí `/api/`.
     *
     * Soubor je schválně mimo `public/`: statický soubor by web server vydal
     * dřív, než požadavek dojde do PHP, a hlavička `Service-Worker-Allowed`
     * by chyběla. Prohlížeč by pak worker zaregistroval jen pro adresář, ve
     * kterém leží, a fronta offline zápisů by tiše nefungovala.
     */
    public function serviceWorker(): Response
    {
        $soubor = $this->cesta('sw.js');

        abort_unless(File::exists($soubor), 404);

        return response($this->sVerzi($this->naServeru(File::get($soubor))))
            ->header('Content-Type', 'application/javascript; charset=utf-8')
            ->header('Service-Worker-Allowed', '/')
            ->header('Cache-Control', 'no-cache');
    }

    /**
     * Verze paměti, která se mění s nasazením.
     *
     * V souboru je napsané `v4` a zůstalo by tam napořád. Skořápka se přitom
     * uklízí právě podle názvu: co se jmenuje stejně, zůstane v paměti i po
     * nasazení. Většina souborů se bere „nejdřív ze sítě", takže to bylo vidět
     * jen na ikonách, písmech a balíku designového systému — ten se po změně
     * podával starý, dokud si někdo nevymazal paměť prohlížeče.
     *
     * Otisk se počítá z toho, co se nasazením mění: souborů prototypu
     * a manifestu sestavení. Když ani jedno není po ruce, zůstane napsaná
     * verze — horší než nic, ale ne chyba.
     */
    private function sVerzi(string $worker): string
    {
        $casy = [];

        foreach (['sw.js', self::SIROKE, self::TELEFON] as $soubor) {
            $cesta = $this->cesta($soubor);

            if (File::exists($cesta)) {
                $casy[] = File::lastModified($cesta);
            }
        }

        /*
         * Do otisku patří **všechno, co skořápka drží** — ne jen dokumenty.
         *
         * Skořápka se ukládá jednou při instalaci workera a pak se z ní čte,
         * dokud se nezmění název paměti. Když se otisk počítal jen z dokumentů
         * a manifestu sestavení, přežila v ní náhradní obrazovka `offline.html`
         * z doby, kdy se aplikace jmenovala jinak: nasazení, které měnilo jen
         * ji, nechalo název paměti stejný a prohlížeč podával starou kopii dál.
         *
         * Dvojice pak při každém výpadku spojení viděla „Maki čeká na
         * připojení" — jméno, které aplikace přestala nést 6. září, a obrazovku,
         * kterou nešlo nijak zahodit.
         */
        foreach (self::SKORAPKA as $soubor) {
            $cesta = public_path($soubor);

            if (File::exists($cesta)) {
                $casy[] = File::lastModified($cesta);
            }
        }

        $manifest = public_path('build/manifest.json');

        if (File::exists($manifest)) {
            $casy[] = File::lastModified($manifest);
        }

        if ($casy === []) {
            return $worker;
        }

        return str_replace(
            "const VERSION = 'v4';",
            "const VERSION = 'v4-".substr(sha1(implode('-', $casy)), 0, 10)."';",
            $worker,
        );
    }

    /**
     * Jen rozdílné adresy pro oznámení ze serveru a ze statického prototypu.
     * Pravidla pro soukromá data jsou přímo v workeru. Nahrazovat je podle
     * jednotlivých řádků by po změně formátování nechalo běžet staré chování.
     */
    private function naServeru(string $worker): string
    {
        return strtr($worker, [
            "const target = 'Galerie%20mobil%20aplikace.dc.html' + (route ? '#' + route : '');" => "const target = '/' + (route ? '#' + route : '');",
            "if (c.url.indexOf('Galerie') >= 0) {" => 'if (c.url.indexOf(self.registration.scope) === 0) {',
            'data: { route: d.route || null },' => 'data: { route: d.route || d.url || null },',
        ]);
    }

    /**
     * Jestli už v aplikaci je účet, do kterého se dá přihlásit.
     *
     * Přihlašovací obrazovka to potřebuje vědět dřív, než se kdokoli přihlásí:
     * „První spuštění" má smysl jen na prázdném serveru. Data o dvojici
     * (`DVOJICE`) chodí až za přihlášením, takže nepřihlášený návštěvník
     * průvodce viděl vždycky — i u galerie, která běží roky.
     *
     * Posílá se jen ano/ne. Kolik účtů je a jak se jmenují, nepřihlášený
     * návštěvník vědět nemá.
     */
    private function uctyExistuji(): bool
    {
        try {
            return User::query()->whereNotNull('password')->exists();
        } catch (\Throwable) {
            // Bez databáze (instalace, výpadek) průvodce nezakazujeme.
            return false;
        }
    }

    private function cesta(string $soubor): string
    {
        return rtrim((string) config('galerie.prototyp_path', resource_path('galerie')), '/\\')
            .DIRECTORY_SEPARATOR.$soubor;
    }

    /**
     * Které rozvržení poslat.
     *
     * Vynucená volba je **vlastní cesta**, ne parametr v dotazu. Service worker
     * prototypu si dokument ukládá pod adresu bez dotazu a čte ji s `ignoreSearch`,
     * takže jedno otevření `/?rozvrzeni=telefon` přepsalo uloženou kopii `/` —
     * a prohlížeč pak i na počítači nabízel telefonní verzi, dokud se paměť
     * nevymazala. Různé cesty se v paměti nepotkají.
     */
    private function rozvrzeni(Request $request, ?string $volba): string
    {
        if ($volba === 'telefon') {
            return self::TELEFON;
        }

        if ($volba === 'siroke') {
            return self::SIROKE;
        }

        return $this->telefon($request) ? self::TELEFON : self::SIROKE;
    }

    private function telefon(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        // Tablet dostane širokou verzi: prototyp ji na deseti palcích unese
        // a telefonní by na nich byla zbytečně úsporná.
        if (str_contains($agent, 'iPad') || (str_contains($agent, 'Android') && ! str_contains($agent, 'Mobile'))) {
            return false;
        }

        return (bool) preg_match('/Mobile|Android|iPhone|iPod|Windows Phone/i', $agent);
    }

    /**
     * Hlavička, kterou prototyp k backendu potřebuje.
     *
     * Vkládá se před `</head>`, aby `galerie-api.js` (načtený až v těle
     * dokumentu) našel `GALERIE_API_BASE` už nastavené — ten si podle něj hned
     * při načtení volí mezi režimem „http" a „local".
     */
    private function sHlavickou(string $dokument, Request $request, ?string $trasa = null): string
    {
        /*
         * Kdo se dívá.
         *
         * Hlavička s tím počítala od začátku, jenže jí to nikdo nepředal —
         * `window.GALERIE_USER` bylo vždycky `null`. Bez toho nemá prototyp
         * jak poznat, které z těch dvou jmen je to jeho, a u pre-mortemu
         * ukazoval vlastní obavy ve sloupci toho druhého.
         */
        $uzivatel = $request->user();

        $hlavicka = view('galerie.hlavicka', [
            'ucet' => $uzivatel === null ? null : [
                'id' => $uzivatel->id,
                'name' => $uzivatel->name,
                'email' => $uzivatel->email,
            ],
            'uctyExistuji' => $this->uctyExistuji(),
            'trasa' => $trasa,
        ])->render();

        $dokument = $this->sZakladem($dokument);
        $misto = stripos($dokument, '</head>');

        return $misto === false
            ? $hlavicka.$dokument
            : substr($dokument, 0, $misto).$hlavicka.substr($dokument, $misto);
    }

    /**
     * `<base href="/">` hned za `<head>`.
     *
     * Dokument si skripty i styly načítá relativně (`./support.js`,
     * `galerie-api.js`, `_ds/…`). Na adrese `/galerie/alba` by se z nich staly
     * `/galerie/support.js` a aplikace by se nespustila vůbec — přesně to,
     * kvůli čemu má vynucené rozvržení pomlčku místo lomítka.
     *
     * Musí stát **před** prvním relativním odkazem, tedy hned za `<head>`;
     * hlavička se vkládá až před `</head>`, což je pozdě. A musí to být
     * absolutní kořen, ne adresa stránky: jinak by se při přechodu na jinou
     * obrazovku změnil i základ pro obrázkové sloty.
     */
    private function sZakladem(string $dokument): string
    {
        if (stripos($dokument, '<base ') !== false) {
            return $dokument;
        }

        $misto = stripos($dokument, '<head>');

        return $misto === false
            ? $dokument
            : substr_replace($dokument, '<head>'."\n".'<base href="/">', $misto, strlen('<head>'));
    }
}
