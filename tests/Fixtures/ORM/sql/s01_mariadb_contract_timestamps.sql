-- OFW-S01 native ORM timestamp precision contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.

CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_timestamps` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `label` VARCHAR(64) NOT NULL,
    `occurred_at` DATETIME(6) NULL,
    `legacy_at` DATETIME NULL,
    `received_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(6) NOT NULL,
    `deleted_at` DATETIME(3) NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
