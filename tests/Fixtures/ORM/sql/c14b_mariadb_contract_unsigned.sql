-- OFW 10 native unsigned integer contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.

CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_unsigned_records` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `tiny` TINYINT(1) UNSIGNED NOT NULL DEFAULT 255,
    `small` SMALLINT UNSIGNED NOT NULL DEFAULT 65535,
    `medium` MEDIUMINT UNSIGNED NOT NULL DEFAULT 16777215,
    `quantity` INT UNSIGNED NOT NULL DEFAULT 4294967295,
    `large_value` BIGINT UNSIGNED NOT NULL DEFAULT 18446744073709551615,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  AUTO_INCREMENT=9223372036854775808;