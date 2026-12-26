# Referencia de Atributos ORM

> Documentación de desarrollo de OFW 10.0 (`10.x-dev`), todavía sin publicar. La migración de tipos de campo está pendiente.

En Osumi Framework, las asignaciones de bases de datos se definen mediante atributos PHP en las propiedades de la clase del modelo. Este documento detalla todos los atributos disponibles, sus parámetros y comportamientos esperados.

---

## `#[OPK]`

Define un campo de clave principal. Cada modelo debe tener al menos uno.

| Parámetro  | Tipo     | Predeterminado   | Descripción                                             |
| :--------- | :------- | :--------------- | :------------------------------------------------------ |
| `type`     | `string` | `OField::INT` | Tipo de dato (ver Tipos a continuación).                |
| `incr`     | `bool`   | `true`           | Si el campo es autoincremental.                         |
| `comment`  | `string` | `''`             | Comentario para la columna de la base de datos.         |
| `ref`      | `string` | `''`             | Referencia de clave externa (formato: `'tabla.campo'`). |
| `nullable` | `bool`   | `false`           | Si el campo puede almacenar valores `null`.             |
| `default`  | `mixed`  | `null`           | Valor predeterminado de la columna.                     |
| `max` | `int` | `50` | Longitud máxima de las claves primarias textuales. |
| `unsigned` | `bool` | `false` | Indica si el campo numérico compatible es sin signo. |

---

## `#[OField]`

Define una columna de base de datos estándar.

| Parámetro   | Tipo     | Predeterminado | Descripción                                                                                        |
| :---------- | :------- | :------------- | :------------------------------------------------------------------------------------------------- |
| `type`      | `?string` | `null`         | Tipo inferido desde la propiedad PHP cuando es `null`. |
| `nullable`  | `bool`   | `true`         | Si el campo puede almacenar valores `null`.                                                        |
| `default`   | `mixed`  | `null`         | Valor predeterminado de la columna.                                                                |
| `max`       | `int`    | `50`           | Máximo de caracteres en `CHAR`/`VARCHAR`; `TEXT` legacy usa bytes. |
| `comment`   | `string` | `''`           | Comentario para la columna de la base de datos.                                                    |
| `visible`   | `bool`   | `true`         | Si el campo se incluye al serializar el modelo.                                                    |
| `ref`       | `string` | `''`           | Referencia de clave externa (formato: `'tabla.campo'`).                                            |
| `precision` | `?int`   | `null`         | Precisión total de un campo `DECIMAL`. Solo válido con `OField::DECIMAL`; si se omite usa `10`.    |
| `scale`     | `?int`   | `null`         | Número de decimales de un campo `DECIMAL`. Solo válido con `OField::DECIMAL`; si se omite usa `2`. |
| `timestamp_precision` | `?int` | `null` | Precisión fraccionaria de DATETIME (0–6); `null` usa 0. |
| `unsigned` | `bool` | `false` | Indica si el campo numérico compatible es sin signo. |

---

## Atributos temporales

Estos atributos gestionan el sellado de tiempo automático. Cada modelo **debe** tener exactamente un `#[OCreatedAt]` y un `#[OUpdatedAt]`.

### `#[OCreatedAt]`

Se configura automáticamente al crear un registro por primera vez (INSERTAR).

- **Parámetro**: `comment` (cadena) - Comentario de la columna.

### `#[OUpdatedAt]`

Se actualiza automáticamente al modificar el registro (ACTUALIZAR).

- **Parámetro**: `comment` (cadena) - Comentario de la columna.

### `#[ODeletedAt]`

Se utiliza para la función de eliminación temporal (seguimiento de cuándo se eliminó un registro).

- **Parámetro**: `comment` (cadena) - Comentario de la columna.

Los atributos temporales automáticos admiten también `timestamp_precision` (`?int`, 0–6). Si se omite, heredan la precisión global de timestamps del ORM.

---

## Tipos de datos (Constantes `OField`)

| Tipo de campo | Propiedad PHP | Tipo MariaDB |
| --- | --- | --- |
| `TINYINT`, `SMALLINT`, `MEDIUMINT`, `INT` | `?int` | Mismo tipo SQL |
| `BIGINT` | `?int` (con signo, PHP de 64 bits) / `?string` (sin signo) | `BIGINT` |
| `FLOAT`, `DOUBLE` | `?float` | `FLOAT`, `DOUBLE` |
| `DECIMAL` | `?string` | `DECIMAL(precision,scale)` |
| `CHAR`, `VARCHAR` | `?string` | `CHAR(max)`, `VARCHAR(max)` |
| `LONGTEXT` | `?string` | `LONGTEXT` |
| `BOOL` | `?bool` | `TINYINT(1)` |
| `DATE`, `DATETIME` | `?string` | `DATE`, `DATETIME` |
| `NUMBER` (legacy) | `?int` | `INT(11)` |
| `TEXT` (legacy) | `?string` | `VARCHAR(max)` |

