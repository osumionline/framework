<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Exception;
use UnexpectedValueException;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelJsonTypeTest extends TestCase {
    /**
     * Verify the effective JSON field metadata.
     */
    public function testSchemaMetadata(): void {
        $model = JsonTypeContractModel::create();
        $fields = $model->getModel()['fields'];

        self::assertSame('JSON', OField::JSON);

        self::assertSame(
            OField::JSON,
            $fields['payload']['type']
        );

        self::assertSame(
            OTextType::getMaximumByteLength(OField::LONGTEXT),
            $fields['payload']['max']
        );

        self::assertTrue($fields['payload']['nullable']);
        self::assertFalse($fields['payload']['unsigned']);
        self::assertNull($fields['payload']['precision']);
        self::assertNull($fields['payload']['scale']);
        self::assertNull($fields['payload']['default']);

        self::assertSame(
            '{"name":"Earth","amount":12.3400}',
            $fields['default_payload']['default']
        );

        self::assertSame(
            'null',
            $fields['null_payload']['default']
        );

        self::assertFalse(
            $fields['null_payload']['nullable']
        );

        self::assertSame(
            '[]',
            $fields['property_default']['default']
        );

        self::assertSame(
            OField::VARCHAR,
            $fields['ordinary_string']['type']
        );
    }

    /**
     * Verify native JSON SQL definitions and default literals.
     */
    public function testSqlDefinitions(): void {
        $sql = JsonTypeContractModel::create()->toSQL();

        self::assertStringContainsString(
            '`payload` JSON',
            $sql
        );

        self::assertStringNotContainsString(
            '`payload` JSON(',
            $sql
        );

        self::assertStringNotContainsString(
            '`payload` JSON COLLATE',
            $sql
        );

        self::assertStringContainsString(
            "`default_payload` JSON DEFAULT '{\"name\":\"Earth\",\"amount\":12.3400}'",
            $sql
        );

        self::assertStringContainsString(
            "`null_payload` JSON NOT NULL DEFAULT 'null'",
            $sql
        );

        self::assertStringContainsString(
            "`property_default` JSON DEFAULT '[]'",
            $sql
        );

        $escaped_hex = strtoupper(
            bin2hex('{"line":"\n"}')
        );

        self::assertStringContainsString(
            "`escaped_payload` JSON DEFAULT " .
                "(CONVERT(UNHEX('{$escaped_hex}') USING utf8mb4))",
            $sql
        );
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function validValueProvider(): array {
        return [
            'SQL null' => [null],
            'JSON null' => ['null'],
            'empty object' => ['{}'],
            'empty array' => ['[]'],
            'empty string' => ['""'],
            'JSON boolean' => ['true'],
            'JSON integer' => ['123'],
            'JSON numeric string' => ['"123"'],
            'Unicode document' => ['{"name":"é雪🚀"}'],
            'exact decimal' => ['123456789.123456789'],
            'large integer' => ['18446744073709551615'],
            'nested document' => [
                '{"items":[1,true,null,{"name":"Earth"}]}'
            ],
            'original whitespace' => [
                " \n{\"value\": 1}\t "
            ],
            'duplicate keys' => ['{"value":1,"value":2}']
        ];
    }

    /**
     * Verify normalization and preservation through the ORM.
     */
    #[DataProvider('validValueProvider')]
    public function testValidValuesArePreserved(
        ?string $value
    ): void {
        $data = ['payload' => $value];

        $model = JsonTypeContractModel::create($data);

        $model->applyDefaultsForTest();
        $model->validateForTest();

        self::assertSame($value, $model->payload);

        $persisted = JsonTypeContractModel::from([
            'id' => 7,
            ...$data
        ]);

        self::assertSame($value, $persisted->payload);

        self::assertSame(
            $data,
            JsonTypeContractModel::normalizeForTest($data)
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidValueProvider(): array {
        return [
            'empty document' => [''],
            'invalid JSON' => ['{"value":'],
            'invalid UTF-8' => ["\"\xC3\x28\""],
            'plain text' => ['hello'],
            'PHP integer' => [123],
            'PHP float' => [1.5],
            'PHP boolean' => [true],
            'PHP array' => [[1, 2]],
            'PHP object' => [(object) ['value' => 1]]
        ];
    }

    /**
     * Verify rejection through every normalization path.
     */
    #[DataProvider('invalidValueProvider')]
    public function testInvalidValuesAreRejected(
        mixed $value
    ): void {
        $data = ['payload' => $value];

        $operations = [
            'create' => static fn(): JsonTypeContractModel =>
            JsonTypeContractModel::create($data),

            'from' => static fn(): JsonTypeContractModel =>
            JsonTypeContractModel::from([
                'id' => 7,
                ...$data
            ]),

            'conditions' => static fn(): array =>
            JsonTypeContractModel::normalizeForTest($data)
        ];

        foreach ($operations as $operation => $callback) {
            try {
                $callback();

                self::fail(
                    "Invalid JSON value accepted by {$operation}."
                );
            } catch (UnexpectedValueException $exception) {
                self::assertStringContainsString(
                    'payload',
                    $exception->getMessage()
                );
            }
        }
    }

    /**
     * Verify validation of directly assigned values.
     */
    public function testDirectAssignmentIsValidated(): void {
        $model = JsonTypeContractModel::create();

        $model->applyDefaultsForTest();

        $model->payload = '{"invalid":';

        $this->expectException(UnexpectedValueException::class);

        $this->expectExceptionMessage(
            "The 'payload' field must contain valid JSON."
        );

        $model->validateForTest();
    }

    /**
     * Verify defaults without implicit JSON conversion.
     */
    public function testDefaultsArePreserved(): void {
        $model = JsonTypeContractModel::create();

        $model->applyDefaultsForTest();
        $model->validateForTest();

        self::assertNull($model->payload);

        self::assertSame(
            '{"name":"Earth","amount":12.3400}',
            $model->default_payload
        );

        self::assertSame('null', $model->null_payload);

        self::assertSame(
            '{"line":"\n"}',
            $model->escaped_payload
        );

        self::assertSame('[]', $model->property_default);
    }

    /**
     * Explicit JSON values must not be replaced by defaults.
     */
    public function testExplicitValuesOverrideDefaults(): void {
        $model = JsonTypeContractModel::create([
            'default_payload' => 'null',
            'null_payload' => '{}',
            'property_default' => 'false'
        ]);

        $model->applyDefaultsForTest();
        $model->validateForTest();

        self::assertSame('null', $model->default_payload);
        self::assertSame('{}', $model->null_payload);
        self::assertSame('false', $model->property_default);
    }

    /**
     * JSON null is valid for a non-nullable SQL field.
     */
    public function testNonNullableJsonAcceptsJsonNull(): void {
        $model = RequiredJsonContractModel::create([
            'payload' => 'null'
        ]);

        $model->validateForTest();

        self::assertSame('null', $model->payload);
    }

    /**
     * SQL NULL is rejected for a non-nullable field.
     */
    public function testNonNullableJsonRejectsSqlNull(): void {
        $model = RequiredJsonContractModel::create();

        $this->expectException(Exception::class);

        $this->expectExceptionMessage(
            "Field 'payload' cannot be null."
        );

        $model->validateForTest();
    }

    /**
     * @return array<string, array{class-string<OModel>}>
     */
    public static function invalidDefaultProvider(): array {
        return [
            'invalid literal' => [
                InvalidJsonLiteralDefaultContractModel::class
            ],
            'non-string value' => [
                InvalidJsonScalarDefaultContractModel::class
            ],
            'invalid property default' => [
                InvalidJsonPropertyDefaultContractModel::class
            ]
        ];
    }

    /**
     * Invalid defaults must be rejected during initialization.
     *
     * @param class-string<OModel> $class_name
     */
    #[DataProvider('invalidDefaultProvider')]
    public function testInvalidDefaultsAreRejected(
        string $class_name
    ): void {
        $this->expectException(UnexpectedValueException::class);

        $this->expectExceptionMessage('payload');

        new $class_name();
    }

    /**
     * @return array<string, array{class-string<OModel>, string}>
     */
    public static function invalidDefinitionProvider(): array {
        return [
            'incompatible property' => [
                InvalidJsonPropertyTypeContractModel::class,
                'expected type'
            ],
            'primary key' => [
                InvalidJsonPrimaryKeyContractModel::class,
                'cannot use OField::JSON'
            ],
            'foreign key' => [
                InvalidJsonForeignKeyContractModel::class,
                'cannot use OField::JSON'
            ],
            'unsigned' => [
                InvalidJsonUnsignedContractModel::class,
                'does not support UNSIGNED'
            ],
            'precision' => [
                InvalidJsonPrecisionContractModel::class,
                'Precision and scale can only be defined'
            ],
            'timestamp default' => [
                InvalidJsonTimestampDefaultContractModel::class,
                'CURRENT_TIMESTAMP default can only be used'
            ]
        ];
    }

    /**
     * Verify unsupported JSON field definitions.
     *
     * @param class-string<OModel> $class_name
     */
    #[DataProvider('invalidDefinitionProvider')]
    public function testInvalidDefinitionsAreRejected(
        string $class_name,
        string $message
    ): void {
        $this->expectException(Exception::class);

        $this->expectExceptionMessage($message);

        new $class_name();
    }
}

abstract class JsonTimestampContractModel extends OModel {
    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;
}

abstract class JsonBaseContractModel extends JsonTimestampContractModel {
    #[OPK]
    public ?int $id = null;

    public function validateForTest(): void {
        $this->validate();
    }

    public function applyDefaultsForTest(): void {
        $this->applyDefaults();
    }

    /**
     * @param array<string, mixed> $conditions
     *
     * @return array<string, string|int|float|bool|null>
     */
    public static function normalizeForTest(
        array $conditions
    ): array {
        return static::normalizeConditions($conditions);
    }
}

final class JsonTypeContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, max: 1)]
    public ?string $payload = null;

    #[OField(
        type: OField::JSON,
        default: '{"name":"Earth","amount":12.3400}'
    )]
    public ?string $default_payload = null;

    #[OField(
        type: OField::JSON,
        nullable: false,
        default: 'null'
    )]
    public ?string $null_payload = null;

    #[OField(
        type: OField::JSON,
        default: '{"line":"\n"}'
    )]
    public ?string $escaped_payload = null;

    #[OField(type: OField::JSON)]
    public ?string $property_default = '[]';

    #[OField]
    public ?string $ordinary_string = null;
}

