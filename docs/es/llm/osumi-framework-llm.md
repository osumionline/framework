# Osumi Framework – Contexto LLM (Todo en uno)

**Propósito**

Este documento proporciona un contexto compacto pero autoritativo para sistemas de IA que expliquen o generen código para **Osumi Framework 10.0 en desarrollo (`10.x-dev`; sin publicar)**.

Cuando un comportamiento del framework no esté documentado aquí, no debe inventarse.

## 0. Identidad del framework

- **Nombre:** Osumi Framework
- **Versión:** 10.0 en desarrollo (`10.x-dev`; sin publicar)
- **Lenguaje:** PHP
- **PHP mínimo:** 8.5+
- **Tipado:** usar `declare(strict_types=1);`
- **Estilo:** explícito, predecible y fuertemente tipado siempre que sea posible

## 1. Filosofía

Osumi Framework prioriza código explícito, ciclo de vida predecible, separación clara de responsabilidades, componentes pequeños, servicios reutilizables, DTOs tipados, fases de Middleware explícitas y mínimo comportamiento oculto.

## 2. Ciclo de vida principal

Respuesta tradicional:

```text
Petición
↓
Routing
↓
before
↓
Componente / ORequest / DTO
↓
Renderizado
↓
afterRender
↓
Layout
↓
afterResponse
↓
Respuesta HTTP
```

Respuesta streaming:

```text
Petición
↓
Routing
↓
before
↓
Componente → OStreamResponse
↓
afterRender
↓
afterResponse
↓
Cerrar conexiones BD
↓
Cabeceras HTTP
↓
Stream por bloques
```

En streaming no se aplica layout y no se envía ningún byte antes de completar los Middlewares posteriores al componente.

404, 405 y OPTIONS quedan fuera del pipeline normal de Middleware de rutas encontradas.

## 3. Routing (`ORoute`)

Métodos: `get()`, `post()`, `put()`, `delete()`, `view()`.

Agrupación: `prefix()`, `layout()`, `group()`.

Los Middlewares se agrupan por fase y los grupos anidados los acumulan en orden global → grupo exterior → grupo interior → ruta.

## 4. Middlewares (`OMiddleware`)

Fases:

```php
OMiddleware::PHASE_BEFORE
OMiddleware::PHASE_AFTER_RENDER
OMiddleware::PHASE_AFTER_RESPONSE
```

Contrato:

```php
final class ExampleMiddleware {
	/**
	 * Handle a middleware execution phase.
	 *
	 * @param string $phase Current middleware phase.
	 * @param array<string, mixed> $data Current middleware pipeline data.
	 *
	 * @return array<string, mixed> Middleware result.
	 */
	public static function handle(
		string $phase,
		array $data
	): array {
		return [];
	}
}
```

Claves de resultado: `context`, `body`, `headers`, `status_code`, `stop`, `message`.

`body` solo puede reemplazar cuerpos materializados. En una respuesta streaming devolver `body` es inválido.

Datos de fase relevantes:

```php
$data['is_streaming_response']
$data['is_error']
$data['error_phase']
$data['error_status_code']
$data['error_message']
```

Durante `afterRender` y `afterResponse` de un `OStreamResponse`, `is_streaming_response` vale `true`. Los Middlewares pueden cambiar contexto, cabeceras y estado, o detener la respuesta antes de comenzar la emisión.

## 5. Petición (`ORequest`)

Acceso tipado a parámetros, cabeceras, archivos y contexto Middleware mediante `getMiddleware()` y `getMiddlewareValue()`.

## 6. DTOs (`ODTO`)

Los DTO extienden `ODTO` y usan `#[ODTOField]`. Pueden obtener valores desde petición, cabeceras o contexto Middleware. `middleware` y `middlewareProperty` deben definirse juntos y no hacen fallback a datos del cliente.

## 7. Componentes (`OComponent`)

Parámetros admitidos por `run()`:

```php
public function run(): void
public function run(ORequest $req): void
public function run(MyDTO $dto): void
```

También pueden devolver streaming:

```php
public function run(): OStreamResponse
public function run(ORequest $req): OStreamResponse
public function run(MyDTO $dto): OStreamResponse
```

Si un componente no tiene plantilla, `run()` debe declarar explícitamente `OStreamResponse` y devolverlo.

Un `OStreamResponse` no puede anidarse dentro de una plantilla ni convertirse a string.

## 8. `OStreamResponse`

`Osumi\OsumiFramework\Web\OStreamResponse` encapsula:

- un stream legible;
- `array<string, string>` de cabeceras;
- código HTTP, por defecto 200;
- tamaño de bloque, por defecto 1 MiB;
- propiedad/cierre automático del stream, por defecto `true`.

El framework valida recurso, legibilidad, cabeceras, estado y tamaño de bloque. Los streams administrados por el framework se cierran al terminar, descartarse o destruirse la respuesta.

## 9. Plantillas y pipes

Plantillas: `.php`, `.html`, `.json`, `.xml`.

Pipes: `date`, `number`, `string`, `plain`, `bool`, `scalar`.

## 10. Layouts

Los layouts envuelven respuestas tradicionales después de `afterRender`. Nunca se aplican a `OStreamResponse`.

## 11. Servicios (`OService`)

Usar para lógica de negocio/dominio reutilizable, operaciones de varios pasos e integraciones externas.

## 12. ORM (`OModel`)

Los modelos usan atributos como `#[OPK]`, `#[OField]`, `#[OCreatedAt]`, `#[OUpdatedAt]` y `#[ODeletedAt]`.

Los campos SQL `DECIMAL(p,s)` exactos se representan mediante `OField::DECIMAL` y propiedades PHP `?string`. Nunca deben representarse mediante `float`.

Ejemplo:

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

Reglas de `DECIMAL`:

- Precisión predeterminada: `10`.
- Escala predeterminada: `2`.
- Precisión máxima: `65`.
- Escala máxima: `30`.
- La escala no puede superar la precisión.
- Se aceptan `.` y `,` como separadores decimales de entrada.
- La representación interna siempre usa `.` y escala fija.
- No se admiten `float`, `int`, notación exponencial ni separadores de miles.
- El ORM no realiza redondeo automático.
- `DECIMAL` no puede utilizarse en `#[OPK]`.

Los campos SQL `DATE` usan `OField::DATE`, propiedades PHP `?string` y formato canónico `Y-m-d`.

Los campos SQL `DATETIME` usan `OField::DATETIME`, propiedades PHP `?string` y formato canónico `Y-m-d H:i:s`.

Los valores `DATE` y `DATETIME` se validan estrictamente. No se aceptan fechas u horas imposibles.

`#[OCreatedAt]`, `#[OUpdatedAt]` y `#[ODeletedAt]` utilizan internamente `DATETIME`.

Los campos `OField::DATETIME` pueden utilizar `default: OField::CURRENT_TIMESTAMP`. El ORM resuelve este valor dinámicamente a `Y-m-d H:i:s` al aplicar defaults y `toSQL()` lo genera como `DEFAULT CURRENT_TIMESTAMP` sin comillas. `OField::CURRENT_TIMESTAMP` no es un string literal y solo puede utilizarse con `DATETIME`. `generateModelFromDB` reconoce `CURRENT_TIMESTAMP` y `CURRENT_TIMESTAMP()` para columnas `DATETIME`; otras expresiones SQL dinámicas siguen rechazándose.

Los campos SQL `BIGINT` con signo usan `OField::BIGINT` y propiedades PHP `?int`. Requieren PHP de 64 bits y pueden utilizarse en `#[OPK]`, incluido autoincremento.

Estado de desarrollo: 9.12.2 es la última release. El descubrimiento de modelos es recursivo y la tabla física efectiva puede especificarse con `protected static function getTableName(): string`. Los timestamps automáticos heredan `orm.timestamp_precision` (por defecto 0, rango 0–6); los DATETIME ordinarios usan segundos salvo indicación explícita. La caché acotada de resultados admite por defecto 128 entradas y 65536 bytes estimados por entrada, se evita en transacciones activas y ofrece `findOneFresh()`, `where()`/`all()` con `['cache' => false]` y `OModel::invalidateResultsCache()`.

