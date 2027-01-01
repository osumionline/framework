# Osumi Framework – LLM Testuingurua (Guztia batean)

**Helburua**

Dokumentu honek **Osumi Framework 10.0 garapenean (`10.x-dev`; argitaratu gabe)** azaltzen edo harentzat kodea sortzen duten IA sistemetarako testuinguru trinko baina autoritarioa eskaintzen du.

Framework-aren portaera bat hemen dokumentatuta ez badago, ez asmatu.

## 0. Framework-aren identitatea

- **Izena:** Osumi Framework
- **Bertsioa:** 10.0 garapenean (`10.x-dev`; argitaratu gabe)
- **Hizkuntza:** PHP
- **Gutxieneko PHP bertsioa:** 8.5+
- **Tipatzea:** erabili `declare(strict_types=1);`

## 1. Filosofia

Framework-ak kode esplizitua, bizi-ziklo aurreikusgarria, arduren bereizketa, osagai txikiak, zerbitzu berrerabilgarriak, DTO tipatuak eta Middleware fase esplizituak lehenesten ditu.

## 2. Eskaeraren bizi-zikloa

Erantzun tradizionala:

```text
Eskaera → Routing → before → Osagaia → afterRender → Layout → afterResponse → HTTP
```

Streaming erantzuna:

```text
Eskaera → Routing → before → Osagaia/OStreamResponse → afterRender → afterResponse → DB konexioak itxi → Stream emisioa
```

Streaming erantzunek ez dute layout-ik erabiltzen eta ez dute byterik bidaltzen `afterRender` eta `afterResponse` amaitu aurretik.

## 3. Routing (`ORoute`)

Metodoak: `get()`, `post()`, `put()`, `delete()`, `view()`. Taldekatzea: `prefix()`, `layout()`, `group()`.

## 4. Middlewareak (`OMiddleware`)

Faseak: `PHASE_BEFORE`, `PHASE_AFTER_RENDER`, `PHASE_AFTER_RESPONSE`.

Emaitza-gakoak: `context`, `body`, `headers`, `status_code`, `stop`, `message`.

Streaming erantzunetan `body` itzultzea baliogabea da. Faseko datuek `$data['is_streaming_response']` eskaintzen dute.

## 5. `ORequest` eta DTOak

`ORequest`-ek parametro, goiburu, fitxategi eta Middleware testuingurua modu tipatuan eskaintzen du. DTOek `ODTO` hedatzen dute eta `#[ODTOField]` erabiltzen dute.

## 6. Osagaiak (`OComponent`)

`run()`-ek 0 parametro edo `ORequest`/`ODTO` parametro bakar ez-nullable bat izan dezake.

Txantiloi-erantzunek `void` erabil dezakete; streaming erantzunek `OStreamResponse` itzul dezakete. Txantiloirik gabeko osagai batek `OStreamResponse` esplizituki deklaratu behar du.

## 7. `OStreamResponse`

Stream irakurgarria, HTTP goiburuak, egoera-kodea, blokearen tamaina eta stream-aren jabetza biltzen ditu. Lehenetsitako blokearen tamaina 1 MiB da eta framework-ak stream-a automatikoki ixten du lehenespenez.

## 8. Txantiloiak, layout-ak eta zerbitzuak

Txantiloiak: `.php`, `.html`, `.json`, `.xml`. Pipeak: `date`, `number`, `string`, `plain`, `bool`.

Layout-ak ez dira `OStreamResponse` erantzunetan aplikatzen.

`OService` negozio/domeinu logika berrerabilgarrirako erabiltzen da.

## 9. ORM

Modeloek `OModel` hedatzen dute eta `#[OPK]`, `#[OField]`, `#[OCreatedAt]`, `#[OUpdatedAt]` eta `#[ODeletedAt]` bezalako atributuak erabiltzen dituzte.

SQL `DECIMAL(p,s)` eremu zehatzek `OField::DECIMAL` eta PHP `?string` propietateak erabiltzen dituzte; ez dira inoiz `float` gisa irudikatzen.

Adibidea:

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

`DECIMAL` arauak:

- Lehenetsitako precision: `10`.
- Lehenetsitako scale: `2`.
- Gehieneko precision: `65`.
- Gehieneko scale: `30`.
- Scale ezin da precision baino handiagoa izan.
- `.` eta `,` onartzen dira sarrerako bereizle hamartar gisa.
- Barneko irudikapenak beti `.` eta scale finkoa erabiltzen ditu.
- Ez dira `float`, `int`, notazio esponentziala edo milakoen bereizleak onartzen.
- ORM-ak ez du biribiltze automatikorik egiten.
- `DECIMAL` ezin da `#[OPK]` atributuan erabili.

SQL `DATE` eremuek `OField::DATE`, PHP `?string` propietateak eta `Y-m-d` formatu kanonikoa erabiltzen dituzte.

SQL `DATETIME` eremuek `OField::DATETIME`, PHP `?string` propietateak eta `Y-m-d H:i:s` formatu kanonikoa erabiltzen dituzte.

`DATE` eta `DATETIME` balioak modu zorrotzean balidatzen dira. Existitzen ez diren datak eta baliogabeko orduak baztertzen dira.

`#[OCreatedAt]`, `#[OUpdatedAt]` eta `#[ODeletedAt]` atributuek `DATETIME` erabiltzen dute barnean.

`OField::DATETIME` eremuek `default: OField::CURRENT_TIMESTAMP` erabil dezakete. ORM-ak balio hori dinamikoki `Y-m-d H:i:s` formatura bihurtzen du defaults aplikatzean, eta `toSQL()` metodoak komatxorik gabeko `DEFAULT CURRENT_TIMESTAMP` sortzen du. `OField::CURRENT_TIMESTAMP` ez da testu literal bat eta `DATETIME` eremuekin soilik erabil daiteke. `generateModelFromDB` tresnak `CURRENT_TIMESTAMP` eta `CURRENT_TIMESTAMP()` ezagutzen ditu `DATETIME` zutabeetarako; beste SQL adierazpen dinamikoek ez dute euskarririk.

SQL `BIGINT` sinatutako eremuek `OField::BIGINT` eta PHP `?int` propietateak erabiltzen dituzte. 64 biteko PHP ingurunea behar dute eta `#[OPK]` atributuan erabil daitezke, autoincrement motako lehen mailako gakoetan barne.

Garapen egoera: 9.12.2 da azken bertsio argitaratua. Modeloak modu errekurtsiboan aurkitzen dira eta taula fisiko eraginkorra `protected static function getTableName(): string` metodoarekin zehaztu daiteke. Denbora-zigilu automatikoek `orm.timestamp_precision` heredatzen dute (lehenetsia 0, 0–6 bitartean); DATETIME arruntek segundoen zehaztasuna dute, esplizituki aldatu ezean. Emaitzen cache mugatuak lehenespenez 128 sarrera eta sarrerako 65536 byte estimatu ditu; ez da erabiltzen transakzio aktiboetan eta `findOneFresh()`, `where()`/`all()` metodoak `['cache' => false]` aukerarekin eta `OModel::invalidateResultsCache()` eskaintzen ditu.

