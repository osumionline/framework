<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelDatabaseManagedValuesTest extends TestCase {
    /**
     * Provide supported construction methods for new records.
     *
     * @return array<string, array{string, bool}>
     */
    public static function newRecordModes(): array {
        return [
            'constructor' => ['constructor', false],
            'factory' => ['factory', false],
            'factory with identity' => ['factory', true]
        ];
    }

    #[DataProvider('newRecordModes')]
    public function testNewRecordValues(
        string $mode,
        bool $with_identity
    ): void {
        $data = ['label' => 'example'];

        if ($with_identity) {
            $data['id'] = 7;
        }

        $model = $mode === 'constructor'
            ? new DatabaseManagedValuesModel($data)
            : DatabaseManagedValuesModel::create($data);

        self::assertTrue($model->isNewForTest());
        self::assertSame('example', $model->label);
        self::assertNull($model->computed_amount);
        self::assertNull($model->computed_number);
        self::assertNull($model->managed_payload);
        self::assertNull($model->processed_at);

        self::assertSame(
            $with_identity ? 7 : null,
            $model->id
        );
    }

    /**
     * Provide explicit database-managed creation inputs.
     *
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function invalidCreationInputs(): array {
        return [
            'constructor generated value' => [
                'constructor',
                ['computed_amount' => '12.50'],
                'computed_amount'
            ],
            'constructor generated null' => [
                'constructor',
                ['computed_amount' => null],
                'computed_amount'
            ],
            'constructor null identity' => [
                'constructor',
                ['id' => null, 'computed_amount' => '12.50'],
                'computed_amount'
            ],
            'factory generated value' => [
                'factory',
                ['computed_amount' => '12.50'],
                'computed_amount'
            ],
            'factory generated null' => [
                'factory',
                ['computed_number' => null],
                'computed_number'
            ],
            'factory externally managed value' => [
                'factory',
                ['processed_at' => '2026-12-28 10:00:00.123'],
                'processed_at'
            ],
            'factory identity and generated value' => [
                'factory',
                ['id' => 7, 'computed_amount' => '12.50'],
                'computed_amount'
            ],
            'factory identity and managed null' => [
                'factory',
                ['id' => 7, 'processed_at' => null],
                'processed_at'
            ]
        ];
    }

    #[DataProvider('invalidCreationInputs')]
    public function testExplicitManagedCreationValueIsRejected(
        string $mode,
        array $data,
        string $field_name
    ): void {
        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage(
            "Database-managed field '{$field_name}' cannot be provided when creating a record."
        );

        if ($mode === 'constructor') {
            new DatabaseManagedValuesModel($data);
        } else {
            DatabaseManagedValuesModel::create($data);
        }
    }

    /**
     * Provide supported construction methods for existing records.
     *
     * @return array<string, array{string}>
     */
    public static function hydrationModes(): array {
        return [
            'constructor' => ['constructor'],
            'factory' => ['factory']
        ];
    }

    #[DataProvider('hydrationModes')]
    public function testManagedValuesAreHydrated(string $mode): void {
        $document = ' { "value": 123.4500, "name": "Example" } ';

        $data = [
            'id' => 7,
            'label' => 'existing',
            'computed_amount' => '0012.5',
            'computed_number' => '18446744073709551615',
            'managed_payload' => $document,
            'processed_at' => '2026-12-28 10:00:00.123'
        ];

        $model = $mode === 'constructor'
            ? new DatabaseManagedValuesModel($data)
            : DatabaseManagedValuesModel::from($data);

        self::assertFalse($model->isNewForTest());

        self::assertSame('12.50', $model->computed_amount);
        self::assertSame(
            '18446744073709551615',
            $model->computed_number
        );
        self::assertSame($document, $model->managed_payload);
        self::assertSame(
            '2026-12-28 10:00:00.123',
            $model->processed_at
        );

        self::assertSame(
            '12.50',
            $model->get('computed_amount')
        );
        self::assertSame(
            $document,
            $model->get('managed_payload')
        );

        $array = $model->toArray();

        self::assertSame('12.50', $array['computed_amount']);
        self::assertSame(
            '18446744073709551615',
            $array['computed_number']
        );
        self::assertSame($document, $array['managed_payload']);

        $json = json_decode(
            $model->toJSON(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame($document, $json['managed_payload']);
    }

    public function testPartialHydrationRemainsSupported(): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'label' => 'partial'
        ]);

        self::assertFalse($model->isNewForTest());
        self::assertNull($model->computed_amount);
        self::assertNull($model->computed_number);
        self::assertNull($model->managed_payload);
        self::assertNull($model->processed_at);
    }

    public function testNullableManagedValuesAreHydrated(): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'computed_number' => null,
            'managed_payload' => null,
            'processed_at' => null
        ]);

        self::assertNull($model->computed_number);
        self::assertNull($model->managed_payload);
        self::assertNull($model->processed_at);
    }

    /**
     * Provide invalid database-managed hydration values.
     *
     * @return array<string, array{string, mixed}>
     */
    public static function invalidHydrationValues(): array {
        return [
            'decimal scale' => ['computed_amount', '12.345'],
            'unsigned overflow' => [
                'computed_number',
                '18446744073709551616'
            ],
            'invalid JSON' => ['managed_payload', '{"value":}'],
            'invalid datetime' => ['processed_at', 'invalid']
        ];
    }

    #[DataProvider('invalidHydrationValues')]
    public function testManagedHydrationValidatesTypes(
        string $field_name,
        mixed $value
    ): void {
        $this->expectException(UnexpectedValueException::class);

        DatabaseManagedValuesModel::from([
            'id' => 7,
            $field_name => $value
        ]);
    }

    public function testDefaultsAndValidationExcludeManagedFields(): void {
        $model = DatabaseManagedValuesModel::create();

        $model->applyDefaultsForTest();

        self::assertSame('ordinary', $model->label);
        self::assertNull($model->created_at);
        self::assertNull($model->updated_at);

        self::assertNull($model->computed_amount);
        self::assertNull($model->computed_number);
        self::assertNull($model->managed_payload);
        self::assertNull($model->processed_at);

        $model->validateForTest();

        self::assertNull($model->computed_amount);
    }

    public function testOrdinaryRequiredFieldsAreStillValidated(): void {
        $model = DatabaseManagedValuesModel::create();

        $model->applyDefaultsForTest();
        $model->label = null;

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Field 'label' cannot be null.");

        $model->validateForTest();
    }

    public function testNewManagedValueCannotBeAssigned(): void {
        $model = DatabaseManagedValuesModel::create();

        $model->computed_amount = '12.50';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Database-managed field 'computed_amount' cannot be modified."
        );

        $model->save();
    }

    /**
     * Provide persisted model operations and modified values.
     *
     * @return array<string, array{string, string|null}>
     */
    public static function modifiedPersistedValues(): array {
        return [
            'update changed value' => ['save', '15.00'],
            'update changed representation' => ['save', '12.5'],
            'update changed to null' => ['save', null],
            'delete changed value' => ['delete', '15.00'],
            'delete changed to null' => ['delete', null]
        ];
    }

    #[DataProvider('modifiedPersistedValues')]
    public function testPersistedManagedModificationIsRejected(
        string $operation,
        ?string $value
    ): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'computed_amount' => '12.50'
        ]);

        $model->computed_amount = $value;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Database-managed field 'computed_amount' cannot be modified."
        );

        if ($operation === 'save') {
            $model->save();
        } else {
            $model->delete();
        }
    }

    public function testUnsetManagedPropertyIsRejected(): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'computed_number' => null
        ]);

        unset($model->computed_number);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Database-managed field 'computed_number' cannot be modified."
        );

        $model->save();
    }

    public function testIdenticalManagedValueIsNotConsideredModified(): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'computed_amount' => '12.5'
        ]);

        $model->computed_amount = '12.50';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'Persistence of models with database-managed fields is not yet supported.'
        );

        $model->save();
    }

    public function testExactJsonModificationIsRejected(): void {
        $model = DatabaseManagedValuesModel::from([
            'id' => 7,
            'managed_payload' => '{"value":1}'
        ]);

        $model->managed_payload = '{ "value": 1 }';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            "Database-managed field 'managed_payload' cannot be modified."
        );

        $model->save();
    }

    public function testCompoundIdentityAllowsHydration(): void {
        $model = new DatabaseManagedCompoundValuesModel([
            'account_id' => 1,
            'record_id' => 2,
            'computed_value' => 3
        ]);

        self::assertFalse($model->isNewForTest());
        self::assertSame(3, $model->computed_value);
    }

    public function testIncompleteCompoundIdentityRejectsManagedInput(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage(
            "Database-managed field 'computed_value' cannot be provided when creating a record."
        );

        new DatabaseManagedCompoundValuesModel([
            'account_id' => 1,
            'computed_value' => 3
        ]);
    }

    public function testCompoundIdentityDoesNotOverrideCreationMode(): void {
        $model = DatabaseManagedCompoundValuesModel::create([
            'account_id' => 1,
            'record_id' => 2
        ]);

        self::assertTrue($model->isNewForTest());
        self::assertNull($model->computed_value);
    }

    public function testCompoundIdentityCreationRejectsManagedInput(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage(
            "Database-managed field 'computed_value' cannot be provided when creating a record."
        );

        DatabaseManagedCompoundValuesModel::create([
            'account_id' => 1,
            'record_id' => 2,
            'computed_value' => 3
        ]);
    }
}

/**
 * Model covering normalization and protection of database-managed values.
 */
final class DatabaseManagedValuesModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::VARCHAR,
        max: 50,
        nullable: false,
        default: 'ordinary'
    )]
    public ?string $label = null;

    #[OField(
        type: OField::DECIMAL,
        nullable: false,
        precision: 12,
        scale: 2,
        generated: OField::VIRTUAL
    )]
    public ?string $computed_amount = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true,
        generated: OField::STORED
    )]
    public ?string $computed_number = null;

    #[OField(
        type: OField::JSON,
        database_managed: true
    )]
    public ?string $managed_payload = null;

    #[OField(
        type: OField::DATETIME,
        timestamp_precision: 3,
        database_managed: true
    )]
    public ?string $processed_at = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    public function isNewForTest(): bool {
        return $this->is_new_record;
    }

    public function applyDefaultsForTest(): void {
        $this->applyDefaults();
    }

    public function validateForTest(): void {
        $this->validate();
    }
}

/**
 * Model covering database-managed values with compound primary keys.
 */
final class DatabaseManagedCompoundValuesModel extends OModel {
    #[OPK(incr: false)]
    public ?int $account_id = null;

    #[OPK(incr: false)]
    public ?int $record_id = null;

    #[OField(
        type: OField::INT,
        generated: OField::STORED
    )]
    public ?int $computed_value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    public function isNewForTest(): bool {
        return $this->is_new_record;
    }
}