- Los tipos enteros canónicos validan sus rangos SQL con y sin signo. `unsigned: true` se admite en enteros canónicos, `FLOAT`, `DOUBLE` y `DECIMAL`, no en `NUMBER`, `BOOL` ni campos textuales. `INT UNSIGNED` requiere PHP de 64 bits. `BIGINT UNSIGNED` usa cadenas decimales exactas, también en identificadores generados y condiciones de consulta; su rango es de `0` a `18446744073709551615`. Nunca debe convertirse a `float` ni a un `int` fuera de rango.
- `FLOAT` y `DOUBLE` son aproximados; se rechazan valores no finitos y entradas distintas de cero que sufran subdesbordamiento a cero. MariaDB puede redondear `FLOAT` a binary32 al almacenarlo. `DECIMAL` es exacto y no realiza redondeo automático. Los campos numéricos sin signo rechazan negativos. La introspección no admite `ZEROFILL`.
- `CHAR` y `VARCHAR` usan cadenas UTF-8 válidas y cuentan puntos de código Unicode, no bytes ni grafemas. `CHAR` admite `max` de 1 a 255; `VARCHAR` requiere un `max` positivo, sujeto a los límites del servidor y de fila. PHP no añade ni elimina espacios ni normaliza Unicode; MariaDB puede eliminar los espacios finales al recuperar `CHAR`. La longitud y la codificación se validan durante la normalización (constructor, hidratación, condiciones y defaults), y antes de guardar asignaciones directas.
- `TINYTEXT`, `MEDIUMTEXT` y `LONGTEXT` usan cadenas UTF-8 válidas con límites intrínsecos en bytes de 255, 16777215 y 4294967295 respectivamente (sujetos a límites de PHP/plataforma y servidor). No dependen de `max`. No requieren mbstring.
- `OField::JSON` usa `?string` con un documento JSON válido, UTF-8 y ya codificado (validado mediante `json_validate()`, parámetro de profundidad 512). PHP `null` es SQL NULL; `'null'` es un documento JSON. No se codifica ni decodifica implícitamente. Se conservan bytes, espacios, claves duplicadas y representación numérica. La igualdad de documentos es binaria y la serialización conserva los documentos JSON como strings. Se aplica el límite intrínseco de LONGTEXT.
- Los tipos textuales con límite intrínseco en bytes y JSON no pueden ser claves primarias ni foráneas.
- `NUMBER` y `TEXT` son tipos de compatibilidad obsoletos. En este checkpoint `TEXT` sigue generando `VARCHAR(max)` y mantiene la validación antigua en bytes al guardar. No debe interpretarse aún como SQL `TEXT` nativo. La migración a la nomenclatura canónica se implementará al final del ciclo de desarrollo.

El autoincremento requiere un tipo entero y ningún default. `CHAR` y `VARCHAR` pueden ser claves primarias no autoincrementales; `DECIMAL` no puede ser clave primaria.

`generateModel`, `generateModelFrom` (JSON), `OBuild` y `generateModelFromDB` admiten los tipos numéricos canónicos, `CHAR`, `VARCHAR`, `TINYTEXT`, `MEDIUMTEXT`, `LONGTEXT` y `JSON` dentro de los contratos aceptados. SQL `TEXT` nativo y la migración de compatibilidad siguen pendientes. Los campos generados y gestionados explícitamente pueden representarse en modelos PHP generados, pero la generación de esquema SQL rechaza los modelos que los contienen; su DDL físico se define por separado.