- Zenbaki osoen mota kanonikoek SQLko tarte sinatuak eta sinatu gabeak balidatzen dituzte. `unsigned: true` zenbaki oso kanonikoek, `FLOAT`, `DOUBLE` eta `DECIMAL` motek onartzen dute; `NUMBER`, `BOOL` eta testu-eremuek ez. `INT UNSIGNED` motak 64 biteko PHP behar du. `BIGINT UNSIGNED` motak kate hamartar zehatzak erabiltzen ditu, sortutako identifikatzaileetan eta kontsulta-baldintzetan ere; tartea `0` eta `18446744073709551615` artekoa da. Ez bihurtu `float` motara edo tartetik kanpoko `int` batera.
- `FLOAT` eta `DOUBLE` gutxi gorabeherakoak dira; balio ez-finituak eta zerora azpigainezkatzen diren balio ez-nuluak baztertzen dira. MariaDBk `FLOAT` binary32 zehaztasunera biribil dezake gordetzean. `DECIMAL` zehatza da, biribiltze automatikorik gabe. Sinatu gabeko zenbakizko eremuek balio negatiboak baztertzen dituzte. Introspekzioak ez du `ZEROFILL` onartzen.
- `CHAR` eta `VARCHAR` motek UTF-8 kate baliozkoak erabiltzen dituzte eta Unicode kode-puntuak zenbatzen dituzte, ez byteak edo grafemak. `CHAR` motak 1 eta 255 arteko `max` onartzen du; `VARCHAR` motak `max` positiboa behar du, zerbitzariaren eta errenkadaren mugen barruan. PHPk ez du espaziorik gehitu edo kentzen, ezta Unicode normalizatzen ere; MariaDBk amaierako espazioak ken ditzake `CHAR` berreskuratzean. Luzera eta kodeketa normalizazioan (eraikitzailea, hidratazioa, baldintzak eta balio lehenetsiak) eta zuzeneko esleipenak gorde aurretik balidatzen dira.
- `NUMBER` eta `TEXT` bateragarritasunerako mota zaharkituak dira. Checkpoint honetan `TEXT` motak oraindik `VARCHAR(max)` sortzen du eta gordetzean byteen araberako balidazio zaharra mantentzen du. Ez da oraindik SQL `TEXT` mota natiboa. Izen kanonikoetarako migrazioa garapen-zikloaren amaieran ezarriko da.

Autoinkrementuak zenbaki osoaren mota eta balio lehenetsirik eza eskatzen ditu. `CHAR` eta `VARCHAR` autoinkrementurik gabeko lehen mailako gakoak izan daitezke; `DECIMAL` ezin da lehen mailako gakoa izan.

`generateModel`, `generateModelFrom` (JSON), `OBuild` eta `generateModelFromDB` tresnek zenbakizko mota kanonikoak, CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT, LONGTEXT eta JSON onartzen dituzte, onartutako kontratuen barruan. JSON UTF-8 dokumentu kodetu baliozkoa da; PHPko null SQL NULL da, eta 'null' JSON dokumentua. SQL TEXT natiboa eta bateragarritasunerako izenen migrazioa egiteke daude. Sortutako eta datu-baseak kudeatutako eremuak PHP modeloetan adieraz daitezke, baina haiek dituzten modeloen DDL kanpoko SQL bidez definitu behar da (S03).

S06 (bere esparruan onartuta, C1.7): aukerako `Osumi\OsumiFramework\ORM\OTable(name: null, comment: '', collation: null, indexes: [], foreign_keys: [])` klase-atributuak taularen metadatu fisikoak adierazten ditu. Ez da heredatzen; deklarazio bakarra modelo bakoitzean. Bateragarritasunerako `getTableName()` metodoarekin batera erabil daiteke izen esplizituak berdinak badira. Onartutako identifikatzaileek maiuskulak/minuskulak eta azpimarrak gordetzen dituzte. OTable, OPK, OField eta timestamp atributuek iruzkinak onartzen dituzte. DDL iruzkin seguruek UTF-8 baliozkoa, gehienez 2048 Unicode kode-puntu (taula) edo 1024 (zutabea) behar dituzte; karaktere osagarriak, alderantzizko barrak eta onartu gabeko kontrol-karaktereak baztertzen dira; TAB/LF/CR onartzen dira eta komatxo bakunak bikoizten dira. Adierazi ezin den DDLrako kanpoko SQL erabili. OTable, OField eta OPK atributuek aukerako utf8mb4 collation izen minuskulak onartzen dituzte (balidazio sintaktikoa, ez zerbitzariko erabilgarritasuna). Testu-zutabeen collation eraginkorra: zutabearena, taularena eta utf8mb4_unicode_ci, ordena horretan; metadatuek deklaratutako null gordetzen dute. CHAR/VARCHAR/TINYTEXT/MEDIUMTEXT/LONGTEXT eta bateragarritasunerako TEXT onartzen dira, lehendik dauden gako-murrizketekin. JSONek berdintasun bitarra mantentzen du, eta JSON, testuz kanpoko motek eta timestamp automatikoek ez dute null ez den collation baliorik onartzen. Ez da PHPko collation konparaziorik edo normalizaziorik gehitzen. Indizeak name, columns (izen fisiko ordenatuak) eta unique (booleanoa) dituzten definizio-zerrendak dira: BTREE indize arruntak/bakarrak, goranzkoak eta zutabe osoetakoak. Kanpo-gakoek name, columns, referenced_table, referenced_columns eta aukerako on_delete/on_update (NO ACTION lehenespenez) dituzte; NO ACTION, RESTRICT, CASCADE eta SET NULL onartzen dira. SET NULL ekintzak PK ez diren zutabe nullable-ak behar ditu. Tokiko PK edo indize baten hasierako zutabeek FKren ordena bete behar dute; sortutako tokiko zutabeak eta ref zaharrarekiko gainjartzea baztertzen dira. JSON modelo-definizioek taularen aukerako name/comment/collation/indexes/foreign_keys eta dagozkion eremuen iruzkinak/collation-ak gordetzen dituzte. Introspekzioak taula/zutabeen collation fisikoak (ez jatorrizko herentzia), onartutako indizeak eta eskema bereko kanpo-gako taldekatuek dituzten metadatuak gordetzen ditu; adierazi ezin diren metadatuak baztertzen ditu. Izen-talkarik gabeko zutabe bakarreko alderantzizko erlazio anbiguotasunik gabeek bakarrik sortzen dituzte helper-ak; gurasoaren identitatea null bada, emaitza hutsa itzultzen da. Bateragarriak diren ref zaharrak mantentzen dira. DDL replay natiboak onartutako metadatuak balidatzen ditu, salbuespen ezagun batekin: jatorrizko sei created_at/updated_at NOT NULL zutabeak nullable gisa birsortzen dira. 10.0 argitaratu aurretik berrikusi beharrekoa; ez da eskema osoaren berreraikuntza, CHECK/SQL adierazpen arbitrarioen edo eskemen arteko FKren euskarririk bermatzen. S03ko kudeatutako modeloek kanpoko DDL behar dute. Ikusi docs/validation/ofw10-s06-orm-schema-metadata.md.

`where()` eta `count()` baldintzak ere eremuaren ORM motaren arabera balidatu eta normalizatzen dira.

## 10. CLI eta migrazioak

Aplikazio CLIa: `php of <zeregina>`.

Migrazio CLIa: `php vendor/bin/ofw-migrate --help`.

Migrazioen egoera autoritatiboa proiektuaren erroko `.ofw-migrations.json` fitxategian gordetzen da eta aplikazioarekin batera bertsionatu behar da.

9.12 baino lehen sortutako proiektuekin bateragarritasuna mantentzeko, `.ofw-migrations.json` existitzen ez denean runner-ak `ofw/tmp/state.json` irakur dezake.

## 11. Filter legacy-ak

Filterrak 9.9 aurreko kontzeptuak dira eta ez dira egungo runtime APIaren parte. Kode berriak Middlewareak erabili behar ditu.

## 12. Konbentzioak

Erabili `declare(strict_types=1);`, mota esplizituak, propietate tipatuak, PHPDoc osoa metodoetan, `::class`, `OMiddleware::PHASE_*` eta `null` kudeaketa esplizitua.

## 13. Erregistroak (`OLog`)

OLog-ek `debug()`, `info()` eta `error()` metodoak eskaintzen ditu, emaitza boolearrarekin. Mailak `ALL`, `DEBUG`, `INFO`, `ERROR` dira; iragazitako mezuek `false` itzultzen dute. 9.12.2 bertsiotik aurrera, `<log-izena>.log.lock` blokeo-fitxategi egonkorrak existentzia- eta tamaina-egiaztapenak, errotazioa eta idazketa osoa babesten ditu. Ez ezabatu edo berrizendatu idazleak aktibo dauden bitartean. Idazketa partzialek `false` itzultzen dute; hutsegiteak ez dira transakzionalak eta emaitza arrakastatsuak ez du hutsegiteen aurreko iraunkortasuna bermatzen. `log.max_num_files = 1` ezarpenarekin atxikipena byteka egiten da fitxategi aktibo bakarrean; balio handiagoek aktiboaz gain zenbatutako historiko kopurua adierazten dute.
