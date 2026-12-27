-- OFW 10 native textual type contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.

SET @ofw_previous_sql_mode = @@SESSION.sql_mode;

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_text_records` (
    `code` CHAR(4) NOT NULL,
    `fixed_value` CHAR(4) NOT NULL DEFAULT 'é雪🚀x',
    `varchar_value` VARCHAR(4) NOT NULL DEFAULT 'NULL',
    `tiny_value` TINYTEXT NOT NULL DEFAULT 'O''Brien',
    `medium_value` MEDIUMTEXT NOT NULL
    DEFAULT (CONVERT(UNHEX('433A5C746D705C66696C65') USING utf8mb4)),
    `long_value` LONGTEXT NULL DEFAULT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET SESSION sql_mode = @ofw_previous_sql_mode;