-- OFW 10 native schema metadata contract fixture.
-- Run ONLY against the authorized dedicated ORM test database.
-- Apply after the eight existing ORM contract fixtures.
-- Requires explicit administrative DDL authorization.

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_lock_acquired BOOLEAN DEFAULT FALSE;
    DECLARE v_created BOOLEAN DEFAULT FALSE;
    DECLARE v_total_tables INT DEFAULT 0;
    DECLARE v_expected_tables INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock_acquired
            AND IS_USED_LOCK('ofw10_orm_s05_contract') = CONNECTION_ID() THEN

            IF v_created THEN
                DROP TABLE `ofw10_orm_contract_test`.`orm_contract_schema__Records`;
            END IF;

            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        RESIGNAL;
    END;

    IF COALESCE(@ofw_s06_fixture_ddl, '') <> 'I_ALLOW_S06_FIXTURE_DDL' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit S06 fixture DDL authorization is required.';
    END IF;

    IF BINARY COALESCE(DATABASE(), '') <> 'ofw10_orm_contract_test' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract database.';
    END IF;

    IF BINARY CURRENT_USER() <> 'root@localhost' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected administrative MariaDB account.';
    END IF;

    IF @@lower_case_table_names <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Case-sensitive physical table names are required.';
    END IF;

    IF @@SESSION.character_set_client <> 'utf8mb4'
        OR @@SESSION.character_set_connection <> 'utf8mb4' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'An utf8mb4 client connection is required.';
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
                    'orm_contract_generated_records',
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

    IF v_total_tables <> 8 OR v_expected_tables <> 8 THEN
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
        FROM `ofw10_orm_contract_test`.`orm_contract_generated_records`
    ) OR EXISTS (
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

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_schema__Records` (
        `id` INT NOT NULL COMMENT '0' AUTO_INCREMENT,
        `label` VARCHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'O''Brien — Euskara 雪 {{table_attribute}}',
        `created_at` DATETIME(3) COMMENT 'Creation timestamp',
        `updated_at` DATETIME(6) COMMENT 'Update timestamp',
        `deleted_at` DATETIME(3),
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        COMMENT='Iñigo''s table — 雪 {{fields}} ?';

    SET v_created = TRUE;

    SELECT COUNT(*)
    INTO v_total_tables
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = DATABASE();

    IF v_total_tables <> 9 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected schema after fixture creation.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM `ofw10_orm_contract_test`.`orm_contract_schema__Records`
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The new fixture must be empty.';
    END IF;

    SELECT
        TABLE_NAME,
        ENGINE,
        TABLE_COLLATION,
        TABLE_COMMENT,
        HEX(CONVERT(TABLE_COMMENT USING utf8mb4)) AS COMMENT_HEX
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME = 'orm_contract_schema__Records';

    SELECT
        COLUMN_NAME,
        COLUMN_TYPE,
        IS_NULLABLE,
        COLUMN_COMMENT,
        HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) AS COMMENT_HEX
    FROM information_schema.COLUMNS
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME = 'orm_contract_schema__Records'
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

SET @ofw_s06_fixture_ddl = NULL;

SELECT
    TABLE_NAME,
    ENGINE
FROM information_schema.TABLES
WHERE BINARY TABLE_SCHEMA = DATABASE()
ORDER BY TABLE_NAME;