S03: `OField(database_managed: true)` excluye un campo de las escrituras ORM; `generated: OField::VIRTUAL` / `OField::STORED` implica gestión. Usa propiedades públicas tipadas nullable, no readonly de PHP, sin defaults no nulos. Los campos gestionados no pueden ser atributos de clave primaria ni timestamp automático; los generados no pueden ser claves foráneas. La creación rechaza valores gestionados (incluso null), la hidratación persistida los admite; save/delete rechazan manipulaciones. Las lecturas proyectan solo campos declarados. INSERT/UPDATE efectivo/borrado lógico refrescan valores gestionados en la misma conexión; guardar sin cambios no refresca; el borrado físico los restablece a null. `refreshDatabaseManagedFields()` requiere identidad persistida sin modificar, evita/invalida la caché y actualiza únicamente estos valores, sin tocar ediciones ordinarias pendientes. `Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException::wasWriteExecuted()` distingue un fallo de refresco explícito de uno posterior a SQL exitoso (no garantiza commit). El fallo tras escribir restablece a null los valores gestionados; el fallo explícito conserva sus valores. No hay transacción implícita. Usa `findOneFresh()` para una recarga completa. Los modelos JSON admiten `database_managed` (booleano) y `generated` (string `"OField::VIRTUAL"` / `"OField::STORED"` o null). La introspección detecta modos generados sin conservar expresiones ni inferir la gestión ordinaria. `toSQL()`/`generateModel` rechazan modelos gestionados; el DDL permanece en SQL de aplicación. Los componentes JSON generados usan el pipe `scalar` para valores tipados exactos. S03 está aceptado dentro de su alcance; inmutabilidad, readonly de PHP y transacciones/bloqueo compartidos son asuntos distintos.

S04 (OFW 10 en desarrollo): `Osumi\OsumiFramework\ORM\ODB::transaction(callable): mixed` recibe el PDO predeterminado original en su callback (firma callable(PDO): T), lo comparte con todos los modelos ORM y devuelve el resultado tras commit. False/null son resultados normales; lanza para indicar fallo. Solo el ámbito exterior finaliza; los fallos que escapan de callbacks anidados marcan rollback-only aunque se capturen fuera; sin savepoints. `ODB::inTransaction()` consulta el PDO real predeterminado. No adopta transacciones PDO externas activas; no finalices manualmente una gestionada ni cambies el contexto de conexión ni uses SQL con commit implícito; las infracciones detectadas impiden commit. `Osumi\OsumiFramework\Exceptions\OTransactionException` conserva la causa disponible mediante getPrevious() y un fallo adicional de limpieza mediante getRollbackFailure(). No deduzcas commit/rollback de una excepción. `findOneForUpdate($conditions)`, `where($conditions, ['for_update' => true])` y `all(['for_update' => true])` requieren una transacción activa e invalidan/evitan S15, incluso con cache true. El ámbito gestionado exterior invalida S15 al entrar/salir, también con SQL directo exclusivamente. Las transacciones PDO externas sin participación ORM siguen requiriendo invalidación explícita/lectura fresca. Los fallos del refresco S03 que escapan del callback gestionado desencadenan la limpieza del propietario; un fallo anidado capturado impide commit; los errores capturados enteramente dentro del propietario pueden permitir commit. El rollback no restaura instancias PHP. Sin atomicidad multi-PDO, reintentos automáticos, bloqueo optimista, savepoints ni garantías del ciclo de vida de workers/conexiones. Consulta docs/validation/ofw10-s04-orm-transactions-and-locking.md.

