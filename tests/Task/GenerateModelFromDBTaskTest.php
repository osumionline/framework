<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\Task\GenerateModelFromDBTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class GenerateModelFromDBTaskTest extends TestCase {
    /**
     * Invoke the pure COLUMN_DEFAULT parser.
     *
     * The complete task requires a MariaDB connection, but parsing defaults is
     * deterministic and can be tested independently.
     *
     * @param string $field_name Field name.
     * @param string $attribute_type PHP field type.
     * @param mixed $column_default Raw MariaDB COLUMN_DEFAULT value.
     * @param string|null $field_type ORM field type when relevant.
     *
     * @return string|int|float|bool|null Parsed default.
     */
    private function parseColumnDefault(
        string $field_name,
        string $attribute_type,
        mixed $column_default,
        ?string $field_type = null
    ): string|int|float|bool|null {
        $task = new GenerateModelFromDBTask();

        $method = new ReflectionMethod(
            $task,
            'parseColumnDefault'
        );

        /** @var string|int|float|bool|null $result */
        $result = $method->invoke(
            $task,
            $field_name,
            $attribute_type,
            $column_default,
            $field_type
        );

        return $result;
    }

    /**
     * Test supported MariaDB default representations.
     *
     * @param string $attribute_type PHP property type.
     * @param mixed $column_default Raw MariaDB default.
     * @param string|int|float|bool|null $expected Expected PHP value.
     *
     * @return void
     */
    #[DataProvider('columnDefaultProvider')]
    public function testColumnDefaultsAreConverted(
        string $attribute_type,
        mixed $column_default,
        string|int|float|bool|null $expected
    ): void {
        self::assertSame(
            $expected,
            $this->parseColumnDefault(
                'field',
                $attribute_type,
                $column_default
            )
        );
    }

    /**
     * Provide valid COLUMN_DEFAULT values.
     *
     * @return array<string, array{
     *     string,
     *     mixed,
     *     string|int|float|bool|null
     * }>
     */
    public static function columnDefaultProvider(): array {
        return [
            'no default' => [
                'string',
                null,
                null
            ],
            'sql null' => [
                'string',
                'NULL',
                null
            ],
            'literal null string' => [
                'string',
                "'NULL'",
                'NULL'
            ],
            'string literal' => [
                'string',
                "'Hello'",
                'Hello'
            ],
            'escaped apostrophe' => [
                'string',
                "'O''Reilly'",
                "O'Reilly"
            ],
            'integer' => [
                'int',
                '42',
                42
            ],
            'negative integer' => [
                'int',
                '-42',
                -42
            ],
            'float' => [
                'float',
                '12.50',
                12.5
            ],
            'boolean true' => [
                'bool',
                '1',
                true
            ],
            'boolean false' => [
                'bool',
                '0',
                false
            ]
        ];
    }

    /**
     * Test CURRENT_TIMESTAMP as a DATETIME default.
     *
     * @return void
     */
    public function testCurrentTimestampDefaultIsSupportedForDateTime(): void {
        self::assertSame(
            OField::CURRENT_TIMESTAMP,
            $this->parseColumnDefault(
                'joined_at',
                'string',
                'current_timestamp()',
                'OField::DATETIME'
            )
        );

        self::assertSame(
            OField::CURRENT_TIMESTAMP,
            $this->parseColumnDefault(
                'joined_at',
                'string',
                'CURRENT_TIMESTAMP',
                'OField::DATETIME'
            )
        );
    }

    /**
     * Test that unsupported SQL expressions remain rejected.
     *
     * @return void
     */
    public function testUnsupportedSqlExpressionIsRejected(): void {
        try {
            $this->parseColumnDefault(
                'token',
                'string',
                'uuid()',
                'OField::TEXT'
            );

            self::fail(
                'Unsupported SQL expression was expected to be rejected.'
            );
        } catch (\RuntimeException $e) {
            self::assertSame(
                "SQL default expression 'uuid()' for field 'token' cannot be represented as an ORM default value.",
                $e->getMessage()
            );
        }
    }

    /**
     * Test that invalid metadata types are rejected.
     *
     * @return void
     */
    public function testInvalidMetadataTypeIsRejected(): void {
        $this->expectException(
            \RuntimeException::class
        );

        $this->parseColumnDefault(
            'field',
            'int',
            42
        );
    }

    /**
     * Test that DECIMAL defaults are preserved as exact strings.
     *
     * @return void
     */
    public function testDecimalDefaultIsPreservedAsString(): void {
        self::assertSame(
            '12.50',
            $this->parseColumnDefault(
                'amount',
                'string',
                '12.50',
                'OField::DECIMAL'
            )
        );

        self::assertSame(
            '-0.10',
            $this->parseColumnDefault(
                'amount',
                'string',
                '-0.10',
                'OField::DECIMAL'
            )
        );
    }

    /**
     * Test that DECIMAL defaults cannot use scientific notation.
     *
     * @return void
     */
    public function testDecimalDefaultRejectsScientificNotation(): void {
        $this->expectException(
            \RuntimeException::class
        );

        $this->parseColumnDefault(
            'amount',
            'string',
            '1e3',
            'OField::DECIMAL'
        );
    }

    /**
     * Test SQL types introduced or redefined in OFW 9.12.
     *
     * @return void
     */
    public function testDateDateTimeAndBigIntAreMapped(): void {
        self::assertSame(
            [
                'decorator' => 'OField',
                'type' => 'OField::DATE',
                'attribute_type' => 'string'
            ],
            $this->getColumnTypeDefinition(
                'date',
                'date'
            )
        );

        self::assertSame(
            [
                'decorator' => 'OField',
                'type' => 'OField::DATETIME',
                'attribute_type' => 'string',
                'timestamp_precision' => 0
            ],
            $this->getColumnTypeDefinition(
                'datetime',
                'datetime',
                datetime_precision: 0
            )
        );

        self::assertSame(
            [
                'decorator' => 'OField',
                'type' => 'OField::BIGINT',
                'attribute_type' => 'int'
            ],
            $this->getColumnTypeDefinition(
                'bigint',
                'bigint(20)'
            )
        );
    }

    /**
     * Test that unsigned BIGINT columns remain unsupported.
     *
     * @return void
     */
    public function testUnsignedBigIntIsRejected(): void {
        try {
            $this->getColumnTypeDefinition(
                'bigint',
                'bigint(20) unsigned'
            );

            self::fail(
                'Unsigned BIGINT was expected to be rejected.'
            );
        } catch (\RuntimeException $e) {
            self::assertSame(
                "Database column 'field' uses unsupported numeric modifiers 'bigint(20) unsigned'.",
                $e->getMessage()
            );
        }
    }

    /**
     * Test that a quoted CURRENT_TIMESTAMP remains a literal string.
     *
     * @return void
     */
    public function testQuotedCurrentTimestampRemainsLiteralString(): void {
        self::assertSame(
            'CURRENT_TIMESTAMP',
            $this->parseColumnDefault(
                'label',
                'string',
                "'CURRENT_TIMESTAMP'",
                'OField::TEXT'
            )
        );
    }

    /**
     * Test that CURRENT_TIMESTAMP is rejected for non-DATETIME fields.
     *
     * @return void
     */
    public function testCurrentTimestampExpressionIsRejectedForDate(): void {
        try {
            $this->parseColumnDefault(
                'event_date',
                'string',
                'current_timestamp()',
                'OField::DATE'
            );

            self::fail(
                'CURRENT_TIMESTAMP was expected to be rejected for DATE.'
            );
        } catch (\RuntimeException $e) {
            self::assertSame(
                "SQL default expression 'current_timestamp()' for field 'event_date' cannot be represented as an ORM default value.",
                $e->getMessage()
            );
        }
    }

    /**
     * Invoke the pure SQL type mapper.
     *
     * @param string $data_type SQL DATA_TYPE.
     * @param string $column_type SQL COLUMN_TYPE.
     * @param int|null $character_maximum_length Character maximum length.
     * @param int|null $numeric_precision Numeric precision.
     * @param int|null $numeric_scale Numeric scale.
     * @param mixed $datetime_precision Raw fractional-second precision.
     *
     * @return array<string, string|int>
     */
    private function getColumnTypeDefinition(
        string $data_type,
        string $column_type,
        ?int $character_maximum_length = null,
        ?int $numeric_precision = null,
        ?int $numeric_scale = null,
        mixed $datetime_precision = null
    ): array {
        $task = new GenerateModelFromDBTask();

        $method = new ReflectionMethod(
            $task,
            'getColumnTypeDefinition'
        );

        $result = $method->invoke(
            $task,
            'field',
            $data_type,
            $column_type,
            $character_maximum_length,
            $numeric_precision,
            $numeric_scale,
            $datetime_precision
        );

        if (!is_array($result)) {
            self::fail(
                'Column type mapper did not return an array.'
            );
        }

        /** @var array<string, string|int> $result */
        return $result;
    }

    /**
     * @return array<string, array{
     *     string,
     *     string,
     *     ?int,
     *     string,
     *     string
     * }>
     */
    public static function canonicalColumnTypeProvider(): array {
        return [
            'TINYINT' => [
                'tinyint',
                'tinyint(4)',
                null,
                'OField::TINYINT',
                'int'
            ],
            'TINYINT without display width' => [
                'tinyint',
                'tinyint',
                null,
                'OField::TINYINT',
                'int'
            ],
            'SMALLINT' => [
                'smallint',
                'smallint(6)',
                null,
                'OField::SMALLINT',
                'int'
            ],
            'MEDIUMINT' => [
                'mediumint',
                'mediumint(9)',
                null,
                'OField::MEDIUMINT',
                'int'
            ],
            'INT' => [
                'int',
                'int(11)',
                null,
                'OField::INT',
                'int'
            ],
            'INT without display width' => [
                'int',
                'int',
                null,
                'OField::INT',
                'int'
            ],
            'INTEGER alias' => [
                'integer',
                'integer',
                null,
                'OField::INT',
                'int'
            ],
            'BIGINT' => [
                'bigint',
                'bigint(20)',
                null,
                'OField::BIGINT',
                'int'
            ],
            'VARCHAR' => [
                'varchar',
                'varchar(100)',
                100,
                'OField::VARCHAR',
                'string'
            ],
            'uppercase VARCHAR metadata' => [
                'VARCHAR',
                'VARCHAR(255)',
                255,
                'OField::VARCHAR',
                'string'
            ],
            'legacy CHAR mapping' => [
                'char',
                'char(36)',
                36,
                'OField::VARCHAR',
                'string'
            ],
            'boolean convention' => [
                'tinyint',
                'tinyint(1)',
                null,
                'OField::BOOL',
                'bool'
            ]
        ];
    }

    /**
     * Verify canonical SQL-to-ORM type mappings.
     */
    #[DataProvider('canonicalColumnTypeProvider')]
    public function testCanonicalColumnTypes(
        string $data_type,
        string $column_type,
        ?int $maximum_length,
        string $expected_type,
        string $attribute_type
    ): void {
        $expected = [
            'decorator' => 'OField',
            'type' => $expected_type,
            'attribute_type' => $attribute_type
        ];

        if ($maximum_length !== null) {
            $expected['max'] = $maximum_length;
        }

        self::assertSame(
            $expected,
            $this->getColumnTypeDefinition(
                $data_type,
                $column_type,
                $maximum_length
            )
        );
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function canonicalIntegerDefaultProvider(): array {
        return [
            'TINYINT minimum' => [
                'OField::TINYINT',
                '-128',
                -128
            ],
            'TINYINT maximum' => [
                'OField::TINYINT',
                '127',
                127
            ],
            'SMALLINT minimum' => [
                'OField::SMALLINT',
                '-32768',
                -32768
            ],
            'SMALLINT maximum' => [
                'OField::SMALLINT',
                '32767',
                32767
            ],
            'MEDIUMINT minimum' => [
                'OField::MEDIUMINT',
                '-8388608',
                -8388608
            ],
            'MEDIUMINT maximum' => [
                'OField::MEDIUMINT',
                '8388607',
                8388607
            ],
            'INT minimum' => [
                'OField::INT',
                '-2147483648',
                -2147483647 - 1
            ],
            'INT maximum' => [
                'OField::INT',
                '2147483647',
                2147483647
            ],
            'INT zero' => [
                'OField::INT',
                '0',
                0
            ]
        ];
    }

    /**
     * Verify normalization of canonical signed integer defaults.
     */
    #[DataProvider('canonicalIntegerDefaultProvider')]
    public function testCanonicalIntegerDefaults(
        string $type,
        string $default,
        int $expected
    ): void {
        self::assertSame(
            $expected,
            $this->parseColumnDefault(
                'field',
                'int',
                $default,
                $type
            )
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidCanonicalDefaultProvider(): array {
        $ranges = [
            'TINYINT' => ['-129', '128'],
            'SMALLINT' => ['-32769', '32768'],
            'MEDIUMINT' => ['-8388609', '8388608'],
            'INT' => ['-2147483649', '2147483648']
        ];

        $cases = [];

        foreach (
            $ranges as $type => [$underflow, $overflow]
        ) {
            foreach (
                [
                    'underflow' => $underflow,
                    'overflow' => $overflow,
                    'fractional' => '1.5',
                    'scientific notation' => '1e3',
                    'SQL expression' => 'uuid()',
                    'empty string' => '',
                    'PHP integer overflow' => '9223372036854775808'
                ] as $name => $default
            ) {
                $cases[$type . ' ' . $name] = [
                    'OField::' . $type,
                    $default
                ];
            }
        }

        return $cases;
    }

    /**
     * Verify rejection of invalid canonical integer defaults.
     */
    #[DataProvider('invalidCanonicalDefaultProvider')]
    public function testRejectsInvalidCanonicalIntegerDefaults(
        string $type,
        string $default
    ): void {
        $this->expectException(\RuntimeException::class);

        $this->expectExceptionMessage(
            'signed ' . substr($type, strlen('OField::')) . ' range'
        );

        $this->parseColumnDefault(
            'field',
            'int',
            $default,
            $type
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsupportedNumericModifierProvider(): array {
        return [
            'unsigned TINYINT' => [
                'tinyint',
                'tinyint(4) unsigned'
            ],
            'unsigned BOOLEAN width' => [
                'tinyint',
                'tinyint(1) unsigned'
            ],
            'unsigned SMALLINT' => [
                'smallint',
                'smallint(6) unsigned'
            ],
            'unsigned MEDIUMINT' => [
                'mediumint',
                'mediumint(9) unsigned'
            ],
            'unsigned INT' => [
                'int',
                'int(11) unsigned'
            ],
            'zerofill INT' => [
                'int',
                'int(11) unsigned zerofill'
            ]
        ];
    }

    /**
     * Verify that unsupported numeric modifiers remain rejected.
     */
    #[DataProvider('unsupportedNumericModifierProvider')]
    public function testRejectsUnsupportedNumericModifiers(
        string $data_type,
        string $column_type
    ): void {
        $this->expectException(\RuntimeException::class);

        $this->expectExceptionMessage(
            'unsupported numeric modifiers'
        );

        $this->getColumnTypeDefinition(
            $data_type,
            $column_type
        );
    }
}
