# ORM (Mapeo Objeto-Relacional)

> Documentación de desarrollo de OFW 10.0 (`10.x-dev`), todavía sin publicar. La migración de tipos de campo está pendiente.

Osumi Framework incluye un ORM ligero que mapea clases PHP a tablas de bases de datos mediante atributos PHP. Todos los modelos deben extender la clase `OModel`.

---

## Definición de un Modelo

Los modelos se almacenan en `src/Model/`. El framework infiere automáticamente el nombre de la tabla a partir del nombre de la clase mediante snake_case (por ejemplo, la clase `ProductCategory` se mapea a la tabla `product_category`).

Los modelos pueden organizarse recursivamente en espacios de nombres bajo `src/Model/`. En OFW 10 en desarrollo, utiliza preferentemente `#[OTable(name: 'physical_table')]` para declarar el nombre físico. Se mantiene la compatibilidad con `protected static function getTableName(): string`; si ambos especifican un nombre, deben coincidir exactamente. Las lecturas y escrituras del ORM usan ese nombre efectivo.

### Campos Obligatorios

Para que un modelo sea válido, **debe** definir los siguientes atributos:

- **Al menos un `#[OPK]`**: Define la Clave Primaria (admite claves compuestas).
- **Exactamente un `#[OCreatedAt]`**: Almacena automáticamente la marca de tiempo de creación.
- **Exactamente un `#[OUpdatedAt]`**: Se actualiza automáticamente con cada modificación.

### Modelo de ejemplo

```php
<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Model;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

class User extends OModel {
  #[OPK(comment: 'ID único')]
  public ?int $id = null;

  #[OField(max: 100, nullable: false)]
  public ?string $name = null;

  #[OCreatedAt(comment: 'Fecha de creación')]
  public ?string $created_at = null;

  #[OUpdatedAt(comment: 'Última actualización')]
  public ?string $updated_at = null;
}

```

---

## Atributos principales

| Atributo        | Descripción                                                                                                                                                                |
| --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `#[OPK]`        | Clave principal. Se puede usar en varios campos para claves compuestas. El valor predeterminado es autoincremental; de lo contrario, agregue el valor `incr` como `false`. |
| `#[OField]`     | Columna estándar. Admite `max`, `nullable` y `ref`.                                                                                                                        |
| `#[OCreatedAt]` | Campo obligatorio para el seguimiento de la creación de registros.                                                                                                         |
| `#[OUpdatedAt]` | Campo obligatorio para el seguimiento de la actualización de registros.                                                                                                    |

> **Nota sobre `ref**`: El parámetro `ref`(p. ej.,`ref: 'user.id'`) se utiliza para definir claves foráneas en la sentencia SQL generada (CREATE TABLE), pero no activa la carga automática de objetos.

---

## Trabajando con datos

### Búsqueda de registros

Recuperación de datos mediante métodos estáticos:

- **`where(array $criteria)`**: Devuelve una matriz de objetos que cumplen los criterios.
- **`findOne(array $criteria)`**: Devuelve un solo objeto o `null`.

```php
  $user = User::where(['id' => 1]);
  if (!is_null($user)) {
    echo "User ".$user->name." found";
  }
```

### Caché de resultados

El ORM puede almacenar los resultados de las consultas
realizadas mediante `findOne()`, `where()` y `all()`.

Esta caché está habilitada por defecto, es local al
proceso PHP y tiene límites configurables.

Los resultados se convierten en nuevas instancias
de los modelos en cada recuperación.

Para realizar una consulta sin utilizar ni alimentar
la caché:

```php
$user = User::findOneFresh(['id' => 1]);

$users = User::where(
    ['active' => true],
    ['cache' => false]
);

$users = User::all(['cache' => false]);
```

Estas consultas también invalidan los resultados
previamente almacenados en la caché.

Es posible realizar una invalidación explícita:

```php
use Osumi\OsumiFramework\ORM\OModel;

OModel::invalidateResultsCache();
```

La caché se invalida al detectar cambios de conexión,
contexto del framework u objeto de configuración.

Las operaciones de escritura del ORM también invalidan
los resultados almacenados.

Cuando el ORM detecta una transacción activa, no utiliza
ni alimenta la caché.

Las escrituras realizadas mediante SQL directo, otras
conexiones u otros procesos pueden requerir una
invalidación explícita o una consulta sin caché.

La caché no implementa sincronización entre procesos.
Las consultas sin caché siguen respetando el nivel de
aislamiento de la transacción de la base de datos.

Para aplicaciones que requieran deshabilitar esta
funcionalidad globalmente, se puede establecer
`orm.results_cache_enabled` a `false`.

Deshabilitar la caché de resultados no deshabilita la
caché de metadatos de los modelos.

### Transacciones compartidas y bloqueo explícito (S04, OFW 10 en desarrollo)

`ODB::transaction(callable $callback): mixed` coordina una transacción
sobre la conexión PDO predeterminada registrada. Todos los modelos ORM
que la utilizan comparten la misma transacción de base de datos.
El callback recibe el PDO y se devuelve su resultado (incluso false
o null) tras confirmar la transacción. Lanza una excepción si un fallo
debe provocar rollback.

```php
<?php

declare(strict_types=1);

use Osumi\OsumiFramework\ORM\ODB;

$user = ODB::transaction(static function (\PDO $pdo): User {
    $user = User::findOneForUpdate(['id' => 42]);
    if ($user === null) {
        throw new \RuntimeException('User not found.');
    }

    $user->name = 'Updated name';
    if (!$user->save()) {
        throw new \RuntimeException('User update failed.');
    }

    return $user;
});
```

- Las llamadas anidadas utilizan el mismo PDO; solo el ámbito exterior
  finaliza la transacción. Un fallo que salga de un callback anidado
  marca toda la transacción como rollback-only aunque se capture fuera.
  No hay savepoints.
- `ODB::getInstance(): PDO` devuelve el PDO predeterminado;
  `ODB::inTransaction(): bool` consulta su estado. La API gestionada
  no adopta una transacción PDO externa ya activa. La aplicación
  conserva su propiedad y debe finalizarla.
- No confirmes/reviertas manualmente ni cambies el contexto de conexión
  dentro de un ámbito gestionado. Los cambios detectados u otras
  conexiones impiden el commit. El SQL con commit implícito queda
  fuera del contrato.
- Si falla el callback, el propietario intenta rollback si sigue activa.
  `Osumi\OsumiFramework\Exceptions\OTransactionException` indica
  fallos de coordinación; `getPrevious()` conserva la causa cuando
  existe y `getRollbackFailure()` el fallo adicional de limpieza.
  Una excepción no garantiza un resultado concreto en la base de datos.
- Las lecturas con bloqueo requieren una transacción activa en el PDO
  predeterminado. Usa `findOneForUpdate()`,
  `where($conditions, ['for_update' => true])` o
  `all(['for_update' => true])`. La opción debe ser booleana.
  Ejecutan SELECT FOR UPDATE, invalidan resultados y nunca utilizan ni
  alimentan la caché, incluso con cache true. El motor de base de datos
  determina la granularidad y duración reales de los bloqueos.
- El ámbito gestionado exterior invalida S15 antes de comenzar y al
  salir, incluso si solo ejecuta SQL directo. Las transacciones PDO
  externas que empiezan y terminan sin participación ORM siguen siendo
  invisibles; invalida explícitamente en sus límites. Las lecturas
  frescas respetan el aislamiento de la transacción.
- Los refrescos de S03 utilizan el mismo PDO. El rollback SQL no restaura
  las instancias PHP; descarta o recarga las afectadas. Una excepción
  capturada enteramente en el callback propietario no implica rollback.

Consulta la [aceptación S04](../../validation/ofw10-s04-orm-transactions-and-locking.md)
para las garantías de propiedad, caché, errores y límites.

### Guardado y actualización

Usa `create()` para nuevos registros y `from()` para datos de un registro persistido con clave primaria completa. `save()` inserta modelos nuevos o actualiza los campos ordinarios modificados de modelos persistidos; si no hay cambios, no ejecuta un UPDATE.

```php
$user = new User();
$user->name = 'New User';
$user->save(); // Realiza una INSERT

$user = User::findOne(['id' => 1]);
$user->name = 'New name';
$user->save(); // Realiza una UPDATE

```

### Validación

El framework llama a `validate()` durante el proceso `save()`. Si un valor excede la longitud `max` o es `null` cuando no está permitido, se genera una **Exception**.

---

### Campos DECIMAL exactos

Para valores que no deben pasar por representación de punto flotante, como importes monetarios, porcentajes o cantidades de precisión fija, utilice `OField::DECIMAL`.

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false,
	comment: 'Importe'
)]
public ?string $amount = null;
```

Los campos `DECIMAL` se representan siempre mediante `?string`, nunca mediante `?float`.

El ORM acepta `.` y `,` como separadores decimales de entrada y normaliza el valor a `.` y escala fija:

```php
$model->amount = '12,5';
$model->save();

// $model->amount === '12.50'
```

No se realizan redondeos automáticos. Si un valor supera la precisión o la escala configurada, el ORM genera un error.

Las condiciones de consulta siguen las mismas reglas:

```php
Payment::where([
	'amount' => '12,5'
]);
```

se normaliza internamente a `"12.50"`, mientras que:

```php
Payment::where([
	'amount' => 12.5
]);
```

es inválido porque un `float` no puede utilizarse para un campo `DECIMAL`.

Los campos `DECIMAL` no pueden utilizarse como claves primarias.

### Campos DATE y DATETIME

Desde Osumi Framework 9.12, los tipos SQL `DATE` y `DATETIME` están representados de forma independiente.

Un campo SQL `DATE` utiliza `OField::DATE` y una propiedad PHP `?string`:

```php
#[OField(
	type: OField::DATE,
	nullable: false
)]
public ?string $event_date = null;
```

Su formato canónico es:

```text
Y-m-d
```

por ejemplo:

```text
2026-10-14
```

Un campo SQL `DATETIME` utiliza `OField::DATETIME`:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false
)]
public ?string $processed_at = null;
```

Su formato canónico es:

```text
Y-m-d H:i:s
```

por ejemplo:

```text
2026-10-14 15:30:45
```

El ORM valida estrictamente los valores temporales. Fechas inexistentes como `2026-02-30` o horas inválidas no son aceptadas.

Los atributos automáticos `#[OCreatedAt]`, `#[OUpdatedAt]` y `#[ODeletedAt]` utilizan internamente `DATETIME`.

Desde Osumi Framework 9.12.1, los campos `DATETIME` pueden utilizar `OField::CURRENT_TIMESTAMP` como valor por defecto dinámico:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	default: OField::CURRENT_TIMESTAMP
)]
public ?string $joined_at = null;
```

Al generar el esquema SQL, esta definición produce:

```sql
`joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
```

En nuevos modelos, el ORM resuelve `OField::CURRENT_TIMESTAMP` al timestamp actual en formato `Y-m-d H:i:s` cuando se aplican los valores por defecto.

`OField::CURRENT_TIMESTAMP` solo puede utilizarse con campos `OField::DATETIME`. Un string literal con el contenido `CURRENT_TIMESTAMP` sigue siendo un valor de texto normal y no se interpreta como una expresión SQL.

`generateModelFromDB` reconoce tanto `CURRENT_TIMESTAMP` como `CURRENT_TIMESTAMP()` en columnas `DATETIME` y genera `default: OField::CURRENT_TIMESTAMP`. Otras expresiones SQL dinámicas continúan rechazándose.

El método `get()` puede aplicar una máscara de formato a ambos tipos:

```php
$model->get(
	'event_date',
	'd/m/Y'
);

$model->get(
	'processed_at',
	'd/m/Y H:i'
);
```

El pipe `date` de las plantillas también admite ambos formatos. Sin máscara explícita:

- un `DATE` utiliza `d/m/Y`;
- un `DATETIME` utiliza `d/m/Y H:i:s`.

### Precisión de los campos DATETIME

Desde Osumi Framework 10, los campos `DATETIME` admiten
entre 0 y 6 dígitos fraccionarios.

Los ejemplos anteriores corresponden a la precisión
predeterminada de 0.

Es posible declarar una precisión explícita por campo:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	timestamp_precision: 6
)]
public ?string $processed_at = null;
```

También se puede sobrescribir la precisión de los timestamps
automáticos:

```php
#[OCreatedAt(timestamp_precision: 3)]
public ?string $created_at = null;

#[OUpdatedAt(timestamp_precision: 6)]
public ?string $updated_at = null;

#[ODeletedAt]
public ?string $deleted_at = null;
```

En este ejemplo, `created_at` utiliza milisegundos,
`updated_at` utiliza microsegundos y `deleted_at` hereda
la configuración global del ORM.

Ejemplos de valores canónicos:

| Precisión | Valor                        |
| --------- | ---------------------------- |
| 0         | `2026-10-14 15:30:45`        |
| 3         | `2026-10-14 15:30:45.123`    |
| 6         | `2026-10-14 15:30:45.123456` |

Los timestamps generados automáticamente se truncan
a la precisión correspondiente, sin redondear.

Los valores proporcionados por la aplicación se normalizan
siempre que puedan representarse sin perder información.
Los valores no representables se rechazan.

`OField::CURRENT_TIMESTAMP` también respeta la precisión
declarada:

```php
#[OField(
	type: OField::DATETIME,
	nullable: false,
	default: OField::CURRENT_TIMESTAMP,
	timestamp_precision: 6
)]
public ?string $processed_at = null;
```

La definición SQL resultante es:

```sql
`processed_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
```

Los métodos de generación de modelos desde JSON y desde
una base de datos conservan la precisión temporal.

Para mostrar fracciones de segundo mediante `get()`,
se pueden utilizar las máscaras de formato de PHP:

```php
$model->get('processed_at', 'Y-m-d H:i:s.u');
```

La precisión temporal es independiente de la precisión y
escala de los campos DECIMAL.

**Importante:** activar una precisión superior requiere
columnas compatibles en la base de datos. El ORM no
modifica automáticamente las tablas existentes.

---

### Campos BIGINT

Las columnas SQL `BIGINT` con signo utilizan `OField::BIGINT` y propiedades PHP `?int`:

```php
#[OField(
	type: OField::BIGINT
)]
public ?int $external_id = null;
```

También pueden utilizarse como clave primaria:

```php
#[OPK(
	type: OField::BIGINT
)]
public ?int $id = null;
```

`BIGINT` requiere un entorno PHP de 64 bits.

### Tipos de campo SQL canónicos (OFW 10 en desarrollo)

| Tipo de campo                             | Propiedad PHP                                              | Tipo MariaDB                |
| ----------------------------------------- | ---------------------------------------------------------- | --------------------------- |
| `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT` | `?int`                                                     | Mismo tipo SQL              |
| `BIGINT`                                  | `?int` (con signo, PHP de 64 bits) / `?string` (sin signo) | `BIGINT`                    |
| `FLOAT`, `DOUBLE`                         | `?float`                                                   | `FLOAT`, `DOUBLE`           |
| `DECIMAL`                                 | `?string`                                                  | `DECIMAL(precision,scale)`  |
| `CHAR`, `VARCHAR`                         | `?string`                                                  | `CHAR(max)`, `VARCHAR(max)` |
| `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT`      | `?string`                                                  | Mismo tipo SQL              |
| `JSON`                                    | `?string`                                                  | `JSON`                      |
| `BOOL`                                    | `?bool`                                                    | `TINYINT(1)`                |
| `DATE`, `DATETIME`                        | `?string`                                                  | `DATE`, `DATETIME`          |
| `NUMBER` (legacy)                         | `?int`                                                     | `INT(11)`                   |
| `TEXT` (legacy)                           | `?string`                                                  | `VARCHAR(max)`              |