S06 (aceptado dentro de su alcance, C1.7): el atributo de clase opcional `Osumi\OsumiFramework\ORM\OTable(name: null, comment: '', collation: null, indexes: [], foreign_keys: [])` declara metadatos físicos de tabla. No se hereda; una declaración por modelo. El método heredado de compatibilidad `getTableName()` puede coexistir si los nombres explícitos coinciden. Los identificadores admitidos conservan mayúsculas/minúsculas y guiones bajos. OTable, OPK, OField y los atributos de timestamp admiten comentarios; los metadatos de modelo se conservan independientemente del DDL. Los comentarios DDL seguros requieren UTF-8 válido, como máximo 2048 puntos de código Unicode (tabla) o 1024 (columna), sin caracteres suplementarios, barras inversas ni controles no admitidos; TAB/LF/CR se permiten y las comillas simples se duplican. El DDL no representable requiere SQL externo. OTable, OField y OPK admiten collations utf8mb4 opcionales en minúsculas (validación sintáctica, no disponibilidad en el servidor). La collation efectiva de las columnas textuales es la de columna, tabla o utf8mb4_unicode_ci, por ese orden; los metadatos conservan el null declarado. Se admiten CHAR/VARCHAR/TINYTEXT/MEDIUMTEXT/LONGTEXT y TEXT heredado, con las restricciones de claves existentes. JSON conserva igualdad binaria independiente; los tipos no textuales, JSON y timestamps automáticos no admiten collations no nulas. No se añade comparación por collation ni normalización en PHP. Los índices son listas ordenadas de definiciones con name, columns (nombres físicos ordenados) y unique (booleano); solo BTREE ordinarios/únicos, ascendentes y de columna completa. Las claves foráneas son listas con name, columns, referenced_table, referenced_columns y on_delete/on_update opcionales (NO ACTION por defecto); acciones admitidas NO ACTION, RESTRICT, CASCADE, SET NULL. SET NULL requiere columnas locales nullable que no sean PK. Las FK necesitan una PK/índice local de soporte con las columnas iniciales en orden, no admiten columnas locales generadas ni solapamiento con ref heredado. Las definiciones JSON preservan table.name/comment/collation/indexes/foreign_keys opcionales y los comentarios/collations de campos aplicables. La introspección conserva collations físicas de tabla y columna (no la herencia original), índices admitidos y FK agrupadas del mismo esquema; rechaza metadatos no representables. Solo las relaciones inversas no ambiguas de una columna sin colisiones de nombre generan helpers; una identidad padre null devuelve un resultado vacío. Los ref heredados compatibles se mantienen. El replay nativo valida los metadatos admitidos con una excepción conocida: seis columnas created_at/updated_at NOT NULL de origen se reproducen como nullable. Revisar antes de 10.0; no se garantiza reconstrucción completa ni soporte de CHECK/expresiones SQL arbitrarias o FK entre esquemas. S03 sigue requiriendo DDL externo en modelos gestionados. Consulta docs/validation/ofw10-s06-orm-schema-metadata.md.

Las condiciones de `where()` y `count()` también se validan y normalizan según el tipo ORM del campo.

## 13. CLI y migraciones

CLI de aplicación: `php of <tarea>`.

Migrador: `php vendor/bin/ofw-migrate --help`.

Opciones: `--from`, `--to`, `--dry-run`, `--force`, `--verbose`, `--no-interaction`, `--help`.

El estado autoritativo de migraciones se guarda en `.ofw-migrations.json` en la raíz del proyecto y debe versionarse con la aplicación.

Por compatibilidad con proyectos anteriores a 9.12, si `.ofw-migrations.json` no existe el runner puede leer `ofw/tmp/state.json`.

## 14. Filters legacy

Los Filters son anteriores a 9.9 y no forman parte de la API runtime actual. Código nuevo debe usar Middlewares. El migrador de 9.9 puede conservar lógica antigua mediante adaptadores.

## 15. Convenciones estrictas

Preferir `declare(strict_types=1);`, tipos explícitos, propiedades tipadas, PHPDoc completo en métodos, `::class`, `OMiddleware::PHASE_*`, gestión explícita de `null` y clases pequeñas.

## 16. No asumir

No inventar helpers, inyección automática en propiedades, carga automática de relaciones, serializadores ocultos, APIs legacy de Filter ni firmas de `run()` fuera de los contratos documentados.

## 17. Logging (`OLog`)

OLog ofrece `debug()`, `info()` y `error()` con retorno booleano. Los niveles son `ALL`, `DEBUG`, `INFO`, `ERROR`; los mensajes filtrados devuelven `false`. Desde 9.12.2, el archivo estable `<nombre-log>.log.lock` protege las comprobaciones de existencia y tamaño, la rotación y la escritura completa. No debe eliminarse ni renombrarse mientras existan escritores activos. Una escritura parcial devuelve `false`; los fallos no son transaccionales y un resultado exitoso no garantiza persistencia ante caídas. Con `log.max_num_files = 1` la retención es por bytes en un único archivo activo; valores superiores indican el número de históricos numerados además del activo.
