<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\ODeletedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelDatabaseManagedMetadataTest extends TestCase {
    /**
     * Provide supported database-managed field configurations.
     *
     * @return array<string, array{bool, string|null, bool}>
     */
    public static function fieldModes(): array {
        return [
            'ordinary' => [
                false,
                null,
                false
            ],
            'externally managed' => [
                true,
                null,
                true
            ],
            'virtual' => [
                false,
                OField::VIRTUAL,
                true
            ],
            'stored' => [
                false,
                OField::STORED,
                true
            ],
            'explicitly managed and generated' => [
                true,
                OField::STORED,
                true
            ]
        ];
    }

    /**
     * Verify that generated columns imply database management.
     *
     * @param bool $database_managed Declared management flag.
     * @param string|null $generated Declared generation mode.
     * @param bool $expected_managed Expected effective management flag.
     */
    #[DataProvider('fieldModes')]
    public function testFieldModes(
        bool $database_managed,
        ?string $generated,
        bool $expected_managed
    ): void {
        $field = new OField(
            type: OField::INT,
            database_managed: $database_managed,
            generated: $generated
        );

        self::assertSame(
            $expected_managed,
            $field->database_managed
        );

        self::assertSame($generated, $field->generated);
    }

    /**
     * Provide unsupported generated column modes.
     *
     * @return array<string, array{string}>
     */
    public static function invalidGenerationModes(): array {
        return [
            'empty' => [''],
            'lowercase' => ['virtual'],
            'noncanonical alias' => ['PERSISTENT'],
            'SQL expression' => ['AS (1)']
        ];
    }

    /**
     * Verify that only canonical generation modes are accepted.
     *
     * @param string $generated Invalid generation mode.
     */
    #[DataProvider('invalidGenerationModes')]
    public function testInvalidGenerationModeIsRejected(
        string $generated
    ): void {
        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage(
            'Generated column mode must be OField::VIRTUAL or OField::STORED.'
        );

        new OField(
            type: OField::INT,
            generated: $generated
        );
    }

    /**
     * Provide incompatible database-managed attribute definitions.
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidAttributeDefinitions(): array {
        return [
            'generated integer default' => [
                [
                    'type' => OField::INT,
                    'generated' => OField::VIRTUAL,
                    'default' => 0
                ],
                'A database-managed field cannot define an ORM default.'
            ],
            'managed boolean default' => [
                [
                    'type' => OField::BOOL,
                    'database_managed' => true,
                    'default' => false
                ],
                'A database-managed field cannot define an ORM default.'
            ],
            'managed empty string default' => [
                [
                    'type' => OField::VARCHAR,
                    'database_managed' => true,
                    'default' => ''
                ],
                'A database-managed field cannot define an ORM default.'
            ],
            'managed dynamic timestamp default' => [
                [
                    'type' => OField::DATETIME,
                    'database_managed' => true,
                    'default' => OField::CURRENT_TIMESTAMP
                ],
                'A database-managed field cannot define an ORM default.'
            ],
            'generated foreign key' => [
                [
                    'type' => OField::INT,
                    'generated' => OField::STORED,
                    'ref' => 'parent.id'
                ],
                'A generated field cannot define a foreign key reference.'
            ]
        ];
    }

    /**
     * Verify that incompatible attribute arguments are rejected.
     *
     * @param array<string, mixed> $arguments Attribute arguments.
     * @param string $message Expected exception message.
     */
    #[DataProvider('invalidAttributeDefinitions')]
    public function testInvalidAttributeDefinitionIsRejected(
        array $arguments,
        string $message
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new OField(...$arguments);
    }

    /**
     * Verify effective database-managed model metadata.
     */
    public function testDatabaseManagedModelMetadata(): void {
        $model = new DatabaseManagedMetadataModel();

        $schema = $model->getModel();

        $fields = $schema['fields'];

        self::assertSame(
            [
                'virtual_amount',
                'stored_value',
                'processed_at',
                'inferred_text',
                'uninitialized_value'
            ],
            $schema['database_managed_fields']
        );

        self::assertSame(
            ['id'],
            $schema['primary_key']
        );

        self::assertSame(
            OField::DECIMAL,
            $fields['virtual_amount']['type']
        );

        self::assertTrue(
            $fields['virtual_amount']['database_managed']
        );

        self::assertSame(
            OField::VIRTUAL,
            $fields['virtual_amount']['generated']
        );

        self::assertSame(
            12,
            $fields['virtual_amount']['precision']
        );

        self::assertSame(
            2,
            $fields['virtual_amount']['scale']
        );

        self::assertFalse(
            $fields['virtual_amount']['nullable']
        );

        self::assertFalse(
            $fields['virtual_amount']['visible']
        );

        self::assertSame(
            OField::BIGINT,
            $fields['stored_value']['type']
        );

        self::assertTrue(
            $fields['stored_value']['unsigned']
        );

        self::assertTrue(
            $fields['stored_value']['database_managed']
        );

        self::assertSame(
            OField::STORED,
            $fields['stored_value']['generated']
        );

        self::assertSame(
            OField::DATETIME,
            $fields['processed_at']['type']
        );

        self::assertSame(
            3,
            $fields['processed_at']['timestamp_precision']
        );

        self::assertTrue(
            $fields['processed_at']['database_managed']
        );

        self::assertNull(
            $fields['processed_at']['generated']
        );

        self::assertSame(
            OField::VARCHAR,
            $fields['inferred_text']['type']
        );

        self::assertSame(
            24,
            $fields['inferred_text']['max']
        );

        self::assertSame(
            OField::VIRTUAL,
            $fields['inferred_text']['generated']
        );

        foreach ($schema['database_managed_fields'] as $field_name) {
            self::assertNull(
                $fields[$field_name]['default']
            );

            self::assertNull($model->$field_name);
        }

        self::assertSame(
            $schema,
            new DatabaseManagedMetadataModel()->getModel()
        );
    }

    /**
     * Verify that ordinary fields, primary keys and automatic
     * timestamps remain outside the database-managed contract.
     */
    public function testOrdinaryModelMetadataRemainsCompatible(): void {
        $model = new DatabaseManagedMetadataOrdinaryModel();

        $schema = $model->getModel();

        self::assertSame(
            [],
            $schema['database_managed_fields']
        );

        foreach ($schema['fields'] as $field) {
            self::assertFalse($field['database_managed']);
            self::assertNull($field['generated']);
        }

        self::assertTrue(
            $schema['fields']['id']['auto_increment']
        );

        self::assertSame(
            'ordinary',
            $schema['fields']['label']['default']
        );

        self::assertStringContainsString(
            "DEFAULT 'ordinary'",
            $model->toSQL()
        );
    }

    /**
     * Provide invalid database-managed model definitions.
     *
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function invalidModelDefinitions(): array {
        return [
            'generated property default' => [
                DatabaseManagedMetadataInvalidGeneratedDefaultModel::class,
                "Database-managed field 'value' cannot define a PHP property default."
            ],
            'managed property default' => [
                DatabaseManagedMetadataInvalidManagedDefaultModel::class,
                "Database-managed field 'value' cannot define a PHP property default."
            ],
            'PHP readonly property' => [
                DatabaseManagedMetadataReadonlyModel::class,
                "Database-managed field 'value' cannot use a PHP readonly property."
            ],
            'combined primary key attribute' => [
                DatabaseManagedMetadataPrimaryKeyModel::class,
                "Model property 'value' cannot define more than one ORM field attribute."
            ],
            'combined timestamp attribute' => [
                DatabaseManagedMetadataTimestampModel::class,
                "Model property 'value' cannot define more than one ORM field attribute."
            ],
            'incompatible property type' => [
                DatabaseManagedMetadataInvalidTypeModel::class,
                "does not match the expected type 'string' for DECIMAL"
            ]
        ];
    }

    /**
     * Verify model-level validation of database-managed fields.
     *
     * @param class-string<OModel> $model_class Invalid model class.
     * @param string $message Expected exception message.
     */
    #[DataProvider('invalidModelDefinitions')]
    public function testInvalidModelDefinitionIsRejected(
        string $model_class,
        string $message
    ): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($message);

        new $model_class();
    }

    /**
     * Provide models whose complete SQL schema cannot be generated.
     *
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function unsupportedSqlModels(): array {
        return [
            'generated column' => [
                DatabaseManagedMetadataModel::class,
                'virtual_amount'
            ],
            'externally managed column' => [
                DatabaseManagedMetadataExternalModel::class,
                'processed_at'
            ]
        ];
    }

    /**
     * Verify that incomplete SQL definitions are rejected.
     *
     * @param class-string<OModel> $model_class Model class.
     * @param string $field_name First database-managed field.
     */
    #[DataProvider('unsupportedSqlModels')]
    public function testIncompleteSqlGenerationIsRejected(
        string $model_class,
        string $field_name
    ): void {
        $model = new $model_class();

        $this->expectException(LogicException::class);

        $this->expectExceptionMessage(
            "Cannot generate SQL for database-managed field '{$field_name}'"
        );

        $model->toSQL();
    }

    /**
     * Provide write operations unavailable during the metadata stage.
     *
     * @return array<string, array{string}>
     */
    public static function pendingWriteOperations(): array {
        return [
            'insert' => ['insert'],
            'update' => ['update'],
            'delete' => ['delete']
        ];
    }

    /**
     * Verify the temporary database-managed persistence guard.
     *
     * This contract is specific to the intermediate metadata
     * implementation and will be replaced by native write support.
     *
     * @param string $operation Write operation.
     */
    #[DataProvider('pendingWriteOperations')]
    public function testPendingPersistenceIsRejected(
        string $operation
    ): void {
        $model = $operation === 'insert'
            ? DatabaseManagedMetadataExternalModel::create()
            : DatabaseManagedMetadataExternalModel::from([
                'id' => 7,
                'processed_at' => null
            ]);

        $this->expectException(LogicException::class);

        $this->expectExceptionMessage(
            'Persistence of models with database-managed fields is not yet supported.'
        );

        match ($operation) {
            'insert', 'update' => $model->save(),
            'delete' => $model->delete()
        };
    }
}

