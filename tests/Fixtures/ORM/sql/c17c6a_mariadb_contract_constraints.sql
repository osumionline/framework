-- OFW 10 C1.7c.6a native index and foreign key fixtures.
-- Run only against the authorized dedicated ORM test database.
-- Requires explicit administrative DDL authorization.
-- Never execute while another process uses the contract database.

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

        -- DDL is not transactional. Leave unexpected partial
        -- changes available for manual administrative inspection.
        RESIGNAL;
    END;

    IF BINARY COALESCE(@ofw_s06_constraint_fixture_ddl, '')
        <> 'I_ALLOW_S06_CONSTRAINT_FIXTURE_DDL' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Explicit constraint fixture authorization is required.';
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

    IF @@SESSION.autocommit <> 1
        OR @@SESSION.in_transaction <> 0 THEN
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

    -- Verify the exact original fixture inventory.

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
            SET MESSAGE_TEXT = 'Unexpected original ORM contract schema.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM information_schema.TRIGGERS
        WHERE BINARY TRIGGER_SCHEMA = DATABASE()
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected ORM contract triggers.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE BINARY CONSTRAINT_SCHEMA = DATABASE()
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected existing foreign keys.';
    END IF;

    IF EXISTS (SELECT 1 FROM `orm_contract_generated_records`)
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

    -- Create the referenced tables first.

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_constraint_customers` (
        `tenant_id` INT NOT NULL,
        `code` VARCHAR(30) NOT NULL,
        `created_at` DATETIME(3) NOT NULL,
        `updated_at` DATETIME(3) NOT NULL,
        PRIMARY KEY (`tenant_id`, `code`)
    ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
        COLLATE=utf8mb4_unicode_ci;

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_constraint_regions` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `created_at` DATETIME(3) NOT NULL,
        `updated_at` DATETIME(3) NOT NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
        COLLATE=utf8mb4_unicode_ci;

    -- Create the referencing table and explicit indexes.

    CREATE TABLE `ofw10_orm_contract_test`.`orm_contract_constraint_orders` (
        `id` INT NOT NULL AUTO_INCREMENT,
        `tenant_id` INT NOT NULL,
        `customer_code` VARCHAR(30) NULL,
        `region_id` INT NULL,
        `order_code` VARCHAR(32) NOT NULL,
        `created_at` DATETIME(3) NOT NULL,
        `updated_at` DATETIME(3) NOT NULL,

        PRIMARY KEY (`id`),

        KEY `idx_c17_customer` USING BTREE (
            `tenant_id`,
            `customer_code`,
            `created_at`
        ),

        KEY `idx_c17_region` USING BTREE (
            `region_id`
        ),

        UNIQUE KEY `uq_c17_order_code` USING BTREE (
            `tenant_id`,
            `order_code`
        ),

        CONSTRAINT `fk_c17_customer`
            FOREIGN KEY (`tenant_id`, `customer_code`)
            REFERENCES `orm_contract_constraint_customers` (`tenant_id`, `code`)
            ON DELETE RESTRICT
            ON UPDATE CASCADE,

        CONSTRAINT `fk_c17_region`
            FOREIGN KEY (`region_id`)
            REFERENCES `orm_contract_constraint_regions` (`id`)
            ON DELETE SET NULL
            ON UPDATE RESTRICT

    ) ENGINE=InnoDB
        DEFAULT CHARSET=utf8mb4
        COLLATE=utf8mb4_unicode_ci;

    -- Verify the resulting fixture inventory.

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.TABLES
    WHERE BINARY TABLE_SCHEMA = DATABASE();

    IF v_total <> 12 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected schema after fixture creation.';
    END IF;

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE BINARY CONSTRAINT_SCHEMA = DATABASE();

    IF v_total <> 2 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected foreign key count.';
    END IF;

    SELECT COUNT(*)
    INTO v_total
    FROM information_schema.STATISTICS
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        );

    IF v_total <> 10 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Unexpected index metadata row count.';
    END IF;

    IF EXISTS (SELECT 1 FROM `orm_contract_constraint_customers`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_orders`)
        OR EXISTS (SELECT 1 FROM `orm_contract_constraint_regions`) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'New fixture tables must be empty.';
    END IF;

    SELECT
        TABLE_NAME,
        INDEX_NAME,
        NON_UNIQUE,
        SEQ_IN_INDEX,
        COLUMN_NAME,
        INDEX_TYPE
    FROM information_schema.STATISTICS
    WHERE BINARY TABLE_SCHEMA = DATABASE()
        AND BINARY TABLE_NAME IN (
            'orm_contract_constraint_customers',
            'orm_contract_constraint_orders',
            'orm_contract_constraint_regions'
        )
    ORDER BY BINARY TABLE_NAME, BINARY INDEX_NAME, SEQ_IN_INDEX;

    SELECT
        TABLE_NAME,
        CONSTRAINT_NAME,
        REFERENCED_TABLE_NAME,
        MATCH_OPTION,
        DELETE_RULE,
        UPDATE_RULE
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE BINARY CONSTRAINT_SCHEMA = DATABASE()
    ORDER BY BINARY TABLE_NAME, BINARY CONSTRAINT_NAME;

    IF COALESCE(RELEASE_LOCK('ofw10_orm_s05_contract'), 0) <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Could not release ORM contract lock.';
    END IF;

    SET v_lock_acquired = FALSE;
END//

DELIMITER ;

SET @ofw_s06_constraint_fixture_ddl = NULL;

SELECT 'PASS: Constraint fixtures provisioned' AS RESULT;