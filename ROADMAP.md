Proximamente en Osumi Framework:

**10.0 — En desarrollo (`10.x-dev`)**

- Caché de rutas, metadatos de modelos y DTOs; profiler integrado y benchmarks reproducibles.
- ORM: mapeo explícito de tablas, descubrimiento recursivo, precisión temporal y caché de resultados (aceptaciones S05, S01 y S15 completadas dentro de su alcance).
- Tipos numéricos canónicos de MariaDB, incluidos `UNSIGNED` y decimales exactos: bloque C1.4c cerrado.
- Tipos textuales canónicos `CHAR`, `VARCHAR`, `TINYTEXT`, `MEDIUMTEXT` y `LONGTEXT`: bloque C1.4d completado, incluida la generación de modelos, introspección y validación nativa de MariaDB.
- Tipo SQL `JSON`: bloque C1.4e completado, incluida la validación sin pérdida de información, persistencia, igualdad binaria, generación de modelos, introspección, recuperación exacta de defaults y caché de resultados con MariaDB real.
- S03 (C1.5) completado dentro de su alcance: proyecciones explícitas de lectura, columnas generadas VIRTUAL/STORED, campos gestionados por la base de datos, refresco, generación de modelos/componentes, introspección y validación nativa, incluida la coherencia con S15.
- S04 (C1.6) completado dentro de su alcance: identidad de PDO, transacciones compartidas mediante callbacks, anidación rollback-only sin savepoints, protección del contexto, lecturas FOR UPDATE, coherencia S03/S15 y validación nativa con conexiones independientes. Excepciones propias centralizadas en src/Exceptions.
- S06 (C1.7) completado dentro de su alcance: `OTable` opcional para nombre físico, comentario, collation, índices BTREE ordinarios/únicos y claves foráneas simples/compuestas; generación de modelos, introspección, relaciones inversas no ambiguas y validación nativa con replay de DDL. Las restricciones arbitrarias y la reconstrucción general de esquemas quedan fuera del alcance.
- Siguiente prioridad: S07 (reloj, workers y ciclo de vida de conexiones). Posteriormente revisar S08–S09, S10–S14 y S16–S18 según su alcance y prioridad, sin asumir su inclusión automática en 10.0.
- Pendientes de consolidación: revisar la representación de la nulabilidad física de los timestamps automáticos (created_at/updated_at; diferencia explícita aceptada en el replay S06), benchmarks ampliados (incluido S15), regresión y compatibilidad, migración final de nomenclatura (incluido SQL TEXT), preparación y publicación de 10.0. PHP mínimo 8.5; Composer permanece en 9.12.2 hasta preparar la release.
- Punto de continuidad: [checkpoint C1.7c.6c](docs/validation/ofw10-development-checkpoint-c17c6c.md) y [aceptación S06](docs/validation/ofw10-s06-orm-schema-metadata.md). [Aceptación S04](docs/validation/ofw10-s04-orm-transactions-and-locking.md), [aceptación S03](docs/validation/ofw10-s03-orm-database-managed-fields.md) y [aceptación C1.4e](docs/validation/ofw10-c14e-orm-json-type.md).

**10.1 — Planificado:** MCP.

**10.2 — Planificado:** OMetadata, OpenAPI, sitemap y robots.

**10.3 — Planificado:** WebSockets.

**~~9.12.2~~**

- Corrección de concurrencia y escrituras parciales en OLog.

**~~9.12.1~~**

- Soporte para `OField::CURRENT_TIMESTAMP` como valor por defecto dinámico de campos `OField::DATETIME`.
- `generateModelFromDB` reconoce `DEFAULT CURRENT_TIMESTAMP` y `DEFAULT CURRENT_TIMESTAMP()`.
- `generateModel` conserva `CURRENT_TIMESTAMP` como expresión SQL al regenerar el esquema.
- Las expresiones SQL no soportadas continúan rechazándose explícitamente.

**~~9.12.0~~**

- Soporte nativo para columnas SQL `DATE` mediante `OField::DATE`.
- Nuevo tipo `OField::DATETIME` para columnas SQL `DATETIME`.
- Soporte nativo para columnas SQL `BIGINT` mediante propiedades PHP `?int` en entornos de 64 bits.
- `generateModelFromDB` reconoce `DATE`, `DATETIME` y `BIGINT`.
- Migración automática de los antiguos usos de `OField::DATE` a `OField::DATETIME`.
- El estado de migraciones pasa a `.ofw-migrations.json`, versionable con el proyecto.

