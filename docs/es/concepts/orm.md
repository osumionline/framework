# ORM (Mapeo Objeto-Relacional)

Osumi Framework incluye un ORM ligero que mapea clases PHP a tablas de bases de datos mediante atributos PHP. Todos los modelos deben extender la clase `OModel`.

---

## Definición de un Modelo

Los modelos se almacenan en `src/Model/`. El framework infiere automáticamente el nombre de la tabla a partir del nombre de la clase mediante snake_case (por ejemplo, la clase `ProductCategory` se mapea a la tabla `product_category`).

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

class User extiende OModel {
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

### Guardado y actualización

El método `save()` detecta automáticamente si un registro es nuevo o existente según la clave primaria.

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

El ORM no soporta columnas `BIGINT UNSIGNED` ni modificadores `ZEROFILL`.

---

## Integración CLI

- **`generateModel`**: genera la estructura SQL a partir de los modelos, incluyendo `DECIMAL(precision,scale)`, `DATE`, `DATETIME` y `BIGINT`.
- **`generateModelFrom`**: genera modelos desde una definición JSON y admite `OField::DECIMAL`, `OField::DATE`, `OField::DATETIME` y `OField::BIGINT`.
- **`generateModelFromDB`**: interpreta columnas SQL `DECIMAL(p,s)`, `DATE`, `DATETIME` y `BIGINT`, conservando los tipos y metadatos soportados por el ORM.

---

## Mejores prácticas

- **Propiedades tipificadas**: Utilice propiedades tipificadas públicas que admitan valores nulos (p. ej., `public ?string $name = null`) para una inicialización limpia.
- **Valores predeterminados**: Siempre inicialice las propiedades con `null` para evitar errores de "propiedad no inicializada".