- Los tipos enteros canónicos validan sus rangos SQL con y sin signo. `unsigned: true` se admite en enteros canónicos, `FLOAT`, `DOUBLE` y `DECIMAL`, no en `NUMBER`, `BOOL` ni campos textuales. `INT UNSIGNED` requiere PHP de 64 bits. `BIGINT UNSIGNED` usa cadenas decimales exactas, también en identificadores generados y condiciones de consulta; su rango es de `0` a `18446744073709551615`. Nunca debe convertirse a `float` ni a un `int` fuera de rango.
- `FLOAT` y `DOUBLE` son aproximados; se rechazan valores no finitos y entradas distintas de cero que sufran subdesbordamiento a cero. MariaDB puede redondear `FLOAT` a binary32 al almacenarlo. `DECIMAL` es exacto y no realiza redondeo automático. Los campos numéricos sin signo rechazan negativos. La introspección no admite `ZEROFILL`.
- `CHAR` y `VARCHAR` usan cadenas UTF-8 válidas y cuentan puntos de código Unicode, no bytes ni grafemas. `CHAR` admite `max` de 1 a 255; `VARCHAR` requiere un `max` positivo, sujeto a los límites del servidor y de fila. PHP no añade ni elimina espacios ni normaliza Unicode; MariaDB puede eliminar los espacios finales al recuperar `CHAR`. La longitud y la codificación se validan durante la normalización (constructor, hidratación, condiciones y defaults), y antes de guardar asignaciones directas.
- `TINYTEXT`, `MEDIUMTEXT` y `LONGTEXT` usan cadenas UTF-8 válidas con límites intrínsecos en bytes de 255, 16777215 y 4294967295 respectivamente (sujetos a límites de PHP/plataforma y servidor). No dependen de `max`. No requieren mbstring.
- `OField::JSON` usa `?string` con un documento JSON válido, UTF-8 y ya codificado (validado mediante `json_validate()`, parámetro de profundidad 512). PHP `null` es SQL NULL; `'null'` es un documento JSON. No se codifica ni decodifica implícitamente. Se conservan bytes, espacios, claves duplicadas y representación numérica. La igualdad de documentos es binaria y la serialización conserva los documentos JSON como strings. Se aplica el límite intrínseco de LONGTEXT.
- Los tipos textuales con límite intrínseco en bytes y JSON no pueden ser claves primarias ni foráneas.
- `NUMBER` y `TEXT` son tipos de compatibilidad obsoletos. En este checkpoint `TEXT` sigue generando `VARCHAR(max)` y mantiene la validación antigua en bytes al guardar. No debe interpretarse aún como SQL `TEXT` nativo. La migración a la nomenclatura canónica se implementará al final del ciclo de desarrollo.

El autoincremento requiere un tipo entero y ningún default. `CHAR` y `VARCHAR` pueden ser claves primarias no autoincrementales; `DECIMAL` no puede ser clave primaria.

`generateModel`, `generateModelFrom` (JSON), `OBuild` y `generateModelFromDB` admiten los tipos numéricos canónicos, `CHAR`, `VARCHAR`, `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT` y `JSON` dentro de los contratos aceptados. SQL `TEXT` nativo y la migración de compatibilidad siguen pendientes. Los campos generados y gestionados explícitamente pueden representarse en modelos PHP generados, pero la generación de esquema SQL rechaza los modelos que los contienen; su DDL físico se define por separado.

### Columnas generadas y campos gestionados por la base de datos (S03)