**~~9.10.0~~**

- Nuevo soporte nativo para respuestas HTTP por streaming mediante `OStreamResponse`.
- Los componentes pueden devolver un `OStreamResponse` directamente desde `run()` y omitir la plantilla.
- Las respuestas streaming atraviesan las fases `afterRender` y `afterResponse` antes de comenzar la emisión.
- Los layouts se omiten en respuestas streaming.
- Los Middlewares pueden modificar cabeceras y estado HTTP durante una respuesta streaming, pero no sustituir su `body`.
- Los streams se emiten por bloques para evitar cargar el contenido completo en memoria.
- Las conexiones de base de datos se liberan antes de comenzar una emisión potencialmente larga.
- Los streams administrados por el framework se cierran automáticamente al finalizar o descartar la respuesta.

**~~9.9.0~~**

- Nuevo sistema de `middlewares`.
- Sustituyen a los filtros actuales.
- Permite encadenar filtros indicando el orden.
- Se puede indicar si se deben ejecutar antes o después de la ejecución del componente: `before` sirve para validar usuarios o datos que se reciben y `after` sirve para realizar operaciones sobre el resultado obtenido.

Por ejemplo:

```php
ORoute::prefix('/admin', static function(): void {
    ORoute::post('/login', LoginComponent::class);
    ORoute::get('/me',     MeComponent::class, ['before' => [AdminAuthMiddleware::class]]);
});
```

**~~9.8.0~~**

- ~~Cambios para dejar de usar `ext_css_list` y `ext_js_list`, unificarlos bajo `head_elements` dando así la posibilidad de crear elementos personalizados adicionales.~~

**~~9.7.0~~**

- ~~Nuevo método `setHttpStatus` para establecer manualmente el HTTP Status.~~

**~~9.6.0~~**

- ~~Nueva tarea `generateModelFromDB` para generar las clases de modelo directamente a partir de una conexión configurada.~~

**~~9.5.0~~**

- ~~Nuevo sistema de DTOs basado en decoradores.~~
- ~~Extiende la clase `ODTO` en lugar de implementar una interfaz.~~
- ~~Elimininación de getters/setters.~~
- ~~Elimininación de funciones `load` e `isValid`.~~

**~~9.4.0~~**

- ~~`ORoute::view` Método para asignar directamente un Template a una ruta, sin tener que pasar por un componente. Sirve para mostrar datos estáticos.~~
  - ~~`ORoute::view("/url", "ruta_al_archivo.html");`~~
  - ~~`ORoute::view("/url", "ruta_al_archivo.html", LayoutComponent::class);`~~
- ~~Nueva task `generateModelFrom --file` Método inverso a `generateModel`, sirve para generar las clases de modelo directamente a partir de un archivo JSON con la definición de una base de datos.~~
- ~~Permitir método `run` en componentes que no son de ruta, si lo tiene ejecutarlo antes de hacer `render`. Serviría tanto para componentes de ruta (quitaría la ejecución de `OCore->run`) como componentes reutilizables. `render` tendría que aceptar `ORequest` y `ODTO`.~~
- ~~Pipes en templates:~~
  - ~~`{{ variable | función }}`~~
  - ~~También para objetos `{{ objeto.propiedad }}`~~
  - ~~`{{ variable | date("d/m/Y") }}` fecha/string con marcara para date o null.~~
  - ~~`{{ variable | date }}` como el anterior pero con máscara por defecto (d/m/Y h:i:s).~~
  - ~~`{{ variable | number(2, ",", "") }}` int/float con marcara para `number_format` o null.~~
  - ~~`{{ variable | number }}` como el anterior pero con máscara por defecto (".", "")~~
  - ~~`{{ variable | string }}` string con urlencode o null.~~
  - ~~`{{ variable | bool }}` bool o null.~~

**~~9.3.0~~**

- ~~Nuevo ORM.~~
- ~~Nuevo sistema de acceso a base de datos y nuevo sistema de clases de modelos.~~
- ~~Métodos estáticos en las clases de modelos para realizar consultas rápidas con métodos como `where`, `findOne`, `create` y `from`.~~
- ~~Nuevo sistema de validación de clases de modelo y validación de datos al guardar.~~
- ~~Sistema de cache de resultados para evitar consultas repetitivas.~~

**~~9.2.1~~**

- ~~Correcciones varias tras la actualización a `9.2.0`~~
- ~~Correcciones en `add modelComponent`~~
