# Presmerovania URL pre PrestaShop

Verzia modulu 0.1.3 pre PrestaShop 9 a PHP 8.1 alebo novšie podľa požiadaviek použitej verzie PrestaShopu.

## Inštalácia

1. V administrácii otvorte **Moduly → Správca modulov → Nahrať modul** a nahrajte ZIP bez rozbaľovania.
2. Pri module **Presmerovania URL** kliknite na **Konfigurovať**. Ak používate multistore, vyberte v hornej lište konkrétny obchod.
3. Na karte **Pridať nové presmerovanie** zadajte zdrojovú URL a vyberte typ cieľa. Zadajte cieľovú URL alebo vyhľadajte a vyberte položku z katalógu. Potom vyberte HTTP kód a uložte pravidlo.
4. Na karte **Pravidlá presmerovania** môžete pravidlá upraviť, deaktivovať alebo odstrániť. Ak chcete zobraziť zdroje pre konkrétny cieľ, kliknite na **Zoskupiť podľa cieľa** a pri danej URL vyberte **Zobraziť zdroje**.

Ak už máte verziu 0.1.x, nahrajte ZIP verzie 0.1.3 cez **Nahrať modul**. Uložené pravidlá sa použijú aj po aktualizácii.

Zo zdroja `/stara-stranka` môžete presmerovať na `/nova-stranka?utm_source=archiv&lang=sk#popis`. Ako cieľ môžete zadať aj úplnú HTTP alebo HTTPS adresu na inej doméne. Pre obchod v podpriečinku uveďte celý zdroj od koreňa domény, napríklad `/obchod/stara-stranka`.

Zdroj bez parametrov sa použije na všetky požiadavky s rovnakou cestou. Zdroj s parametrami má prednosť pri zhode vrátane poradia parametrov. Koncová lomka a veľkosť písmen v ceste sa rozlišujú. Parametre a kotva zadané v cieli sa použijú v hlavičke `Location`. Zoskupenie rozlišuje celé zadané cieľové URL vrátane parametrov a kotvy.

Voľba **Preniesť parametre z pôvodnej URL** je predvolene vypnutá. Keď ju zapnete, návšteva `/stara-stranka?utm_source=reklama&gclid=123` pri cieli `/nova-stranka?utm_source=archiv#popis` dostane adresu `/nova-stranka?utm_source=archiv&gclid=123#popis`. Pri rovnakom názve sa použijú hodnoty z cieľa. Ak by adresa po spojení prekročila limit 4096 bajtov, modul použije zadaný cieľ.

## Cieľ z katalógu

Produkt vyhľadajte podľa názvu alebo SKU produktu či kombinácie. Pri SKU kombinácie sa vyberie jej produkt. Kategóriu alebo CMS stránku vyhľadajte podľa názvu. Výsledky sa načítavajú pre vybraný obchod a jazyk administrácie, prípadne pre predvolený jazyk obchodu.

Pravidlo si uloží typ a ID položky. Pri návšteve použije aktuálnu URL položky v príslušnom obchode a jazyku. Ak sa adresa položky zmení, pravidlo použije novú adresu. Pri deaktivovanej, odstránenej alebo inak nedostupnej položke pokračuje PrestaShop v bežnom spracovaní zdrojovej požiadavky. V zozname pravidiel sa taký cieľ označí ako nedostupný.

Ku katalógovému cieľu môžete pridať parametre alebo kotvu, napríklad `?utm_source=archiv#popis`. Parametre potrebné na smerovanie v PrestaShope majú prednosť. Naďalej môžete zapnúť aj prenos parametrov z pôvodnej URL.

## CSV

Na karte **Import a export** nahrajte súbor UTF-8. Podporované oddeľovače sú bodkočiarka, čiarka a tabulátor. Na tej istej karte nájdete vzor aj export všetkých pravidiel vrátane neaktívnych.

```csv
source;target;status;active;forward_query;target_type;target_id
/stara-stranka;/nova-stranka?utm_source=archiv&lang=sk;301;1;1;;
/stary-katalog;https://example.com/katalog?jazyk=sk;302;0;0;;
/stary-produkt;?utm_source=archiv;301;1;1;product;42
```

Stĺpce `source` a `target` sú povinné. Voliteľný `status` má predvolenú hodnotu 301 a voliteľný `active` hodnotu 1. Hodnota 0 označuje neaktívne pravidlo. Voliteľný stĺpec `forward_query` má predvolenú hodnotu 0. Hodnota 1 zapína prenos parametrov. Existujúce a opakované zdroje sa pri importe preskočia spolu s chybnými záznamami. Ak by nové pravidlá spoločne vytvorili slučku, import sa neuloží. Pri bežných reťazcoch zostávajú pravidlá uložené a administrácia ich označí.

Katalógový cieľ používa stĺpce `target_type` (`product`, `category` alebo `cms`) a `target_id`. Vtedy je hodnota v stĺpci `target` prázdna alebo obsahuje len pridané parametre či kotvu. Prázdny `target_type` alebo hodnota `url` označuje ručne zadanú URL. Pri importe do inej inštalácie skontrolujte, či katalógové ID zodpovedajú tým istým položkám.

Limit modulu je 10 000 pravidiel na obchod a 5 MB na jeden import. Hosting môže uplatniť nižší limit nahrávania. Väčšie súbory je možné rozdeliť so zachovaním hlavičky v každej časti.

## Rozsah a odinštalovanie

Modul používa hook `actionDispatcherBefore` pre požiadavky GET a HEAD z verejnej časti, ktoré spracuje PrestaShop. Kontrola reťazcov a slučiek pracuje s aktívnymi pravidlami zvoleného obchodu. Presmerovania vykonávané mimo modulu, napríklad na webovom serveri, CDN alebo v iných moduloch, sa spravujú na mieste ich vzniku.

Pravidlá sa ukladajú do samostatných súborov v `var/psurlredirects/`. PHP potrebuje zápis do tohto priečinka. Modul nevytvára databázové tabuľky ani migrácie a neupravuje jadro alebo `.htaccess` obchodu. Samotnú inštaláciu a registráciu hooku eviduje PrestaShop štandardným spôsobom.

Odinštalovanie v Správcovi modulov vypne všetky presmerovania modulu. Pravidlá ostanú v uvedenom priečinku a po opätovnej inštalácii sa znova použijú. Ak chcete odstrániť aj uložené pravidlá, po odinštalovaní odstráňte priečinok `var/psurlredirects/`. Na prenos pravidiel medzi inštaláciami použite CSV export a import vo vybranom obchode.
