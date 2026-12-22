-- OFW-S05 native ORM contract fixtures.
-- Run ONLY against the authorized, empty
-- ofw10_orm_contract_test database.
-- Never run against a Void Universe database.

CREATE TABLE `orm_contract_records` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `label` VARCHAR(64) NOT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `orm_contract_memberships` (
    `tenant_id` INT NOT NULL,
    `code` VARCHAR(40) NOT NULL,
    `label` VARCHAR(64) NOT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    PRIMARY KEY (`tenant_id`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;