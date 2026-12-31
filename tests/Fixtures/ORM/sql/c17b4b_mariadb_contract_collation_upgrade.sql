-- OFW 10 C1.7b.4b mixed-collation schema fixture upgrade.
-- Run ONLY against the authorized dedicated ORM test database.
-- Requires the original c17a3c fixture and explicit administrative authorization.
-- Changes only the table default, not the existing label column.
-- Do not run while any other process uses this dedicated database.

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_lock_acquired BOOLEAN DEFAULT FALSE;
    DECLARE v_phase INT DEFAULT 1;
    DECLARE v_total INT DEFAULT 0;
    DECLARE v_matches INT DEFAULT 0;
    DECLARE v_table_collation VARCHAR(64);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock_acquired
            AND IS_USED_LOCK('ofw10_orm_s05_contract') = CONNECTION_ID() THEN
            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        -- DDL is not transactional. Do not attempt a compensating ALTER
        -- after an unexpected failure; report it for manual inspection.
        RESIGNAL;
    END;

    IF BINARY COALESCE(@ofw_s06_collation_upgrade, '')
        <> 'I_ALLOW_S06_COLLATION_UPGRADE' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit S06 collation upgrade authorization is required.';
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

    IF @@SESSION.autocommit <> 1 OR @@SESSION.in_transaction <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'An administrative autocommit session is required.';
    END IF;

    IF @@SESSION.lock_wait_timeout > 5
    OR @@SESSION.innodb_lock_wait_timeout > 5 THEN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Bounded lock wait timeouts are required.';
