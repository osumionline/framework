# Configuration Reference

This document provides a comprehensive list of all configuration options available in the framework. Each option is described with its default value and a brief explanation.

| Option Name          | Default Value        | Description                                                                    |
| -------------------- | -------------------- | ------------------------------------------------------------------------------ |
| `name`               | `Osumi`              | The name of the application.                                                   |
| `environment`        | (empty string)       | The environment name (e.g., `development`, `production`).                      |
| `log.level`          | `DEBUG`              | Accepted logging levels: `ALL`, `DEBUG`, `INFO`, `ERROR`. |
| `log.max_file_size`  | `50`                 | Maximum target size of each log file, in MiB (1,048,576 bytes). |
| `log.max_num_files`  | `3`                  | History count in rotation mode; `1` enables single-file retention. |
| `use_session`        | `false`              | Whether to use sessions.                                                       |
| `allow_cross_origin` | `true`               | Whether to allow Cross-Origin Resource Sharing (CORS).                         |
| `db.driver`          | `mysql`              | The database driver (e.g., `mysql`, `pgsql`).                                  |
| `db.user`            | (empty string)       | The database username.                                                         |
| `db.pass`            | (empty string)       | The database password.                                                         |
| `db.host`            | (empty string)       | The database host.                                                             |
| `db.name`            | (empty string)       | The database name.                                                             |
| `db.charset`         | `utf8mb4`            | The database character set.                                                    |
| `db.collate`         | `utf8mb4_unicode_ci` | The database collation.                                                        |
| `urls.base`          | (empty string)       | The base URL of the application.                                               |
| `cookie_prefix`      | (empty string)       | Prefix for cookies.                                                            |
| `cookie_url`         | (empty string)       | URL for cookies.                                                               |
| `error_pages.403`    | `null`               | URL for the 403 error page.                                                    |
| `error_pages.404`    | `null`               | URL for the 404 error page.                                                    |
| `error_pages.500`    | `null`               | URL for the 500 error page.                                                    |
| `default_title`      | (empty string)       | Default title for the application.                                             |
| `admin_email`        | (empty string)       | Administrator email address.                                                   |
| `mailing_from`       | (empty string)       | Email address used for sending emails.                                         |
| `lang`               | `es`                 | Default language for the application.                                          |
| `css_list`           | `[]`                 | List of CSS files to include.                                                  |
| `js_list`            | `[]`                 | List of JavaScript files to include.                                           |
| `head_elements`      | `[]`                 | List of HTML elements to inject into the document <head> (meta, link, script). |
| `libs`               | `[]`                 | List of libraries to include.                                                  |
| `extras`             | `[]`                 | Additional configuration options.                                              |

## Logging and retention (OLog)

Since 9.12.2, OLog uses a persistent sidecar named `<log-name>.log.lock` in the same log directory. All writers using the same log path must use the same locking protocol. The directory must allow creating and opening this file as well as writing, renaming and deleting logs as required by retention. Do not delete, rename or truncate the sidecar while any writer may be running. Do not mix older OLog writers or external rotation tools with the new locking protocol.

For `log.max_num_files` greater than 1, the active file is accompanied by up to that many numbered histories. With `log.max_num_files = 1`, OLog keeps only the active file and retains the available suffix of old bytes; the oldest record may be cut. An individual oversized record is kept complete, so it may exceed the configured size. The lock file does not count towards retention.

`debug()`, `info()` and `error()` return `true` only when the requested bytes are reported as fully written. A filtered message or failed/incomplete write returns `false` (unless an exception propagates). This does not guarantee crash durability, rollback of partial bytes, or transactional rotation.
