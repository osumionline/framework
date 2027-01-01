-- OFW 10 C1.7c.6c native constraint DDL replay.
-- Run only against the authorized dedicated ORM test database.
-- The replay schema must not exist before execution.

SET @ofw_c17c6c_created = 0;
SET @ofw_c17c6c_original_mode = @@SESSION.sql_mode;

SET @ofw_c17c6c_base_mode = TRIM(
    BOTH ',' FROM REPLACE(
        CONCAT(',', @@SESSION.sql_mode, ','),
        ',NO_BACKSLASH_ESCAPES,',
        ','
    )
);

SET SESSION sql_mode = CASE @ofw_c17c6c_mode
    WHEN 'standard' THEN @ofw_c17c6c_base_mode
    WHEN 'no_backslash_escapes' THEN CONCAT_WS(
        ',',
        NULLIF(@ofw_c17c6c_base_mode, ''),
        'NO_BACKSLASH_ESCAPES'
    )
    ELSE @ofw_c17c6c_original_mode
END;

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_lock_acquired BOOLEAN DEFAULT FALSE;
    DECLARE v_total INT DEFAULT 0;
    DECLARE v_matches INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF v_lock_acquired
            AND IS_USED_LOCK('ofw10_orm_s05_contract') = CONNECTION_ID() THEN
            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        RESIGNAL;
    END;

    IF BINARY COALESCE(@ofw_c17c6c_authorization, '')
        <> 'I_ALLOW_S06_CONSTRAINT_REPLAY' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit constraint replay authorization is required.';
    END IF;

    IF BINARY COALESCE(@ofw_c17c6c_mode, '') NOT IN (
        'standard', 'no_backslash_escapes'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unsupported replay SQL mode.';
    END IF;

    IF BINARY COALESCE(DATABASE(), '') <> 'ofw10_orm_contract_test'
        OR BINARY CURRENT_USER() <> 'root@localhost' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected administrative connection identity.';
    END IF;

    IF @@lower_case_table_names <> 0
        OR @@SESSION.character_set_client <> 'utf8mb4'
        OR @@SESSION.character_set_connection <> 'utf8mb4' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected server or connection configuration.';
    END IF;

    IF @@SESSION.autocommit <> 1
        OR @@SESSION.in_transaction <> 0
        OR @@SESSION.foreign_key_checks <> 1
        OR @@SESSION.check_constraint_checks <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'An authorized autocommit session is required.';
    END IF;

    IF @@SESSION.lock_wait_timeout > 5
        OR @@SESSION.innodb_lock_wait_timeout > 5 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bounded lock wait timeouts are required.';
    END IF;

    IF FIND_IN_SET('STRICT_TRANS_TABLES', @@SESSION.sql_mode) = 0
        AND FIND_IN_SET('STRICT_ALL_TABLES', @@SESSION.sql_mode) = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Strict MariaDB SQL mode is required.';
    END IF;

    IF (
        @ofw_c17c6c_mode = 'standard'
        AND FIND_IN_SET('NO_BACKSLASH_ESCAPES', @@SESSION.sql_mode) <> 0
    ) OR (
        @ofw_c17c6c_mode = 'no_backslash_escapes'
        AND FIND_IN_SET('NO_BACKSLASH_ESCAPES', @@SESSION.sql_mode) = 0
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected effective SQL mode.';
    END IF;

    IF COALESCE(GET_LOCK('ofw10_orm_s05_contract', 0), 0) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ORM contract lock is already held.';
    END IF;

    SET v_lock_acquired = TRUE;

    IF EXISTS (
        SELECT 1
        FROM information_schema.SCHEMATA
        WHERE BINARY SCHEMA_NAME = 'ofw10_orm_constraint_replay'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replay schema already exists. Manual inspection required.';
    END IF;

    SELECT COUNT(*),
        COALESCE(SUM(
            BINARY TABLE_NAME IN (
                'orm_contract_constraint_customers',
                'orm_contract_constraint_orders',
                'orm_contract_constraint_regions',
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

    IF v_total <> 12 OR v_matches <> 12 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected original ORM contract schema.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM information_schema.TRIGGERS
        WHERE BINARY TRIGGER_SCHEMA = DATABASE()
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected original fixture triggers.';
    END IF;

    IF EXISTS (SELECT 1 FROM `orm_contract_constraint_customers`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_orders`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_regions`)
        OR EXISTS (SELECT 1 FROM `orm_contract_generated_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_json_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_memberships`)
        OR EXISTS (SELECT 1 FROM `orm_contract_numeric_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_schema__Records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_text_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_timestamps`)
        OR EXISTS (SELECT 1 FROM `orm_contract_unsigned_records`) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Original fixture tables must be empty.';
    END IF;

    SELECT
        'PRECHECK OK' AS RESULT,
        @ofw_c17c6c_mode AS REPLAY_MODE,
        VERSION() AS SERVER_VERSION,
        @@SESSION.sql_mode AS SQL_MODE;

    -- Keep the advisory lock for the following DDL statements.
END//

DELIMITER ;

CREATE DATABASE `ofw10_orm_constraint_replay`
    DEFAULT CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

SET @ofw_c17c6c_created = 1;

USE `ofw10_orm_constraint_replay`;

-- BEGIN GENERATED DDL
CREATE TABLE `orm_contract_constraint_customers` (
  `tenant_id` INT NOT NULL,
  `code` VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` DATETIME(3),
  `updated_at` DATETIME(3),
  PRIMARY KEY (`tenant_id`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `orm_contract_constraint_regions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME(3),
  `updated_at` DATETIME(3),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `orm_contract_constraint_orders` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `tenant_id` INT NOT NULL,
  `customer_code` VARCHAR(30) COLLATE utf8mb4_unicode_ci,
  `region_id` INT,
  `order_code` VARCHAR(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` DATETIME(3),
  `updated_at` DATETIME(3),
  PRIMARY KEY (`id`),
  KEY `idx_c17_customer` USING BTREE (`tenant_id`, `customer_code`, `created_at`),
  KEY `idx_c17_region` USING BTREE (`region_id`),
  UNIQUE KEY `uq_c17_order_code` USING BTREE (`tenant_id`, `order_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `orm_contract_constraint_orders`
  ADD CONSTRAINT `fk_c17_customer` FOREIGN KEY (`tenant_id`, `customer_code`) REFERENCES `orm_contract_constraint_customers` (`tenant_id`, `code`) ON DELETE RESTRICT ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_c17_region` FOREIGN KEY (`region_id`) REFERENCES `orm_contract_constraint_regions` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;
-- END GENERATED DDL

USE `ofw10_orm_contract_test`;

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_source VARCHAR(64) DEFAULT 'ofw10_orm_contract_test';
    DECLARE v_replay VARCHAR(64) DEFAULT 'ofw10_orm_constraint_replay';
    DECLARE v_total INT DEFAULT 0;
    DECLARE v_matches INT DEFAULT 0;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        IF IS_USED_LOCK('ofw10_orm_s05_contract') = CONNECTION_ID() THEN
            DO RELEASE_LOCK('ofw10_orm_s05_contract');
        END IF;

        -- Preserve the replay schema for manual inspection.
        RESIGNAL;
    END;

    IF BINARY COALESCE(DATABASE(), '') <> v_source
        OR BINARY CURRENT_USER() <> 'root@localhost'
        OR BINARY COALESCE(@ofw_c17c6c_authorization, '')
            <> 'I_ALLOW_S06_CONSTRAINT_REPLAY'
        OR COALESCE(@ofw_c17c6c_created, 0) <> 1
        OR COALESCE(IS_USED_LOCK('ofw10_orm_s05_contract'), 0)
            <> CONNECTION_ID() THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected replay verification context.';
    END IF;

    -- Verify replay table inventory.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = v_replay;

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.TABLES s
    JOIN information_schema.TABLES r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.TABLE_SCHEMA = v_replay
    WHERE BINARY s.TABLE_SCHEMA = v_source
        AND BINARY s.TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        )
        AND s.ENGINE = 'InnoDB'
        AND r.ENGINE = 'InnoDB'
        AND s.TABLE_TYPE = 'BASE TABLE'
        AND r.TABLE_TYPE = 'BASE TABLE'
        AND BINARY s.TABLE_COLLATION = BINARY r.TABLE_COLLATION
        AND BINARY s.TABLE_COMMENT = BINARY r.TABLE_COMMENT;

    IF v_total <> 3 OR v_matches <> 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replayed table metadata does not match.';
    END IF;

    SELECT 'PASS: table metadata.' AS RESULT;

    -- Verify column metadata, allowing only the known automatic
    -- timestamp nullability difference.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.COLUMNS
    WHERE BINARY TABLE_SCHEMA IN (v_source, v_replay)
        AND BINARY TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        );

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.COLUMNS s
    JOIN information_schema.COLUMNS r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.COLUMN_NAME = BINARY s.COLUMN_NAME
        AND r.ORDINAL_POSITION = s.ORDINAL_POSITION
        AND BINARY r.TABLE_SCHEMA = v_replay
    WHERE BINARY s.TABLE_SCHEMA = v_source
        AND BINARY s.TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        )
        AND BINARY s.COLUMN_TYPE = BINARY r.COLUMN_TYPE
        AND BINARY s.DATA_TYPE = BINARY r.DATA_TYPE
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
        AND BINARY s.COLUMN_COMMENT = BINARY r.COLUMN_COMMENT
        AND (
            (
                BINARY s.COLUMN_NAME IN ('created_at', 'updated_at')
                AND s.IS_NULLABLE = 'NO'
                AND r.IS_NULLABLE = 'YES'
                AND (
                    s.COLUMN_DEFAULT IS NULL
                    OR BINARY s.COLUMN_DEFAULT = 'NULL'
                )
                AND (
                    r.COLUMN_DEFAULT IS NULL
                    OR BINARY r.COLUMN_DEFAULT = 'NULL'
                )
            )
            OR (
                BINARY s.COLUMN_NAME NOT IN ('created_at', 'updated_at')
                AND s.IS_NULLABLE = r.IS_NULLABLE
                AND (BINARY s.COLUMN_DEFAULT <=> BINARY r.COLUMN_DEFAULT)
            )
        );

    IF v_total <> 28 OR v_matches <> 14 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected replayed column metadata difference.';
    END IF;

    SELECT 'PASS: column metadata with known timestamp exception.' AS RESULT;

    -- Verify all primary and secondary index entries.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.STATISTICS
    WHERE BINARY TABLE_SCHEMA IN (v_source, v_replay)
        AND BINARY TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        );

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.STATISTICS s
    JOIN information_schema.STATISTICS r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.INDEX_NAME = BINARY s.INDEX_NAME
        AND r.SEQ_IN_INDEX = s.SEQ_IN_INDEX
        AND BINARY r.TABLE_SCHEMA = v_replay
    WHERE BINARY s.TABLE_SCHEMA = v_source
        AND BINARY s.TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        )
        AND BINARY s.COLUMN_NAME = BINARY r.COLUMN_NAME
        AND s.NON_UNIQUE = r.NON_UNIQUE
        AND BINARY s.INDEX_TYPE = BINARY r.INDEX_TYPE
        AND (BINARY s.COLLATION <=> BINARY r.COLLATION)
        AND (s.SUB_PART <=> r.SUB_PART)
        AND (BINARY s.PACKED <=> BINARY r.PACKED)
        AND BINARY s.IGNORED = BINARY r.IGNORED
        AND BINARY s.COMMENT = BINARY r.COMMENT
        AND BINARY s.INDEX_COMMENT = BINARY r.INDEX_COMMENT;

    IF v_total <> 20 OR v_matches <> 10 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replayed index metadata does not match.';
    END IF;

    SELECT 'PASS: primary and secondary index metadata.' AS RESULT;

    -- Verify constraint names and types.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE BINARY TABLE_SCHEMA IN (v_source, v_replay)
        AND BINARY TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        );

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.TABLE_CONSTRAINTS s
    JOIN information_schema.TABLE_CONSTRAINTS r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.CONSTRAINT_NAME = BINARY s.CONSTRAINT_NAME
        AND BINARY r.TABLE_SCHEMA = v_replay
    WHERE BINARY s.TABLE_SCHEMA = v_source
        AND BINARY s.TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        )
        AND BINARY s.CONSTRAINT_TYPE = BINARY r.CONSTRAINT_TYPE;

    IF v_total <> 12 OR v_matches <> 6 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replayed table constraints do not match.';
    END IF;

    SELECT 'PASS: table constraint identities and types.' AS RESULT;

    -- Verify foreign key identities and referential actions.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE BINARY CONSTRAINT_SCHEMA IN (v_source, v_replay);

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.REFERENTIAL_CONSTRAINTS s
    JOIN information_schema.REFERENTIAL_CONSTRAINTS r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.CONSTRAINT_NAME = BINARY s.CONSTRAINT_NAME
        AND BINARY r.CONSTRAINT_SCHEMA = v_replay
    WHERE BINARY s.CONSTRAINT_SCHEMA = v_source
        AND BINARY s.REFERENCED_TABLE_NAME = BINARY r.REFERENCED_TABLE_NAME
        AND BINARY s.MATCH_OPTION = BINARY r.MATCH_OPTION
        AND BINARY s.DELETE_RULE = BINARY r.DELETE_RULE
        AND BINARY s.UPDATE_RULE = BINARY r.UPDATE_RULE
        AND BINARY s.UNIQUE_CONSTRAINT_SCHEMA = v_source
        AND BINARY r.UNIQUE_CONSTRAINT_SCHEMA = v_replay
        AND (
            BINARY s.UNIQUE_CONSTRAINT_NAME
            <=> BINARY r.UNIQUE_CONSTRAINT_NAME
        );

    IF v_total <> 4 OR v_matches <> 2 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replayed foreign key metadata does not match.';
    END IF;

    SELECT 'PASS: foreign key identities and referential actions.' AS RESULT;

    -- Verify the ordered local and referenced FK columns.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.KEY_COLUMN_USAGE
    WHERE BINARY CONSTRAINT_SCHEMA IN (v_source, v_replay)
        AND REFERENCED_TABLE_NAME IS NOT NULL;

    SELECT COUNT(*)
    INTO v_matches
    FROM information_schema.KEY_COLUMN_USAGE s
    JOIN information_schema.KEY_COLUMN_USAGE r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.CONSTRAINT_NAME = BINARY s.CONSTRAINT_NAME
        AND r.ORDINAL_POSITION = s.ORDINAL_POSITION
        AND BINARY r.CONSTRAINT_SCHEMA = v_replay
    WHERE BINARY s.CONSTRAINT_SCHEMA = v_source
        AND s.REFERENCED_TABLE_NAME IS NOT NULL
        AND BINARY s.COLUMN_NAME = BINARY r.COLUMN_NAME
        AND BINARY s.REFERENCED_TABLE_SCHEMA = v_source
        AND BINARY r.REFERENCED_TABLE_SCHEMA = v_replay
        AND BINARY s.REFERENCED_TABLE_NAME = BINARY r.REFERENCED_TABLE_NAME
        AND BINARY s.REFERENCED_COLUMN_NAME = BINARY r.REFERENCED_COLUMN_NAME
        AND (
            s.POSITION_IN_UNIQUE_CONSTRAINT
            <=> r.POSITION_IN_UNIQUE_CONSTRAINT
        );

    IF v_total <> 6 OR v_matches <> 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replayed foreign key columns do not match.';
    END IF;

    SELECT 'PASS: ordered foreign key columns.' AS RESULT;

    -- Report the known timestamp difference explicitly.

    SELECT
        s.TABLE_NAME,
        s.COLUMN_NAME,
        s.IS_NULLABLE AS ORIGINAL_NULLABLE,
        r.IS_NULLABLE AS REPLAY_NULLABLE
    FROM information_schema.COLUMNS s
    JOIN information_schema.COLUMNS r
        ON BINARY r.TABLE_NAME = BINARY s.TABLE_NAME
        AND BINARY r.COLUMN_NAME = BINARY s.COLUMN_NAME
        AND BINARY r.TABLE_SCHEMA = v_replay
    WHERE BINARY s.TABLE_SCHEMA = v_source
        AND s.IS_NULLABLE <> r.IS_NULLABLE
    ORDER BY BINARY s.TABLE_NAME, s.ORDINAL_POSITION;

    -- Only remove the replay schema created by this execution.

    IF EXISTS (
        SELECT 1
        FROM information_schema.TRIGGERS
        WHERE BINARY TRIGGER_SCHEMA = v_replay
    ) OR EXISTS (
        SELECT 1
        FROM information_schema.ROUTINES
        WHERE BINARY ROUTINE_SCHEMA = v_replay
    ) OR EXISTS (
        SELECT 1
        FROM information_schema.EVENTS
        WHERE BINARY EVENT_SCHEMA = v_replay
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected replay schema objects.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM `ofw10_orm_constraint_replay`.`orm_contract_constraint_customers`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_constraint_replay`.`orm_contract_constraint_orders`
    ) OR EXISTS (
        SELECT 1
        FROM `ofw10_orm_constraint_replay`.`orm_contract_constraint_regions`
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replay fixture tables must be empty.';
    END IF;

    DROP DATABASE `ofw10_orm_constraint_replay`;

    SET @ofw_c17c6c_created = 0;

    IF EXISTS (
        SELECT 1
        FROM information_schema.SCHEMATA
        WHERE BINARY SCHEMA_NAME = v_replay
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Replay schema cleanup failed.';
    END IF;

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = v_source;

    IF v_total <> 12 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected final original schema inventory.';
    END IF;

    IF EXISTS (SELECT 1 FROM `orm_contract_constraint_customers`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_orders`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_regions`)
        OR EXISTS (SELECT 1 FROM `orm_contract_generated_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_json_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_memberships`)
        OR EXISTS (SELECT 1 FROM `orm_contract_numeric_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_schema__Records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_text_records`)
        OR EXISTS (SELECT 1 FROM `orm_contract_timestamps`)
        OR EXISTS (SELECT 1 FROM `orm_contract_unsigned_records`) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Original fixture tables must remain empty.';
    END IF;

    IF COALESCE(RELEASE_LOCK('ofw10_orm_s05_contract'), 0) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Could not release ORM contract lock.';
    END IF;

    SELECT 'POSTCHECK OK: original fixtures preserved; replay schema removed.' AS RESULT;
END//

DELIMITER ;

SET SESSION sql_mode = @ofw_c17c6c_original_mode;

SET @ofw_c17c6c_authorization = NULL;
SET @ofw_c17c6c_mode = NULL;
SET @ofw_c17c6c_created = NULL;
SET @ofw_c17c6c_original_mode = NULL;
SET @ofw_c17c6c_base_mode = NULL;

SELECT 'CONSTRAINT DDL REPLAY COMPLETE.' AS RESULT;