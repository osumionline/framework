# Konfigurazio Erreferentzia

Dokumentu honek esparruan eskuragarri dauden konfigurazio aukera guztien zerrenda osoa eskaintzen du. Aukera bakoitza bere balio lehenetsiarekin eta azalpen labur batekin deskribatzen da.

| Aukeraren Izena      | Balio Lehenetsia     | Deskribapena                                                                         |
| -------------------- | -------------------- | ------------------------------------------------------------------------------------ |
| `name`               | `Osumi`              | Aplikazioaren izena.                                                                 |
| `environment`        | (kate hutsa)         | Ingurunearen izena (adibidez, `development`, `production`).                          |
| `log.level`          | `DEBUG`              | Onartutako erregistro-mailak: `ALL`, `DEBUG`, `INFO`, `ERROR`. |
| `log.max_file_size`  | `50`                 | Erregistro-fitxategi bakoitzaren gehienezko helburuko tamaina, MiB-tan (1.048.576 byte). |
| `log.max_num_files`  | `3`                  | Errotazioko historikoen kopurua; `1` balioak fitxategi bakarreko atxikipena aktibatzen du. |
| `use_session`        | `false`              | Saioak erabili ala ez.                                                               |
| `allow_cross_origin` | `true`               | Jatorri Anitzeko Baliabideen Partekatzea (CORS) baimendu ala ez.                     |
| `db.driver`          | `mysql`              | Datu-basearen kontrolatzailea (adibidez, `mysql`, `pgsql`).                          |
| `db.user`            | (kate hutsa)         | Datu-basearen erabiltzaile-izena.                                                    |
| `db.pass`            | (kate hutsa)         | Datu-basearen pasahitza.                                                             |
| `db.host`            | (kate hutsa)         | Datu-basearen ostalaria.                                                             |
| `db.name`            | (kate hutsa)         | Datu-basearen izena.                                                                 |
| `db.charset`         | `utf8mb4`            | Datu-basearen karaktere-multzoa.                                                     |
| `db.collate`         | `utf8mb4_unicode_ci` | Datu-basearen ordenazioa.                                                            |
| `urls.base`          | (kate hutsa)         | Aplikazioaren oinarrizko URLa.                                                       |
| `cookie_prefix`      | (kate hutsa)         | Cookien aurrizkia.                                                                   |
| `cookie_url`         | (kate hutsa)         | Cookien URLa.                                                                        |
| `error_pages.403`    | `null`               | 403 errore orriaren URLa.                                                            |
| `error_pages.404`    | `null`               | 404 errore orriaren URLa.                                                            |
| `error_pages.500`    | `null`               | 500 errore orriaren URLa.                                                            |
| `default_title`      | (kate hutsa)         | Aplikazioaren izenburu lehenetsia.                                                   |
| `admin_email`        | (kate hutsa)         | Administratzailearen helbide elektronikoa.                                           |
| `mailing_from`       | (kate hutsa)         | Mezu elektronikoak bidaltzeko erabilitako helbide elektronikoa.                      |
| `lang`               | `es`                 | Aplikazioaren hizkuntza lehenetsia.                                                  |
| `css_list`           | `[]`                 | Sartu beharreko CSS fitxategien zerrenda.                                            |
| `js_list`            | `[]`                 | Sartu beharreko JavaScript fitxategien zerrenda.                                     |
| `head_elements`      | `[]`                 | HTML elementuen zerrenda dokumentuaren <head>-ean injektatzeko (meta, link, script). |
| `libs`               | `[]`                 | Sartu beharreko liburutegien zerrenda.                                               |
| `extras`             | `[]`                 | Konfigurazio aukera gehigarriak.                                                     |

## Erregistroak eta atxikipena (OLog)

9.12.2 bertsiotik aurrera, OLog-ek `<log-izena>.log.lock` izeneko blokeo-fitxategi iraunkorra erabiltzen du erregistroen direktorio berean. Erregistro-bide bera erabiltzen duten idazle guztiek blokeo-protokolo bera errespetatu behar dute. Direktorioak blokeo-fitxategia sortzea eta irekitzea baimendu behar du, baita erregistroak idaztea, berrizendatzea eta ezabatzea ere. Ez ezabatu, berrizendatu edo moztu blokeo-fitxategia idazleak aktibo egon daitezkeen bitartean. Ez nahastu OLog-en aurreko bertsioetako idazleak edo protokoloa errespetatzen ez duten kanpoko errotazio-tresnak.

`log.max_num_files` 1 baino handiagoa denean, fitxategi aktiboaz gain gehienez kopuru horretako historiko zenbakituak gordetzen dira. `log.max_num_files = 1` ezarpenarekin, fitxategi aktiboa soilik gordetzen da, aurreko byteen amaierako zatia mantenduz; erregistrorik zaharrena moztuta gera daiteke. Gehienezko tamaina gainditzen duen mezu bakarra osorik gordetzen da. Blokeo-fitxategia ez da atxikipen-kopuruan sartzen.

`debug()`, `info()` eta `error()` metodoek `true` itzultzen dute eskatutako byte guztiak idatzi direla jakinarazten denean soilik. Iragazitako mezuak edo huts egindako/idazketa osatugabeak `false` itzultzen du (salbuespen bat hedatzen ez bada). Horrek ez du hutsegiteen aurreko iraunkortasuna, byte partzialen leheneratzea edo errotazio transakzionala bermatzen.
