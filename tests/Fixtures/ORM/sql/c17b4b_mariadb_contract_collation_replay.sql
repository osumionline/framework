-- OFW 10 C1.7b.4b native mixed-collation schema DDL replay.
-- Requires the C1.7b.4b collation fixture upgrade and a passing native PHP round-trip.
-- Run ONLY against the dedicated ORM contract database.
-- Requires explicit administrative authorization.
-- Execute once per supported SQL mode.

SET @ofw_s06_original_sql_mode = @@SESSION.sql_mode;

SET @ofw_s06_base_sql_mode = TRIM(
    BOTH ',' FROM REPLACE(
        CONCAT(',', @@SESSION.sql_mode, ','),
        ',NO_BACKSLASH_ESCAPES,',
        ','
    )
);

SET SESSION sql_mode = CASE @ofw_s06_replay_mode
    WHEN 'standard' THEN @ofw_s06_base_sql_mode
    WHEN 'no_backslash_escapes' THEN CONCAT_WS(
        ',',
        NULLIF(@ofw_s06_base_sql_mode, ''),
        'NO_BACKSLASH_ESCAPES'
    )
    ELSE @ofw_s06_original_sql_mode
END;

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_lock_acquired BOOLEAN DEFAULT FALSE;
    DECLARE v_created BOOLEAN DEFAULT FALSE;
    DECLARE v_phase INT DEFAULT 1;
    DECLARE v_total_tables INT DEFAULT 0;
    DECLARE v_expected_tables INT DEFAULT 0;
    DECLARE v_matches INT DEFAULT 0;
    DECLARE v_distinct_tables INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock_acquired
            AND IS_USED_LOCK('ofw10_orm_s05_contract') = CONNECTION_ID() THEN

            IF v_created THEN
                DROP TABLE `ofw10_orm_contract_test`.`ofw_c17b4b_collation_replay`;
            END IF;

            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        RESIGNAL;
    END;

    -- Authorization and connection identity.

    IF BINARY COALESCE(@ofw_s06_collation_replay, '')
        <> 'I_ALLOW_S06_COLLATION_REPLAY' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit S06 collation replay authorization is required.';
    END IF;

    IF BINARY COALESCE(@ofw_s06_replay_mode, '') NOT IN (
        'standard',
        'no_backslash_escapes'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unsupported schema replay SQL mode.';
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

    IF (
        @ofw_s06_replay_mode = 'standard'
        AND FIND_IN_SET('NO_BACKSLASH_ESCAPES', @@SESSION.sql_mode) <> 0
    ) OR (
        @ofw_s06_replay_mode = 'no_backslash_escapes'
        AND FIND_IN_SET('NO_BACKSLASH_ESCAPES', @@SESSION.sql_mode) = 0
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The effective SQL mode does not match the requested mode.';
    END IF;

    -- Exclusive access to the ORM contract database.

    IF COALESCE(
        GET_LOCK('ofw10_orm_s05_contract', 0),
        0
    ) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract lock is already held.';
    END IF;

    SET v_lock_acquired = TRUE;

    SELECT
        @ofw_s06_replay_mode AS REPLAY_MODE,
        VERSION() AS SERVER_VERSION,
        DATABASE() AS DATABASE_NAME,
        CURRENT_USER() AS EFFECTIVE_USER,
        @@SESSION.sql_mode AS SQL_MODE;

    -- Perform identical schema and fixture checks before and after replay.

    WHILE v_phase <= 2 DO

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
                        'orm_contract_schema__Records',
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

        IF v_total_tables <> 9 OR v_expected_tables <> 9 THEN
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
            FROM `ofw10_orm_contract_test`.`orm_contract_schema__Records`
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

        -- The source must have genuinely different table and column
        -- collations, both before replay and after cleanup.
        IF NOT EXISTS (
            SELECT 1
            FROM information_schema.TABLES
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME = 'orm_contract_schema__Records'
                AND BINARY TABLE_COLLATION = 'utf8mb4_bin'
        ) OR NOT EXISTS (
            SELECT 1
            FROM information_schema.COLUMNS
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME = 'orm_contract_schema__Records'
                AND BINARY COLUMN_NAME = 'label'
                AND BINARY CHARACTER_SET_NAME = 'utf8mb4'
                AND BINARY COLLATION_NAME = 'utf8mb4_unicode_ci'
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Expected mixed-collation source fixture is missing.';
        END IF;

        IF v_phase = 1 THEN

            SELECT 'PRECHECK OK: nine original fixture tables are empty.' AS RESULT;

            -- Replay the exact DDL verified by
            -- testNativeSchemaMetadataRoundTrip(),
            -- changing only the destination table.

            CREATE TABLE `ofw10_orm_contract_test`.`ofw_c17b4b_collation_replay` (
                `id` INT NOT NULL COMMENT '0' AUTO_INCREMENT,
                `label` VARCHAR(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'O''Brien — Euskara 雪 {{table_attribute}}',
                `created_at` DATETIME(3) COMMENT 'Creation timestamp',
                `updated_at` DATETIME(6) COMMENT 'Update timestamp',
                `deleted_at` DATETIME(3),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='Iñigo''s table — 雪 {{fields}} ?';

            SET v_created = TRUE;

            SELECT COUNT(*)
            INTO v_total_tables
            FROM information_schema.TABLES
            WHERE BINARY TABLE_SCHEMA = DATABASE();

            IF v_total_tables <> 10 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Unexpected schema after replay table creation.';
            END IF;

            -- Compare table metadata and comments byte for byte.

            SELECT COUNT(*)
            INTO v_matches
            FROM information_schema.TABLES AS s
            INNER JOIN information_schema.TABLES AS r
                ON BINARY r.TABLE_SCHEMA = BINARY s.TABLE_SCHEMA
                AND BINARY r.TABLE_NAME = 'ofw_c17b4b_collation_replay'
            WHERE BINARY s.TABLE_SCHEMA = DATABASE()
                AND BINARY s.TABLE_NAME = 'orm_contract_schema__Records'
                AND BINARY s.ENGINE = BINARY r.ENGINE
                AND BINARY s.TABLE_TYPE = BINARY r.TABLE_TYPE
                AND BINARY s.TABLE_COLLATION = BINARY r.TABLE_COLLATION
                AND HEX(CONVERT(s.TABLE_COMMENT USING utf8mb4))
                    = HEX(CONVERT(r.TABLE_COMMENT USING utf8mb4));

            IF v_matches <> 1 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Replayed table metadata does not match.';
            END IF;

            SELECT 'PASS: table metadata and comment.' AS RESULT;

            -- Both tables must contain exactly five columns.

            SELECT COUNT(*), COUNT(DISTINCT BINARY TABLE_NAME)
            INTO v_matches, v_distinct_tables
            FROM information_schema.COLUMNS
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME IN (
                    'orm_contract_schema__Records',
                    'ofw_c17b4b_collation_replay'
                );

            IF v_matches <> 10 OR v_distinct_tables <> 2 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Unexpected number of schema metadata columns.';
            END IF;

            -- Compare physical column definitions by ordinal position.

            SELECT COUNT(*)
            INTO v_matches
            FROM information_schema.COLUMNS AS s
            INNER JOIN information_schema.COLUMNS AS r
                ON BINARY r.TABLE_SCHEMA = BINARY s.TABLE_SCHEMA
                AND BINARY r.TABLE_NAME = 'ofw_c17b4b_collation_replay'
                AND r.ORDINAL_POSITION = s.ORDINAL_POSITION
            WHERE BINARY s.TABLE_SCHEMA = DATABASE()
                AND BINARY s.TABLE_NAME = 'orm_contract_schema__Records'
                AND BINARY s.COLUMN_NAME = BINARY r.COLUMN_NAME
                AND BINARY s.COLUMN_TYPE = BINARY r.COLUMN_TYPE
                AND BINARY s.DATA_TYPE = BINARY r.DATA_TYPE
                AND BINARY s.IS_NULLABLE = BINARY r.IS_NULLABLE
                AND (BINARY s.COLUMN_DEFAULT <=> BINARY r.COLUMN_DEFAULT)
                AND (s.CHARACTER_MAXIMUM_LENGTH <=> r.CHARACTER_MAXIMUM_LENGTH)
                AND (s.CHARACTER_OCTET_LENGTH <=> r.CHARACTER_OCTET_LENGTH)
                AND (s.NUMERIC_PRECISION <=> r.NUMERIC_PRECISION)
                AND (s.NUMERIC_SCALE <=> r.NUMERIC_SCALE)
                AND (s.DATETIME_PRECISION <=> r.DATETIME_PRECISION)
                AND (BINARY s.CHARACTER_SET_NAME <=> BINARY r.CHARACTER_SET_NAME)
                AND (BINARY s.COLLATION_NAME <=> BINARY r.COLLATION_NAME)
                AND BINARY s.COLUMN_KEY = BINARY r.COLUMN_KEY
                AND BINARY s.EXTRA = BINARY r.EXTRA
                AND BINARY s.IS_GENERATED = BINARY r.IS_GENERATED
                AND (
                    BINARY s.GENERATION_EXPRESSION
                    <=> BINARY r.GENERATION_EXPRESSION
                )
                AND HEX(CONVERT(s.COLUMN_COMMENT USING utf8mb4))
                    = HEX(CONVERT(r.COLUMN_COMMENT USING utf8mb4));

            IF v_matches <> 5 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Replayed column metadata does not match.';
            END IF;

            SELECT 'PASS: all five column definitions and comments.' AS RESULT;

            -- Verify that each table has exactly one index entry,
            -- corresponding to the single-column primary key.

            SELECT
                COUNT(*),
                COUNT(DISTINCT BINARY TABLE_NAME),
                COALESCE(
                    SUM(
                        BINARY INDEX_NAME = 'PRIMARY'
                        AND BINARY COLUMN_NAME = 'id'
                        AND NON_UNIQUE = 0
                        AND SEQ_IN_INDEX = 1
                        AND INDEX_TYPE = 'BTREE'
                        AND SUB_PART IS NULL
                    ),
                    0
                )
            INTO v_total_tables, v_distinct_tables, v_matches
            FROM information_schema.STATISTICS
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME IN (
                    'orm_contract_schema__Records',
                    'ofw_c17b4b_collation_replay'
                );

            IF v_total_tables <> 2
                OR v_distinct_tables <> 2
                OR v_matches <> 2 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Unexpected replayed index metadata.';
            END IF;

            SELECT 'PASS: primary key index metadata.' AS RESULT;

            -- Verify that no additional table constraints were introduced.

            SELECT
                COUNT(*),
                COUNT(DISTINCT BINARY TABLE_NAME),
                COALESCE(
                    SUM(
                        BINARY CONSTRAINT_NAME = 'PRIMARY'
                        AND CONSTRAINT_TYPE = 'PRIMARY KEY'
                    ),
                    0
                )
            INTO v_total_tables, v_distinct_tables, v_matches
            FROM information_schema.TABLE_CONSTRAINTS
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME IN (
                    'orm_contract_schema__Records',
                    'ofw_c17b4b_collation_replay'
                );

            IF v_total_tables <> 2
                OR v_distinct_tables <> 2
                OR v_matches <> 2 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Unexpected replayed table constraints.';
            END IF;

            SELECT 'PASS: table constraints.' AS RESULT;

            -- Report the physical metadata recovered from both tables.

            SELECT
                TABLE_NAME,
                ENGINE,
                TABLE_COLLATION,
                HEX(CONVERT(TABLE_COMMENT USING utf8mb4)) AS COMMENT_HEX
            FROM information_schema.TABLES
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME IN (
                    'orm_contract_schema__Records',
                    'ofw_c17b4b_collation_replay'
                )
            ORDER BY TABLE_NAME;

            SELECT
                TABLE_NAME,
                ORDINAL_POSITION,
                COLUMN_NAME,
                COLUMN_TYPE,
                CHARACTER_SET_NAME,
                COLLATION_NAME,
                HEX(CONVERT(COLUMN_COMMENT USING utf8mb4)) AS COMMENT_HEX
            FROM information_schema.COLUMNS
            WHERE BINARY TABLE_SCHEMA = DATABASE()
                AND BINARY TABLE_NAME IN (
                    'orm_contract_schema__Records',
                    'ofw_c17b4b_collation_replay'
                )
            ORDER BY ORDINAL_POSITION, TABLE_NAME;

            IF EXISTS (
                SELECT 1
                FROM `ofw10_orm_contract_test`.`ofw_c17b4b_collation_replay`
            ) THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'The replay table must be empty.';
            END IF;

            -- Remove only the replay table created by this execution.

            DROP TABLE `ofw10_orm_contract_test`.`ofw_c17b4b_collation_replay`;

            SET v_created = FALSE;

            SELECT 'PASS: replay table removed.' AS RESULT;

        ELSE

            SELECT 'POSTCHECK OK: nine original fixture tables are empty; replay table absent.' AS RESULT;

        END IF;

        SET v_phase = v_phase + 1;

    END WHILE;

    IF COALESCE(
        RELEASE_LOCK('ofw10_orm_s05_contract'),
        0
    ) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Could not release ORM contract lock.';
    END IF;

    SET v_lock_acquired = FALSE;

    SELECT 'LOCK RELEASED.' AS RESULT;

END//

DELIMITER ;

SET SESSION sql_mode = @ofw_s06_original_sql_mode;

SET @ofw_s06_collation_replay = NULL;
SET @ofw_s06_replay_mode = NULL;
SET @ofw_s06_original_sql_mode = NULL;
SET @ofw_s06_base_sql_mode = NULL;

SELECT 'MIXED-COLLATION SCHEMA REPLAY COMPLETE.' AS RESULT;