Utiliza `#[OField(database_managed: true)]` para mapear una columna cuyo valor proporciona o controla la base de datos. Utiliza `generated: OField::VIRTUAL` o `generated: OField::STORED` para columnas calculadas; ambos modos implican `database_managed: true`. PERSISTENT de MariaDB se representa como STORED. Las expresiones y el DDL físico se mantienen en el SQL de la aplicación.

```php
#[OField(type: OField::DECIMAL, precision: 22, scale: 4, generated: OField::STORED)]
public ?string $stored_amount = null;

#[OField(type: OField::DATETIME, nullable: false, timestamp_precision: 6, database_managed: true)]
public ?string $managed_at = null;
```

- Las propiedades gestionadas usan el tipo escalar PHP nullable correspondiente al tipo ORM, incluso si la columna SQL es NOT NULL. No admiten readonly de PHP, defaults no nulos en PHP o en el ORM, atributos de clave primaria o timestamps automáticos. Los campos generados no pueden definir referencias de clave foránea; los campos ordinarios gestionados conservan las reglas de referencias soportadas.
- La creación no admite valores gestionados, ni siquiera null. La hidratación de registros existentes sí los admite; las modificaciones directas se rechazan al guardar/borrar. Se pueden leer y consultar mediante las reglas normales de sus tipos.
- Tras un INSERT, UPDATE efectivo o borrado lógico exitoso, el ORM lee los campos gestionados mediante la misma conexión PDO. Guardar sin cambios no escribe ni refresca implícitamente; el borrado físico restablece los valores gestionados a null.
- `refreshDatabaseManagedFields(): void` requiere un modelo persistido con clave primaria completa y sin modificar (los modelos sin campos gestionados no necesitan refresco). Evita e invalida la caché, lee únicamente los campos gestionados y actualiza su snapshot. No modifica campos ordinarios ni ediciones pendientes. Utiliza `findOneFresh()` para recargar el registro completo.
- Captura `Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException` si falla el refresco. `wasWriteExecuted()` es true si la escritura previa se ejecutó correctamente, false si falló un refresco explícito. No implica commit ni rollback. Un fallo tras escribir deja los valores gestionados no disponibles (null) y sincroniza el estado de la escritura; un fallo explícito conserva los valores anteriores. No repitas ciegamente una escritura ejecutada. El ORM no crea una transacción implícita para refrescar.
- Las lecturas proyectan solo los campos declarados, no SELECT \*. Se pueden omitir columnas físicas innecesarias en el modelo; las restricciones SQL ordinarias siguen aplicándose a las escrituras. Se rechazan condiciones o entradas con campos desconocidos.
- Las definiciones JSON de modelos usan `database_managed` booleano y `generated` con `"OField::VIRTUAL"`, `"OField::STORED"` o null. La introspección identifica modos de columnas generadas, no defaults gestionados por el negocio, triggers ni expresiones arbitrarias. No reconstruye expresiones. `toSQL()`/`generateModel` rechazan modelos con campos gestionados.
- Los componentes JSON de modelo/lista generados usan el pipe `scalar` para estos campos, conservando null, booleanos, números y strings exactos sin formatear ni reinterpretar marcadores de plantilla. El formateo de los campos ordinarios no cambia.

Consulta la [aceptación S03](../../validation/ofw10-s03-orm-database-managed-fields.md) para el alcance y las limitaciones.

---

### Metadatos de tabla, comentarios y collations (S06, OFW 10 en desarrollo)

`Osumi\OsumiFramework\ORM\OTable` es un atributo de clase opcional. No se hereda de clases padre y solo puede declararse una vez por modelo. Los parámetros `name`, `comment` y `collation` son opcionales; su ausencia conserva la inferencia de nombre, un comentario vacío y el valor DDL histórico respectivamente. Por ejemplo, sobre un modelo:

```php
#[OTable(name: 'catalog_items', comment: 'Catalog items', collation: 'utf8mb4_bin')]
```