- Los tipos enteros canónicos validan sus rangos SQL con y sin signo. `unsigned: true` se admite en enteros canónicos, `FLOAT`, `DOUBLE` y `DECIMAL`, no en `NUMBER`, `BOOL` ni campos textuales. `INT UNSIGNED` requiere PHP de 64 bits. `BIGINT UNSIGNED` usa cadenas decimales exactas, también en identificadores generados y condiciones de consulta; su rango es de `0` a `18446744073709551615`. Nunca debe convertirse a `float` ni a un `int` fuera de rango.
- `FLOAT` y `DOUBLE` son aproximados; se rechazan valores no finitos y entradas distintas de cero que sufran subdesbordamiento a cero. MariaDB puede redondear `FLOAT` a binary32 al almacenarlo. `DECIMAL` es exacto y no realiza redondeo automático. Los campos numéricos sin signo rechazan negativos. La introspección no admite `ZEROFILL`.
- `CHAR` y `VARCHAR` usan cadenas UTF-8 válidas y cuentan puntos de código Unicode, no bytes ni grafemas. `CHAR` admite `max` de 1 a 255; `VARCHAR` requiere un `max` positivo, sujeto a los límites del servidor y de fila. PHP no añade ni elimina espacios ni normaliza Unicode; MariaDB puede eliminar los espacios finales al recuperar `CHAR`. La longitud y la codificación se validan durante la normalización (constructor, hidratación, condiciones y defaults), y antes de guardar asignaciones directas.
- `NUMBER` y `TEXT` son tipos de compatibilidad obsoletos. En este checkpoint `TEXT` sigue generando `VARCHAR(max)` y mantiene la validación antigua en bytes al guardar. No debe interpretarse aún como SQL `TEXT` nativo. La migración a la nomenclatura canónica se implementará al final del ciclo de desarrollo.

El autoincremento requiere un tipo entero y ningún default. `CHAR` y `VARCHAR` pueden ser claves primarias no autoincrementales; `DECIMAL` no puede ser clave primaria.

`generateModel` ya genera los tipos numéricos canónicos y `CHAR`/`VARCHAR`. `generateModelFrom` (JSON), `OBuild` y `generateModelFromDB` admiten los tipos numéricos canónicos y `VARCHAR`; la generación e introspección de `CHAR` siguen pendientes. El soporte nativo de `TINYTEXT`, `TEXT`, `MEDIUMTEXT` y JSON no está completo.

### Campos DECIMAL

`OField::DECIMAL` debe utilizar siempre una propiedad `?string`. El ORM no acepta valores `float` ni `int` para estos campos, evitando conversiones intermedias de punto flotante.

```php
#[OField(
	type: OField::DECIMAL,
	precision: 12,
	scale: 2,
	nullable: false
)]
public ?string $amount = null;
```

La precisión predeterminada es `10` y la escala predeterminada es `2`. La precisión válida está entre `1` y `65`; la escala entre `0` y `30`, y nunca puede superar la precisión.

Como entrada se aceptan `.` y `,` como separadores decimales:

```text
"12"    → "12.00"
"12.5"  → "12.50"
"12,5"  → "12.50"
"-0,50" → "-0.50"
```

La representación interna siempre utiliza `.` y exactamente el número de decimales definido por `scale`.

No se admiten notación exponencial, separadores de miles ni valores que requieran redondeo. Un valor con más decimales de los permitidos produce un error.

`precision` y `scale` solo pueden utilizarse con `OField::DECIMAL`. Utilizarlos con cualquier otro tipo produce un error de definición del modelo.

`OField::DECIMAL` no está permitido en `#[OPK]`.

---

## Ejemplo de uso

```php
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

class Product extends OModel {
    #[OPK(comment: 'ID único del producto')]
    public ?int $id = null;

    #[OField(type: OField::VARCHAR, max: 150, nullable: false, comment: 'Nombre del producto')]
    public ?string $name = null;

    #[OField(type: OField::INT, ref: 'category.id', comment: 'Enlace a la categoría')]
    public ?int $id_category = null;

    #[OCreatedAt(comment: 'Marca de tiempo de creación')]
    public ?string $created_at = null;

    #[OUpdatedAt(comment: 'Marca de tiempo de la última actualización')]
    public ?string $updated_at = null;
}
```

---

## Lógica de validación

La clase base `OModel` utiliza estos atributos durante el proceso `save()`:

1. **Longitud y codificación**: `CHAR`/`VARCHAR` canónicos cuentan puntos de código UTF-8; `TEXT` legacy sigue usando bytes. Los valores inválidos pueden rechazarse antes de `save()`.
2. **Nulabilidad**: Si una propiedad es `null` pero `nullable` se establece en `false`, se genera una excepción.
3. **Clave principal**: garantiza que al menos un `#[OPK]` esté definido antes de continuar.
