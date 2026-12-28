-- OFW 10 native database-managed and generated column contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.
-- Apply after the seven existing ORM contract fixtures.
-- Requires explicit OFW S03 administrative DDL authorization.

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_lock_acquired BOOLEAN DEFAULT FALSE;
    DECLARE v_total_tables INT DEFAULT 0;
    DECLARE v_expected_tables INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock_acquired THEN
            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        RESIGNAL;
    END;

    IF COALESCE(@ofw_s03_fixture_ddl, '') <> 'I_ALLOW_S03_FIXTURE_DDL' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit S03 fixture DDL authorization is required.';
    END IF;

    IF BINARY COALESCE(DATABASE(), '') <> 'ofw10_orm_contract_test' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract database.';
    END IF;

    IF BINARY CURRENT_USER() <> 'root@localhost' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected administrative MariaDB account.';
    END IF;

    IF COALESCE(
        GET_LOCK('ofw10_orm_s05_contract', 0),
        0
    ) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract lock is already held.';
    END IF;

    SET v_lock_acquired = TRUE;

    IF @@SESSION.check_constraint_checks <> 1
        OR @@SESSION.foreign_key_checks <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'MariaDB constraint checks must be enabled.';
    END IF;

    IF FIND_IN_SET('STRICT_TRANS_TABLES', @@SESSION.sql_mode) = 0
        AND FIND_IN_SET('STRICT_ALL_TABLES', @@SESSION.sql_mode) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Strict MariaDB SQL mode is required.';
    END IF;

    SELECT
        COUNT(*),
        COALESCE(
            SUM(
                BINARY TABLE_NAME IN (
                    'orm_contract_json_records',
                    'orm_contract_memberships',
                    'orm_contract_numeric_records',
                    'orm_contract_records',
                    'orm_contract_text_records',
                    'orm_contract_timestamps',
                    'orm_contract_unsigned_records'
                )
                AND ENGINE = 'InnoDB'
                AND TABLE_TYPE = 'BASE TABLE'
            ),
            0
        )
    INTO v_total_tables, v_expected_tables
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = DATABASE();

    IF v_total_tables <> 7 OR v_expected_tables <> 7 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract schema.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM information_schema.TRIGGERS
        WHERE BINARY TRIGGER_SCHEMA = DATABASE()
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected triggers in the ORM contract schema.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_json_records`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_memberships`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_numeric_records`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_records`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_text_records`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_timestamps`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_unsigned_records`
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract fixture tables must be empty.';
    END IF;

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_generated_records` (
        `id` INT NOT NULL AUTO_INCREMENT,

        `quantity` INT NOT NULL,

        `unit_price` DECIMAL(12,4) NOT NULL,

        `label` VARCHAR(64) NOT NULL,

        `managed_revision` INT NOT NULL DEFAULT 1,

        `managed_at` DATETIME(6) NOT NULL
            DEFAULT CURRENT_TIMESTAMP(6)
            ON UPDATE CURRENT_TIMESTAMP(6),

        `created_at` DATETIME(3) NOT NULL,

        `updated_at` DATETIME(3) NOT NULL,

        `deleted_at` DATETIME(3) NULL,

        `virtual_quantity` INT
            GENERATED ALWAYS AS (
                NULLIF(`quantity`, 0)
            ) VIRTUAL,

        `stored_amount` DECIMAL(22,4)
            GENERATED ALWAYS AS (
                `quantity` * `unit_price`
            ) PERSISTENT,

        `virtual_label` VARCHAR(128)
            GENERATED ALWAYS AS (
                CONCAT(`label`, `label`)
            ) VIRTUAL,

        `stored_deleted` TINYINT(1)
            GENERATED ALWAYS AS (
                `deleted_at` IS NOT NULL
            ) STORED,

        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
        COLLATE=utf8mb4_bin;

    SELECT
        COLUMN_NAME,
        COLUMN_TYPE,
        IS_NULLABLE,
        COLUMN_DEFAULT,
        IS_GENERATED,
        EXTRA,
        GENERATION_EXPRESSION
    FROM information_schema.COLUMNS
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME = 'orm_contract_generated_records'
    ORDER BY ORDINAL_POSITION;

    IF COALESCE(
        RELEASE_LOCK('ofw10_orm_s05_contract'),
        0
    ) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Could not release ORM contract lock.';
    END IF;

    SET v_lock_acquired = FALSE;
END//

DELIMITER ;

SET @ofw_s03_fixture_ddl = NULL;

SELECT
    TABLE_NAME,
    ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME;