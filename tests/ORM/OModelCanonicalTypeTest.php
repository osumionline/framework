<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use UnexpectedValueException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelCanonicalTypeTest extends TestCase {
    private TemporaryProject $project;
    private SqlContractPDO $pdo;
    private bool $had_core;
    private mixed $previous_core;
    private string $previous_timezone;

    protected function setUp(): void {
        parent::setUp();

        $this->had_core = array_key_exists(
            'core',
            $GLOBALS
        );

        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_timezone = date_default_timezone_get();

        $this->project = new TemporaryProject();

        $config = new OConfig(
            $this->project->getBasePath()
        );

        $config->setOrmTimestampPrecision(0);
        $config->setOrmResultsCacheEnabled(false);

        $this->pdo = new SqlContractPDO();

        $GLOBALS['core'] = (object) [
            'config' => $config,
            'db_container' => new SqlContractConnectionContainer(
                $this->pdo
            )
        ];

        date_default_timezone_set('UTC');

        OModel::invalidateResultsCache();
    }

    protected function tearDown(): void {
        OModel::invalidateResultsCache();

        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        date_default_timezone_set(
            $this->previous_timezone
        );

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Verify canonical types, inferred types, legacy types and defaults.
     */
    public function testCanonicalSchemaMetadata(): void {
        $model = new CanonicalTypeContractModel();

        $fields = $model->getModel()['fields'];

        self::assertSame('INT', OField::INT);
        self::assertSame('VARCHAR', OField::VARCHAR);

        self::assertSame(
            OField::INT,
            (new OPK())->type
        );

        self::assertSame(
            OField::INT,
            $fields['id']['type']
        );

        self::assertSame(
            OField::INT,
            $fields['quantity']['type']
        );

        self::assertSame(
            OField::INT,
            $fields['inferred_int']['type']
        );

        self::assertSame(
            OField::VARCHAR,
            $fields['label']['type']
        );

        self::assertSame(
            OField::VARCHAR,
            $fields['inferred_text']['type']
        );

        self::assertSame(
            OField::NUMBER,
            $fields['legacy_number']['type']
        );

        self::assertSame(
            OField::TEXT,
            $fields['legacy_text']['type']
        );

        self::assertSame(
            -2147483647 - 1,
            $fields['quantity']['default']
        );

        self::assertSame(
            'abc',
            $fields['label']['default']
        );

        self::assertSame(
            5,
            $fields['label']['max']
        );

        self::assertSame(
            12,
            $fields['inferred_text']['max']
        );

        self::assertFalse(
            $fields['quantity']['nullable']
        );

        self::assertFalse(
            $fields['label']['nullable']
        );
    }

    /**
     * Verify canonical and legacy SQL column definitions.
     */
    public function testCanonicalSqlDefinitions(): void {
        $sql = (new CanonicalTypeContractModel())->toSQL();

        self::assertStringContainsString(
            '`id` INT NOT NULL AUTO_INCREMENT',
            $sql
        );

        self::assertStringContainsString(
            '`quantity` INT NOT NULL DEFAULT -2147483648',
            $sql
        );

        self::assertStringContainsString(
            '`inferred_int` INT',
            $sql
        );

        self::assertStringContainsString(
            "`label` VARCHAR(5) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'abc'",
            $sql
        );

        self::assertStringContainsString(
            '`inferred_text` VARCHAR(12)',
            $sql
        );

        self::assertStringContainsString(
            '`legacy_number` INT(11)',
            $sql
        );

        self::assertStringContainsString(
            '`legacy_text` VARCHAR(5)',
            $sql
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function intBoundaryProvider(): array {
        return [
            'minimum' => [-2147483647 - 1],
            'negative' => [-1],
            'zero' => [0],
            'positive' => [1],
            'maximum' => [2147483647]
        ];
    }

    /**
     * Verify canonical INT normalization during construction,
     * query preparation and PDO hydration.
     */
    #[DataProvider('intBoundaryProvider')]
    public function testIntBoundariesArePreserved(
        int $value
    ): void {
        foreach ([$value, (string) $value] as $input) {
            $model = CanonicalTypeContractModel::create(
                [
                    'quantity' => $input,
                    'inferred_int' => $input
                ]
            );

            self::assertSame(
                $value,
                $model->quantity
            );

            self::assertSame(
                $value,
                $model->inferred_int
            );
        }

        $this->pdo->next_rows = [
            [
                'id' => '7',
                'quantity' => (string) $value,
                'inferred_int' => (string) $value,
                'label' => 'abc'
            ]
        ];

        $models = CanonicalTypeContractModel::where(
            [
                'quantity' => (string) $value
            ]
        );

        self::assertCount(1, $models);

        self::assertSame(
            $value,
            $models[0]->quantity
        );

        self::assertSame(
            $value,
            $models[0]->inferred_int
        );

        self::assertSame(
            $value,
            $this->pdo->statements[0]->bound[':quantity']
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidIntProvider(): array {
        return [
            'underflow' => ['-2147483649'],
            'overflow' => ['2147483648'],
            'boolean true' => [true],
            'boolean false' => [false],
            'float' => [1.5],
            'integer as float' => [1.0],
            'fractional string' => ['1.5'],
            'scientific notation' => ['1e3'],
            'empty string' => [''],
            'invalid string' => ['invalid'],
            'PHP integer overflow' => [
                '9223372036854775808'
            ]
        ];
    }

    /**
     * Verify that explicit and inferred INT fields reject invalid values.
     */
    #[DataProvider('invalidIntProvider')]
    public function testIntHydrationRejectsInvalidValues(
        mixed $value
    ): void {
        foreach (['quantity', 'inferred_int'] as $field) {
            try {
                CanonicalTypeContractModel::from(
                    [
                        'id' => 7,
                        $field => $value
                    ]
                );

                self::fail(
                    "Invalid INT value accepted for '{$field}'."
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    $field,
                    $exception->getMessage()
                );
            }
        }
    }

    /**
     * Verify that invalid INT conditions never reach PDO.
     */
    #[DataProvider('invalidIntProvider')]
    public function testIntQueryRejectsInvalidValues(
        mixed $value
    ): void {
        foreach (['quantity', 'inferred_int'] as $field) {
            try {
                CanonicalTypeContractModel::where(
                    [
                        $field => $value
                    ]
                );

                self::fail(
                    "Invalid INT condition accepted for '{$field}'."
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    $field,
                    $exception->getMessage()
                );
            }
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that direct property assignment cannot bypass INT validation.
     */
    public function testDirectAssignmentRejectsIntOverflow(): void {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped(
                'Requires a 64-bit PHP integer environment.'
            );
        }

        foreach (
            [
                -2147483647 - 2,
                2147483647 + 1
            ] as $value
        ) {
            $model = CanonicalTypeContractModel::create();

            $model->quantity = $value;

            try {
                $model->save();

                self::fail(
                    'Out-of-range INT value was accepted.'
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    'quantity',
                    $exception->getMessage()
                );
            }
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify canonical INT and VARCHAR persistence and generated identity.
     */
    public function testCanonicalPersistence(): void {
        $this->pdo->last_insert_id_result = '2147483647';

        $model = CanonicalTypeContractModel::create(
            [
                'inferred_int' => '123',
                'inferred_text' => 'example'
            ]
        );

        self::assertTrue(
            $model->save()
        );

        self::assertSame(
            2147483647,
            $model->id
        );

        self::assertSame(
            -2147483647 - 1,
            $model->quantity
        );

        self::assertSame(
            'abc',
            $model->label
        );

        $insert_params = $this->pdo->statements[0]->bound;

        self::assertArrayNotHasKey(
            ':id',
            $insert_params
        );

        self::assertSame(
            -2147483647 - 1,
            $insert_params[':quantity']
        );

        self::assertSame(
            123,
            $insert_params[':inferred_int']
        );

        self::assertSame(
            'abc',
            $insert_params[':label']
        );

        self::assertSame(
            'example',
            $insert_params[':inferred_text']
        );

        $model->quantity = 2147483647;
        $model->label = '12345';

        self::assertTrue(
            $model->save()
        );

        $update_params = $this->pdo->statements[1]->bound;

        self::assertSame(
            2147483647,
            $update_params[':quantity']
        );

        self::assertSame(
            2147483647,
            $update_params[':id']
        );

        self::assertSame(
            '12345',
            $update_params[':label']
        );

        self::assertSame(
            1,
            $this->pdo->last_insert_id_calls
        );
    }

    /**
     * Verify rejection of generated identities outside the INT range.
     */
    public function testGeneratedIntOverflowIsRejected(): void {
        $this->pdo->last_insert_id_result = '2147483648';

        $model = CanonicalTypeContractModel::create();

        try {
            $model->save();

            self::fail(
                'Generated INT overflow was accepted.'
            );
        } catch (OInsertIdentityException $exception) {
            self::assertInstanceOf(
                UnexpectedValueException::class,
                $exception->getPrevious()
            );
        }

        self::assertNull($model->id);

        self::assertCount(
            1,
            $this->pdo->queries
        );

        try {
            $model->save();

            self::fail(
                'The affected model was reused.'
            );
        } catch (LogicException $exception) {
            self::assertStringContainsString(
                'generated primary key',
                $exception->getMessage()
            );
        }

        self::assertCount(
            1,
            $this->pdo->queries
        );
    }

    /**
     * Verify that deletion rejects an invalid INT primary key.
     */
    public function testDeleteRejectsIntOverflow(): void {
        if (PHP_INT_SIZE < 8) {
            self::markTestSkipped(
                'Requires a 64-bit PHP integer environment.'
            );
        }

        $model = CanonicalTypeContractModel::from(
            [
                'id' => 7
            ]
        );

        $model->id = 2147483647 + 1;

        try {
            $model->delete();

            self::fail(
                'An out-of-range primary key was accepted.'
            );
        } catch (UnexpectedValueException $exception) {
            self::assertStringContainsString(
                'id',
                $exception->getMessage()
            );
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify that canonical VARCHAR fields reject non-string values.
     */
    public function testVarcharRejectsNonStringValues(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        CanonicalTypeContractModel::create(
            [
                'label' => 123
            ]
        );
    }

    /**
     * Verify length validation for canonical and legacy VARCHAR fields.
     */
    public function testVarcharLengthIsValidated(): void {
        foreach (
            [
                'label',
                'inferred_text',
                'legacy_text'
            ] as $field
        ) {
            $model = CanonicalTypeContractModel::create();

            $model->$field = '1234567890123';

            try {
                $model->save();
            } catch (\Exception $exception) {
                self::assertStringContainsString(
                    $field,
                    $exception->getMessage()
                );

                self::assertStringContainsString(
                    'longer than',
                    $exception->getMessage()
                );

                continue;
            }

            self::fail(
                "An invalid string length was accepted for '{$field}'."
            );
        }

        self::assertSame(
            [],
            $this->pdo->queries
        );
    }

    /**
     * Verify rejection of invalid INT defaults.
     */
    public function testInvalidIntDefaultIsRejected(): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        new InvalidIntDefaultContractModel();
    }

    /**
     * Verify that VARCHAR requires a positive maximum length.
     */
    public function testInvalidVarcharLengthIsRejected(): void {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage(
            'maximum length greater than zero'
        );

        new InvalidVarcharLengthContractModel();
    }
}

/**
 * Test-only model representing canonical and legacy field types.
 */
final class CanonicalTypeContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::INT,
        nullable: false,
        default: '-2147483648'
    )]
    public ?int $quantity = null;

    #[OField]
    public ?int $inferred_int = null;

    #[OField(
        type: OField::VARCHAR,
        nullable: false,
        default: 'abc',
        max: 5
    )]
    public ?string $label = null;

    #[OField(max: 12)]
    public ?string $inferred_text = null;

    #[OField(type: OField::NUMBER)]
    public ?int $legacy_number = null;

    #[OField(
        type: OField::TEXT,
        max: 5
    )]
    public ?string $legacy_text = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Test-only model with an invalid INT default.
 */
final class InvalidIntDefaultContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::INT,
        default: '2147483648'
    )]
    public ?int $value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

/**
 * Test-only model with an invalid VARCHAR length.
 */
final class InvalidVarcharLengthContractModel extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OField(
        type: OField::VARCHAR,
        max: 0
    )]
    public ?string $value = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}