END IF;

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

    IF COALESCE(GET_LOCK('ofw10_orm_s05_contract', 0), 0) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract lock is already held.';
    END IF;

    SET v_lock_acquired = TRUE;

    -- Run the same schema and emptiness checks before and after the ALTER.
    WHILE v_phase <= 2 DO

        SELECT COUNT(*),
            COALESCE(SUM(
                BINARY TABLE_NAME IN (
                    'orm_contract_generated_records',
                    'orm_contract_json_records',
                    'orm_contract_memberships',
                    'orm_contract_numeric_records',
                    'orm_contract_records',
                    'orm_contract_schema__Records',
                    'orm_contract_text_records',
                    'orm_contract_timestamps',
                    'orm_contract_unsigned_records'
                )
                AND ENGINE = 'InnoDB'
                AND TABLE_TYPE = 'BASE TABLE'
            ), 0)
        INTO v_total, v_matches
        FROM information_schema.TABLES
        WHERE BINARY TABLE_SCHEMA = DATABASE();

        IF v_total <> 9 OR v_matches <> 9 THEN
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

        IF EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_generated_records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_json_records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_memberships`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_numeric_records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_schema__Records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_text_records`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_timestamps`)
            OR EXISTS (SELECT 1 FROM `ofw10_orm_contract_test`.`orm_contract_unsigned_records`) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'ORM contract fixture tables must be empty.';
        END IF;

        -- Verify the exact physical metadata fixture and original comment.
        SELECT COUNT(*), MAX(TABLE_COLLATION)
        INTO v_matches, v_table_collation
        FROM information_schema.TABLES
        WHERE BINARY TABLE_SCHEMA = DATABASE()
            AND BINARY TABLE_NAME = 'orm_contract_schema__Records'
            AND HEX(CONVERT(TABLE_COMMENT USING utf8mb4)) =
                HEX(CONVERT('Iñigo''s table — 雪 {{fields}} ?' USING utf8mb4));

        IF v_matches <> 1
            OR BINARY COALESCE(v_table_collation, '') NOT IN (
                'utf8mb4_unicode_ci', 'utf8mb4_bin'
            ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Unexpected schema metadata fixture definition.';
        END IF;

        -- Validate all five column definitions, including the original
        -- explicit label collation and comments, before and after ALTER.
        SELECT COUNT(*),
            COALESCE(SUM(
                IS_GENERATED = 'NEVER'
                AND (COLUMN_DEFAULT IS NULL OR BINARY COLUMN_DEFAULT = 'NULL')
                AND (
                    (
                        ORDINAL_POSITION = 1
                        AND BINARY COLUMN_NAME = 'id'
                        AND DATA_TYPE = 'int'
                        AND BINARY COLUMN_TYPE IN ('int', 'int(11)')
                        AND IS_NULLABLE = 'NO'
                        AND COLUMN_KEY = 'PRI'
                        AND EXTRA = 'auto_increment'
                        AND CHARACTER_SET_NAME IS NULL
                        AND COLLATION_NAME IS NULL
                        AND HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) = '30'
                    ) OR (
                        ORDINAL_POSITION = 2
                        AND BINARY COLUMN_NAME = 'label'
                        AND BINARY COLUMN_TYPE = 'varchar(64)'
                        AND IS_NULLABLE = 'NO'
                        AND COLUMN_KEY = ''
                        AND EXTRA = ''
                        AND BINARY CHARACTER_SET_NAME = 'utf8mb4'
                        AND BINARY COLLATION_NAME = 'utf8mb4_unicode_ci'
                        AND HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) = HEX(CONVERT(
                            'O''Brien — Euskara 雪 {{table_attribute}}' USING utf8mb4
                        ))
                    ) OR (
                        DATA_TYPE = 'datetime'
                        AND IS_NULLABLE = 'YES'
                        AND COLUMN_KEY = ''
                        AND EXTRA = ''
                        AND CHARACTER_SET_NAME IS NULL
                        AND COLLATION_NAME IS NULL
                        AND (
                            (
                                ORDINAL_POSITION = 3
                                AND BINARY COLUMN_NAME = 'created_at'
                                AND DATETIME_PRECISION = 3
                                AND BINARY COLUMN_COMMENT = 'Creation timestamp'
                            ) OR (
                                ORDINAL_POSITION = 4
                                AND BINARY COLUMN_NAME = 'updated_at'
                                AND DATETIME_PRECISION = 6
                                AND BINARY COLUMN_COMMENT = 'Update timestamp'
                            ) OR (
                                ORDINAL_POSITION = 5
                                AND BINARY COLUMN_NAME = 'deleted_at'
                                AND DATETIME_PRECISION = 3
                                AND BINARY COLUMN_COMMENT = ''
                            )
                        )
                    )
                )
            ), 0)
        INTO v_total, v_matches
        FROM information_schema.COLUMNS
        WHERE BINARY TABLE_SCHEMA = DATABASE()
            AND BINARY TABLE_NAME = 'orm_contract_schema__Records';

        IF v_total <> 5 OR v_matches <> 5 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Unexpected schema metadata column definitions.';
        END IF;

        SELECT COUNT(*),
            COALESCE(SUM(
                BINARY INDEX_NAME = 'PRIMARY'
                AND BINARY COLUMN_NAME = 'id'
                AND NON_UNIQUE = 0
                AND SEQ_IN_INDEX = 1
                AND INDEX_TYPE = 'BTREE'
                AND SUB_PART IS NULL
            ), 0)
        INTO v_total, v_matches
        FROM information_schema.STATISTICS
        WHERE BINARY TABLE_SCHEMA = DATABASE()
            AND BINARY TABLE_NAME = 'orm_contract_schema__Records';

        IF v_total <> 1 OR v_matches <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Unexpected schema metadata index definition.';
        END IF;

        SELECT COUNT(*),
            COALESCE(SUM(
                BINARY CONSTRAINT_NAME = 'PRIMARY'
                AND CONSTRAINT_TYPE = 'PRIMARY KEY'
            ), 0)
        INTO v_total, v_matches
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE BINARY TABLE_SCHEMA = DATABASE()
            AND BINARY TABLE_NAME = 'orm_contract_schema__Records';

        IF v_total <> 1 OR v_matches <> 1 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Unexpected schema metadata constraints.';
        END IF;

        IF v_phase = 1 THEN
            SELECT 'PRECHECK OK: nine original fixture tables are empty.' AS RESULT;

            IF BINARY v_table_collation = 'utf8mb4_unicode_ci' THEN
                -- Change only the default; do not CONVERT TO CHARACTER SET.
                ALTER TABLE `ofw10_orm_contract_test`.`orm_contract_schema__Records`
    DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin;

                SELECT 'TABLE DEFAULT COLLATION CHANGED.' AS RESULT;
            ELSE
                SELECT 'TABLE DEFAULT COLLATION ALREADY UPGRADED.' AS RESULT;
            END IF;
        ELSE
            IF BINARY v_table_collation <> 'utf8mb4_bin' THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Unexpected table default after collation upgrade.';
            END IF;

            SELECT 'POSTCHECK OK: original column definitions and empty schema preserved.' AS RESULT;
        END IF;

        SET v_phase = v_phase + 1;
    END WHILE;

    SELECT TABLE_NAME, TABLE_COLLATION,
        HEX(CONVERT(TABLE_COMMENT USING utf8mb4)) AS COMMENT_HEX
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME = 'orm_contract_schema__Records';

    SELECT COLUMN_NAME, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME,
        HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) AS COMMENT_HEX
    FROM information_schema.COLUMNS
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME = 'orm_contract_schema__Records'
    ORDER BY ORDINAL_POSITION;

    IF COALESCE(RELEASE_LOCK('ofw10_orm_s05_contract'), 0) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Could not release ORM contract lock.';
    END IF;

    SET v_lock_acquired = FALSE;

    SELECT 'LOCK RELEASED.' AS RESULT;
END//

DELIMITER ;

SET @ofw_s06_collation_upgrade = NULL;

SELECT 'MIXED-COLLATION FIXTURE UPGRADE COMPLETE.' AS RESULT;
