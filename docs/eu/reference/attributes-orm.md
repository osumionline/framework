# ORM Atributuen Erreferentzia

> OFW 10.0 garapeneko dokumentazioa (`10.x-dev`), oraindik argitaratu gabea. Eremu moten migrazioa egiteke dago.

Osumi Framework-en, datu-baseen mapaketak PHP Atributuak erabiliz definitzen dira modelo klaseko propietateetan. Dokumentu honek eskuragarri dauden atributu guztiak, haien parametroak eta espero diren portaerak zehazten ditu.

---

## `#[OPK]`

Lehen Mailako Gako eremu bat definitzen du. Modelo guztiek gutxienez bat izan behar dute.

| Parametroa | Mota     | Lehenetsia       | Deskribapena                                              |
| :--------- | :------- | :--------------- | --------------------------------------------------------- |
| `type`     | `string` | `OField::INT` | Datu mota (ikus beheko Motak).                            |
| `incr`     | `bool`   | `true`           | Eremua auto-inkrementala den ala ez.                      |
| `comment`  | `string` | `''`             | Datu-baseko zutabearen iruzkina.                          |
| `ref`      | `string` | `''`             | Atzerriko gako erreferentzia (formatua: `'table.field'`). |
| `nullable` | `bool`   | `false`           | Eremuak `null` balioak gorde ditzakeen ala ez.            |
| `default`  | `mixed`  | `null`           | Zutabearen balio lehenetsia.                              |
| `max` | `int` | `50` | Testuzko lehen mailako gakoen gehieneko luzera. |
| `unsigned` | `bool` | `false` | Onartutako zenbakizko eremua sinatu gabea den. |

---

## `#[OField]`

Datu-baseko zutabe estandar bat definitzen du.

| Parametroa  | Mota     | Lehenetsia | Deskribapena                                                                                                                                  |
| :---------- | :------- | :--------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `type`      | `?string` | `null`     | `null` bada, PHP propietatetik ondorioztatutako mota. |
| `nullable`  | `bool`   | `true`     | Eremuak `null` balioak gorde ditzakeen ala ez.                                                                                                |
| `default`   | `mixed`  | `null`     | Zutabearen balio lehenetsia.                                                                                                                  |
| `max`       | `int`    | `50`       | Gehieneko karaktere kopurua `CHAR`/`VARCHAR` motetan; legacy `TEXT` motak byteak erabiltzen ditu. |
| `comment`   | `string` | `''`       | Datu-baseko zutabearen iruzkina.                                                                                                              |
| `visible`   | `bool`   | `true`     | Eremua eredua serializatzean sartzen den ala ez.                                                                                              |
| `ref`       | `string` | `''`       | Atzerriko gako erreferentzia (formatua: `'table.field'`).                                                                                     |
| `precision` | `?int`   | `null`     | `DECIMAL` eremu baten guztizko zehaztasuna. `OField::DECIMAL` motarekin soilik da baliozkoa; zehazten ez bada, `10` erabiltzen da.            |
| `scale`     | `?int`   | `null`     | `DECIMAL` eremu baten zati hamartarreko digitu kopurua. `OField::DECIMAL` motarekin soilik da baliozkoa; zehazten ez bada, `2` erabiltzen da. |
| `timestamp_precision` | `?int` | `null` | DATETIMEren segundo-zatien zehaztasuna (0–6); `null` bada, 0. |
| `unsigned` | `bool` | `false` | Onartutako zenbakizko eremua sinatu gabea den. |

---

## Denborazko Atributuak

Atributu hauek denbora-zigilu automatikoa kudeatzen dute. Eredu bakoitzak `#[OCreatedAt]` bat eta `#[OUpdatedAt]` bat izan behar ditu.

### `#[OCreatedAt]`

Erregistro bat lehen aldiz sortzen denean automatikoki ezartzen da (INSERT).

- **Parametroa**: `comment` (string) - Zutabearen iruzkina.

### `#[OUpdatedAt]`

Erregistroa aldatzen den bakoitzean automatikoki eguneratzen da (UPDATE).

- **Parametroa**: `comment` (string) - Zutabearen iruzkina.

### `#[ODeletedAt]`

Ezabatze leunaren funtzionalitaterako erabiltzen da (erregistro bat noiz "kendu" den jarraipena egitea).

- **Parametroa**: `comment` (katea) - Zutabearen iruzkina.

Denbora-zigilu automatikoen atributuek `timestamp_precision` (`?int`, 0–6) ere onartzen dute. Zehaztu ezean, ORMaren denbora-zigiluen zehaztasun globala heredatzen dute.

---

## Datu motak (`OField` konstanteak)

| Eremu mota | PHP propietatea | MariaDB mota |
| --- | --- | --- |
| `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT` | `?int` | SQL mota bera |
| `BIGINT` | `?int` (sinatua, 64 biteko PHP) / `?string` (sinatu gabea) | `BIGINT` |
| `FLOAT`, `DOUBLE` | `?float` | `FLOAT`, `DOUBLE` |
| `DECIMAL` | `?string` | `DECIMAL(precision,scale)` |
| `CHAR`, `VARCHAR` | `?string` | `CHAR(max)`, `VARCHAR(max)` |
| `LONGTEXT` | `?string` | `LONGTEXT` |
| `BOOL` | `?bool` | `TINYINT(1)` |
| `DATE`, `DATETIME` | `?string` | `DATE`, `DATETIME` |
| `NUMBER` (legacy) | `?int` | `INT(11)` |
| `TEXT` (legacy) | `?string` | `VARCHAR(max)` |

- Zenbaki osoen mota kanonikoek SQLko tarte sinatuak eta sinatu gabeak balidatzen dituzte. `unsigned: true` zenbaki oso kanonikoek, `FLOAT`, `DOUBLE` eta `DECIMAL` motek onartzen dute; `NUMBER`, `BOOL` eta testu-eremuek ez. `INT UNSIGNED` motak 64 biteko PHP behar du. `BIGINT UNSIGNED` motak kate hamartar zehatzak erabiltzen ditu, sortutako identifikatzaileetan eta kontsulta-baldintzetan ere; tartea `0` eta `18446744073709551615` artekoa da. Ez bihurtu `float` motara edo tartetik kanpoko `int` batera.
- `FLOAT` eta `DOUBLE` gutxi gorabeherakoak dira; balio ez-finituak eta zerora azpigainezkatzen diren balio ez-nuluak baztertzen dira. MariaDBk `FLOAT` binary32 zehaztasunera biribil dezake gordetzean. `DECIMAL` zehatza da, biribiltze automatikorik gabe. Sinatu gabeko zenbakizko eremuek balio negatiboak baztertzen dituzte. Introspekzioak ez du `ZEROFILL` onartzen.
- `CHAR` eta `VARCHAR` motek UTF-8 kate baliozkoak erabiltzen dituzte eta Unicode kode-puntuak zenbatzen dituzte, ez byteak edo grafemak. `CHAR` motak 1 eta 255 arteko `max` onartzen du; `VARCHAR` motak `max` positiboa behar du, zerbitzariaren eta errenkadaren mugen barruan. PHPk ez du espaziorik gehitu edo kentzen, ezta Unicode normalizatzen ere; MariaDBk amaierako espazioak ken ditzake `CHAR` berreskuratzean. Luzera eta kodeketa normalizazioan (eraikitzailea, hidratazioa, baldintzak eta balio lehenetsiak) eta zuzeneko esleipenak gorde aurretik balidatzen dira.
- `NUMBER` eta `TEXT` bateragarritasunerako mota zaharkituak dira. Checkpoint honetan `TEXT` motak oraindik `VARCHAR(max)` sortzen du eta gordetzean byteen araberako balidazio zaharra mantentzen du. Ez da oraindik SQL `TEXT` mota natiboa. Izen kanonikoetarako migrazioa garapen-zikloaren amaieran ezarriko da.

Autoinkrementuak zenbaki osoaren mota eta balio lehenetsirik eza eskatzen ditu. `CHAR` eta `VARCHAR` autoinkrementurik gabeko lehen mailako gakoak izan daitezke; `DECIMAL` ezin da lehen mailako gakoa izan.

`generateModel` tresnak dagoeneko zenbakizko mota kanonikoak eta `CHAR`/`VARCHAR` sortzen ditu. `generateModelFrom` (JSON), `OBuild` eta `generateModelFromDB` tresnek zenbakizko mota kanonikoak eta `VARCHAR` onartzen dituzte; `CHAR` sortzea eta introspekzioa egiteke daude. `TINYTEXT`, `TEXT`, `MEDIUMTEXT` eta JSON moten euskarri natiboa ez dago osatuta.

### DECIMAL eremuak

`OField::DECIMAL` motak beti `?string` propietate bat erabili behar du. ORM-ak ez ditu `float` edo `int` balioak onartzen eremu hauetarako, bitarteko puntu mugikorreko bihurketak saihesteko.

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

Lehenetsitako precision `10` da eta lehenetsitako scale `2`. Precision baliozkoak `1` eta `65` artekoak dira; scale baliozkoak `0` eta `30` artekoak dira, eta scale ezin da inoiz precision baino handiagoa izan.

`.` eta `,` onartzen dira sarrerako bereizle hamartar gisa:

```text
"12"    → "12.00"
"12.5"  → "12.50"
"12,5"  → "12.50"
"-0,50" → "-0.50"
```

Barneko irudikapenak beti `.` erabiltzen du eta `scale`-k definitutako zati hamartarreko digitu kopuru zehatza mantentzen du.

Ez dira notazio zientifikoa, milakoen bereizleak edo biribiltzea behar duten balioak onartzen. Onartutakoa baino zati hamartar gehiago duen balio batek errorea sortzen du.

`precision` eta `scale` `OField::DECIMAL` motarekin soilik erabil daitezke. Beste edozein motarekin erabiltzeak modelo-definizioaren errorea sortzen du.

`OField::DECIMAL` ezin da `#[OPK]` atributuan erabili.

---

## Erabilera Adibidea

```php
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

class Product extends OModel {
    #[OPK(comment: 'Produktuaren ID bakarra')]
    public ?int $id = null;

    #[OField(type: OField::VARCHAR, max: 150, nullable: false, comment: 'Produktuaren izena')]
    public ?string $name = null;

    #[OField(type: OField::INT, ref: 'category.id', comment: 'Kategoriara esteka')]
    public ?int $id_category = null;

    #[OCreatedAt(comment: 'Sorkuntzaren denbora-zigilua')]
    public ?string $created_at = null;

    #[OUpdatedAt(comment: 'Azken eguneratzearen denbora-zigilua')]
    public ?string $updated_at = null;
}

```

---

## Balidazio Logika

`OModel` oinarrizko klaseak atributu hauek erabiltzen ditu `save()` prozesuan:

1. **Luzera eta kodeketa**: `CHAR`/`VARCHAR` mota kanonikoek UTF-8 kode-puntuak zenbatzen dituzte; legacy `TEXT` motak byteak erabiltzen jarraitzen du. Balio baliogabeak `save()` baino lehen bazter daitezke.
2. **Nullability**: Propietate bat `null` bada baina `nullable` `false` baliora ezartzen bada, salbuespen bat botatzen da.
3. **Lehen mailako giltza**: Gutxienez `#[OPK]` bat definituta dagoela ziurtatzen du jarraitu aurretik.