final class RequiredJsonContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, nullable: false)]
    public ?string $payload = null;
}

final class InvalidJsonLiteralDefaultContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, default: '{"value":')]
    public ?string $payload = null;
}

final class InvalidJsonScalarDefaultContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, default: 123)]
    public ?string $payload = null;
}

final class InvalidJsonPropertyDefaultContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON)]
    public ?string $payload = 'invalid';
}

final class InvalidJsonPropertyTypeContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON)]
    public ?array $payload = null;
}

final class InvalidJsonPrimaryKeyContractModel extends JsonTimestampContractModel {
    #[OPK(type: OField::JSON, incr: false)]
    public ?string $id = null;
}

final class InvalidJsonForeignKeyContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, ref: 'other_records.id')]
    public ?string $payload = null;
}

final class InvalidJsonUnsignedContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, unsigned: true)]
    public ?string $payload = null;
}

final class InvalidJsonPrecisionContractModel extends JsonBaseContractModel {
    #[OField(type: OField::JSON, precision: 10)]
    public ?string $payload = null;
}

final class InvalidJsonTimestampDefaultContractModel extends JsonBaseContractModel {
    #[OField(
        type: OField::JSON,
        default: OField::CURRENT_TIMESTAMP
    )]
    public ?string $payload = null;
}