- Los nombres físicos explícitos conservan mayúsculas y guiones bajos; la sintaxis soportada admite letras ASCII o guion bajo inicial, seguidos de letras ASCII, dígitos o guiones bajos. Se mantienen los overrides de `getTableName()`; se rechazan nombres contradictorios. La introspección conserva el nombre físico original aunque difiera del nombre de clase PHP y rechaza colisiones de nombres de clases.
- `comment` se admite en `OTable`, `OPK`, `OField` y los atributos de timestamps automáticos. Los metadatos ORM y la generación de PHP conservan los comentarios de forma independiente de la serialización DDL. `toSQL()` solo serializa el subconjunto seguro de MariaDB: UTF-8 válido, como máximo 2048 puntos de código Unicode para tablas y 1024 para columnas, sin caracteres Unicode suplementarios, barras inversas ni caracteres de control no soportados (se permiten TAB, LF y CR). Las comillas simples se duplican. Los comentarios incompatibles con el DDL se rechazan explícitamente, sin truncarlos ni modificarlos; utiliza DDL externo cuando sea necesario.
- Las collations de tabla y columna son declaraciones anulables. En tipos textuales soportados, el DDL utiliza la collation explícita de columna, después la de tabla y finalmente `utf8mb4_unicode_ci`. El DDL de tabla utiliza `utf8mb4`. Los nombres deben ajustarse a la sintaxis de identificadores en minúsculas `utf8mb4_...` soportada; no se comprueba su disponibilidad en un servidor MariaDB concreto.
- `OField` y `OPK` admiten collation explícita para CHAR, VARCHAR, TINYTEXT, MEDIUMTEXT y LONGTEXT canónicos y TEXT legacy (VARCHAR), respetando las restricciones de tipos existentes para claves primarias y foráneas. Los campos no textuales, los timestamps automáticos y JSON no admiten una collation de columna no nula. JSON conserva su contrato independiente de comparación binaria. No se añade normalización ni comparación en PHP; las comparaciones SQL ordinarias dependen de la base de datos.
- Las definiciones JSON de modelos admiten `table: { "name": "...", "comment": "...", "collation": "utf8mb4_bin" }` opcional y metadatos `comment`/`collation` de los campos en los atributos correspondientes. Los generadores conservan estas declaraciones. `generateModelFromDB` recupera los nombres físicos de tabla, los comentarios de tabla y columna y las collations físicas de **columnas** soportadas; rechaza metadatos de charset/collation ausentes o incompatibles en columnas textuales. Las collations físicas de columna se declaran explícitamente incluso cuando coinciden con la de tabla, porque no se puede recuperar la herencia original. La collation de tabla **todavía no se recupera mediante introspección** en este checkpoint.
- No se garantiza la reconstrucción general de esquemas. S03 sigue rechazando la generación DDL para campos gestionados. Las claves foráneas explícitas por nombre y compuestas, los metadatos de índices, CHECK arbitrarios y otras características de esquema quedan fuera de este checkpoint.

Consulta el [checkpoint de desarrollo C1.7b.3a](../../validation/ofw10-development-checkpoint-c17b3a.md) para conocer las pruebas, el trabajo pendiente y las limitaciones.

---

## Integración CLI

- **`generateModel`**: genera la estructura SQL a partir de los modelos, incluyendo `DECIMAL(precision,scale)`, `DATE`, `DATETIME` y `BIGINT`.
- **`generateModelFrom`**: genera modelos desde una definición JSON y admite `OField::DECIMAL`, `OField::DATE`, `OField::DATETIME` y `OField::BIGINT`.
- **`generateModelFromDB`**: interpreta columnas SQL `DECIMAL(p,s)`, `DATE`, `DATETIME` y `BIGINT`, conservando los tipos y metadatos soportados por el ORM.

---

## Mejores prácticas

- **Propiedades tipificadas**: Utilice propiedades tipificadas públicas que admitan valores nulos (p. ej., `public ?string $name = null`) para una inicialización limpia.
- **Valores predeterminados**: Siempre inicialice las propiedades con `null` para evitar errores de "propiedad no inicializada".