/**
 * Shared base for database-managed metadata fixtures.
 */
abstract class DatabaseManagedMetadataBaseModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    #[ODeletedAt]
    public ?string $deleted_at = null;
}

/**
 * Model covering all supported database-managed metadata modes.
 */
final class DatabaseManagedMetadataModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::DECIMAL,
        nullable: false,
        precision: 12,
        scale: 2,
        visible: false,
        generated: OField::VIRTUAL
    )]
    public ?string $virtual_amount = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true,
        generated: OField::STORED
    )]
    public ?string $stored_value = null;

    #[OField(
        type: OField::DATETIME,
        timestamp_precision: 3,
        database_managed: true
    )]
    public ?string $processed_at = null;

    #[OField(
        max: 24,
        generated: OField::VIRTUAL
    )]
    public ?string $inferred_text = null;

    #[OField(
        type: OField::INT,
        database_managed: true
    )]
    public ?int $uninitialized_value;
}

final class DatabaseManagedMetadataOrdinaryModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::VARCHAR,
        max: 50,
        default: 'ordinary'
    )]
    public ?string $label = null;
}

final class DatabaseManagedMetadataExternalModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::DATETIME,
        database_managed: true
    )]
    public ?string $processed_at = null;
}

final class DatabaseManagedMetadataInvalidGeneratedDefaultModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::INT,
        generated: OField::VIRTUAL
    )]
    public ?int $value = 0;
}

final class DatabaseManagedMetadataInvalidManagedDefaultModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::VARCHAR,
        database_managed: true
    )]
    public ?string $value = '';
}

final class DatabaseManagedMetadataReadonlyModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::INT,
        generated: OField::VIRTUAL
    )]
    public readonly ?int $value;
}

final class DatabaseManagedMetadataPrimaryKeyModel extends DatabaseManagedMetadataBaseModel {
    #[OPK]
    #[OField(
        type: OField::INT,
        generated: OField::STORED
    )]
    public ?int $value = null;
}

final class DatabaseManagedMetadataTimestampModel extends DatabaseManagedMetadataBaseModel {
    #[OUpdatedAt]
    #[OField(
        type: OField::DATETIME,
        generated: OField::VIRTUAL
    )]
    public ?string $value = null;
}

final class DatabaseManagedMetadataInvalidTypeModel extends DatabaseManagedMetadataBaseModel {
    #[OField(
        type: OField::DECIMAL,
        generated: OField::STORED
    )]
    public ?float $value = null;
}
