# Referencia de Configuración

Este documento proporciona una lista completa de todas las opciones de configuración disponibles en el framework. Cada opción se describe con su valor predeterminado y una breve explicación.

| Nombre de la Opción  | Valor Predeterminado | Descripción                                                                            |
| -------------------- | -------------------- | -------------------------------------------------------------------------------------- |
| `name`               | `Osumi`              | Nombre de la aplicación.                                                               |
| `environment`        | (cadena vacía)       | Nombre del entorno (p. ej., `development`, `production`).                              |
| `log.level`          | `DEBUG`              | Niveles de registro admitidos: `ALL`, `DEBUG`, `INFO`, `ERROR`. |
| `log.max_file_size`  | `50`                 | Tamaño objetivo máximo de cada archivo de log, en MiB (1.048.576 bytes). |
| `log.max_num_files`  | `3`                  | Número de históricos en rotación; `1` activa la retención en un único archivo. |
| `use_session`        | `false`              | Si se utilizan sesiones.                                                               |
| `allow_cross_origin` | `true`               | Si se permite el uso compartido de recursos entre orígenes (CORS).                     |
| `db.driver`          | `mysql`              | El controlador de la base de datos (p. ej., `mysql`, `pgsql`).                         |
| `db.user`            | (cadena vacía)       | El nombre de usuario de la base de datos.                                              |
| `db.pass`            | (cadena vacía)       | La contraseña de la base de datos.                                                     |
| `db.host`            | (cadena vacía)       | El host de la base de datos.                                                           |
| `db.name`            | (cadena vacía)       | El nombre de la base de datos.                                                         |
| `db.charset`         | `utf8mb4`            | El conjunto de caracteres de la base de datos.                                         |
| `db.collate`         | `utf8mb4_unicode_ci` | La intercalación de la base de datos.                                                  |
| `urls.base`          | (cadena vacía)       | La URL base de la aplicación.                                                          |
| `cookie_prefix`      | (cadena vacía)       | Prefijo para cookies.                                                                  |
| `cookie_url`         | (cadena vacía)       | URL para cookies.                                                                      |
| `error_pages.403`    | `null`               | URL para la página de error 403.                                                       |
| `error_pages.404`    | `null`               | URL para la página de error 404.                                                       |
| `error_pages.500`    | `null`               | URL para la página de error 500.                                                       |
| `default_title`      | (cadena vacía)       | Título predeterminado para la aplicación.                                              |
| `admin_email`        | (cadena vacía)       | Dirección de correo electrónico del administrador.                                     |
| `mailing_from`       | (cadena vacía)       | Dirección de correo electrónico utilizada para enviar correos electrónicos.            |
| `lang`               | `es`                 | Idioma predeterminado para la aplicación.                                              |
| `css_list`           | `[]`                 | Lista de archivos CSS para incluir.                                                    |
| `js_list`            | `[]`                 | Lista de archivos JavaScript a incluir.                                                |
| `head_elements`      | `[]`                 | Lista de elementos HTML para inyectar en el <head> del documento (meta, link, script). |
| `libs`               | `[]`                 | Lista de bibliotecas a incluir.                                                        |
| `extras`             | `[]`                 | Opciones de configuración adicionales.                                                 |

## Logging y retención (OLog)

Desde 9.12.2, OLog utiliza un archivo de bloqueo persistente llamado `<nombre-log>.log.lock` en el mismo directorio. Todos los escritores que utilicen la misma ruta de log deben respetar el mismo protocolo de bloqueo. El directorio debe permitir crear y abrir este archivo y escribir, renombrar y eliminar logs según la política de retención. No elimines, renombres ni trunques el archivo de bloqueo mientras pueda existir un escritor activo. No mezcles escritores de versiones anteriores de OLog ni herramientas de rotación externas que no respeten el protocolo.

Cuando `log.max_num_files` es mayor que 1, se conserva el archivo activo y hasta ese número de históricos numerados. Con `log.max_num_files = 1` se conserva únicamente el archivo activo, reteniendo el sufijo disponible de los bytes antiguos; el registro más antiguo puede quedar cortado. Un mensaje individual que supere el tamaño configurado se conserva completo. El archivo de bloqueo no cuenta para la retención.

`debug()`, `info()` y `error()` devuelven `true` únicamente cuando se confirma el número completo de bytes solicitados. Un mensaje filtrado o una escritura fallida/incompleta devuelve `false` (salvo que se propague una excepción). Esto no garantiza persistencia ante caídas, reversión de bytes parciales ni rotación transaccional.
