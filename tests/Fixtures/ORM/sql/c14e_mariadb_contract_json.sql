-- OFW 10 native JSON contract fixture.
-- Run ONLY against the authorized, dedicated test database.
-- Never run against an application database.
-- Apply after the six existing ORM contract fixtures.

SET @ofw_previous_sql_mode = @@SESSION.sql_mode;

SET SESSION sql_mode =
    'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';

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

    IF COALESCE(DATABASE(), '') <> 'ofw10_orm_contract_test' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract database.';
    END IF;

    IF COALESCE(
        GET_LOCK('ofw10_orm_s05_contract', 0),
        0
    ) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract lock is already held.';
    END IF;

    SET v_lock_acquired = TRUE;

    IF @@SESSION.check_constraint_checks <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'MariaDB check constraints must be enabled.';
    END IF;

    SELECT
        COUNT(*),
        COALESCE(
            SUM(
                BINARY TABLE_NAME IN (
                    'orm_contract_memberships',
                    'orm_contract_numeric_records',
                    'orm_contract_records',
                    'orm_contract_text_records',
                    'orm_contract_timestamps',
                    'orm_contract_unsigned_records'
                )
                AND ENGINE = 'InnoDB'
            ),
            0
        )
    INTO v_total_tables, v_expected_tables
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE();

    IF v_total_tables <> 6 OR v_expected_tables <> 6 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract schema.';
    END IF;

    IF EXISTS (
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

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_json_records` (
        `id` INT NOT NULL AUTO_INCREMENT,

        `payload` JSON NULL DEFAULT NULL,

        `json_null_value` JSON NOT NULL DEFAULT 'null',

        `unicode_value` JSON NOT NULL
            DEFAULT '{"name":"é🚀","id":18446744073709551615,"amount":12.3400}',

        `escaped_value` JSON NOT NULL
            DEFAULT (
                CONVERT(
                    UNHEX('7B226C696E65223A225C6E5C74222C2270617468223A22433A5C5C746D70227D')
                    USING utf8mb4
                )
            ),

        `plain_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_unicode_ci
            NULL DEFAULT NULL,

        `binary_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_bin
            NULL DEFAULT NULL,

        `column_checked_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_bin
            NULL DEFAULT NULL
            CHECK (JSON_VALID(`column_checked_value`)),

        `table_checked_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_bin
            NULL DEFAULT NULL,

        `compound_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_bin
            NULL DEFAULT NULL,

        `nonbinary_checked_value` LONGTEXT
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_unicode_ci
            NULL DEFAULT NULL
            CHECK (JSON_VALID(`nonbinary_checked_value`)),

        `created_at` DATETIME(3) NOT NULL,

        `updated_at` DATETIME(3) NOT NULL,

        PRIMARY KEY (`id`),

        CONSTRAINT `ck_contract_json_table`
            CHECK (JSON_VALID(`table_checked_value`)),

        CONSTRAINT `ck_contract_json_object`
            CHECK (
                JSON_VALID(`compound_value`)
                AND JSON_TYPE(`compound_value`) = 'OBJECT'
            )
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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

SET SESSION sql_mode = @ofw_previous_sql_mode;

SELECT
    TABLE_NAME,
    ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME;