-- OFW 10 native floating-point and decimal contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.

CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_numeric_records` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `signed_float` FLOAT NOT NULL DEFAULT -12.5,
    `unsigned_float` FLOAT UNSIGNED NOT NULL DEFAULT 12.5,
    `signed_double` DOUBLE NOT NULL DEFAULT -1.25,
    `unsigned_double` DOUBLE UNSIGNED NOT NULL DEFAULT 1.25,
    `signed_decimal` DECIMAL(24,4) NOT NULL DEFAULT -12345678901234567890.1234,
    `unsigned_decimal` DECIMAL(24,4) UNSIGNED NOT NULL DEFAULT 99999999999999999999.9999,
    `nullable_decimal` DECIMAL(24,4) UNSIGNED NULL DEFAULT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;