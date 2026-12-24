<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TemporalBigIntModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use UnexpectedValueException;

final class OModelSqlTypeContractTest extends TestCase {
    /**
     * Provide the supported signed BIGINT boundary values.
     *
     * @return array<string, array{string, int}>
     */
    public static function signedBigIntProvider(): array {
        return [
            'minimum' => [
                '-9223372036854775808',
                PHP_INT_MIN
            ],
            'zero' => [
                '0',
                0
            ],
            'maximum' => [
                '9223372036854775807',
                PHP_INT_MAX
            ]
        ];
    }

    /**
     * Verify that signed BIGINT boundaries are preserved by both
     * new and persisted model construction.
     *
     * @param string $raw_value Raw integer representation.
     * @param int $expected_value Expected normalized integer.
     *
     * @return void
     */
    #[DataProvider('signedBigIntProvider')]
    public function testSignedBigIntBoundaries(
        string $raw_value,
        int $expected_value
    ): void {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $new_model = TemporalBigIntModel::create(
            [
                'id' => $raw_value
            ]
        );

        $persisted_model = TemporalBigIntModel::from(
            [
                'id' => $raw_value
            ]
        );

        self::assertSame(
            $expected_value,
            $new_model->id
        );

        self::assertSame(
            $expected_value,
            $persisted_model->id
        );

        self::assertSame(
            [
                'id' => $expected_value
            ],
            self::normalizeConditions(
                TemporalBigIntModel::class,
                [
                    'id' => $raw_value
                ]
            )
        );
    }

    /**
     * Provide invalid BIGINT representations.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidBigIntProvider(): array {
        return [
            'positive overflow' => [
                '9223372036854775808'
            ],
            'negative overflow' => [
                '-9223372036854775809'
            ],
            'fractional string' => [
                '1.5'
            ],
            'scientific notation' => [
                '1e3'
            ],
            'floating point' => [
                1.5
            ],
            'boolean' => [
                true
            ]
        ];
    }

    /**
     * Verify that invalid BIGINT values cannot be hydrated.
     *
     * @param mixed $value Invalid BIGINT value.
     *
     * @return void
     */
    #[DataProvider('invalidBigIntProvider')]
    public function testBigIntHydrationRejectsInvalidValue(
        mixed $value
    ): void {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $this->expectException(
            UnexpectedValueException::class
        );

        TemporalBigIntModel::from(
            [
                'id' => $value
            ]
        );
    }

    /**
     * Verify that invalid BIGINT values cannot be used as query conditions.
     *
     * @param mixed $value Invalid BIGINT value.
     *
     * @return void
     */
    #[DataProvider('invalidBigIntProvider')]
    public function testBigIntConditionsRejectInvalidValue(
        mixed $value
    ): void {
        if (PHP_INT_SIZE !== 8) {
            self::markTestSkipped(
                'BIGINT requires a 64-bit PHP integer environment.'
            );
        }

        $this->expectException(
            UnexpectedValueException::class
        );

        self::normalizeConditions(
            TemporalBigIntModel::class,
            [
                'id' => $value
            ]
        );
    }

    /**
     * Provide non-finite floating-point values.
     *
     * @return array<string, array{float}>
     */
    public static function nonFiniteFloatProvider(): array {
        return [
            'positive infinity' => [
                INF
            ],
            'negative infinity' => [
                -INF
            ],
            'not a number' => [
                NAN
            ]
        ];
    }

    /**
     * Verify that hydration rejects non-finite floating-point values.
     *
     * @param float $value Non-finite value.
     *
     * @return void
     */
    #[DataProvider('nonFiniteFloatProvider')]
    public function testFloatHydrationRejectsNonFiniteValue(
        float $value
    ): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        ExampleModel::create(
            [
                'price' => $value
            ]
        );
    }

    /**
     * Verify that query conditions reject non-finite floating-point values.
     *
     * @param float $value Non-finite value.
     *
     * @return void
     */
    #[DataProvider('nonFiniteFloatProvider')]
    public function testFloatConditionsRejectNonFiniteValue(
        float $value
    ): void {
        $this->expectException(
            UnexpectedValueException::class
        );

        self::normalizeConditions(
            ExampleModel::class,
            [
                'price' => $value
            ]
        );
    }

    /**
     * Verify that direct property assignment cannot bypass numeric
     * validation on a new model.
     *
     * @param float $value Non-finite value.
     *
     * @return void
     */
    #[DataProvider('nonFiniteFloatProvider')]
    public function testNewModelRejectsNonFiniteFloatAssignment(
        float $value
    ): void {
        $model = ExampleModel::create(
            [
                'name' => 'SQL type contract',
                'active' => true
            ]
        );

        $model->price = $value;

        $this->expectException(
            UnexpectedValueException::class
        );

        $model->validateForTest();
    }

    /**
     * Verify that direct property assignment cannot bypass numeric
     * validation on a persisted model.
     *
     * @param float $value Non-finite value.
     *
     * @return void
     */
    #[DataProvider('nonFiniteFloatProvider')]
    public function testPersistedModelRejectsNonFiniteFloatAssignment(
        float $value
    ): void {
        $model = ExampleModel::from(
            [
                'id' => 1,
                'name' => 'SQL type contract',
                'active' => true,
                'price' => 12.5
            ]
        );

        $model->price = $value;

        $this->expectException(
            UnexpectedValueException::class
        );

        $model->validateForTest();
    }

    /**
     * Provide valid finite floating-point values.
     *
     * @return array<string, array{float}>
     */
    public static function finiteFloatProvider(): array {
        return [
            'zero' => [
                0.0
            ],
            'positive' => [
                12.5
            ],
            'negative' => [
                -12.5
            ],
            'large finite value' => [
                1.0e20
            ]
        ];
    }

    /**
     * Verify that existing finite FLOAT values remain supported.
     *
     * @param float $value Valid finite value.
     *
     * @return void
     */
    #[DataProvider('finiteFloatProvider')]
    public function testFiniteFloatValuesRemainSupported(
        float $value
    ): void {
        $model = ExampleModel::create(
            [
                'name' => 'SQL type contract',
                'active' => true
            ]
        );

        $model->price = $value;

        $model->validateForTest();

        self::assertSame(
            $value,
            $model->price
        );

        self::assertSame(
            [
                'price' => $value
            ],
            self::normalizeConditions(
                ExampleModel::class,
                [
                    'price' => $value
                ]
            )
        );
    }

    /**
     * Invoke ORM query condition normalization without opening a
     * database connection.
     *
     * @param class-string<OModel> $model_class Model class.
     * @param array<string, mixed> $conditions Query conditions.
     *
     * @return array<string, string|int|float|bool|null>
     */
    private static function normalizeConditions(
        string $model_class,
        array $conditions
    ): array {
        $method = new ReflectionMethod(
            $model_class,
            'normalizeConditions'
        );

        return $method->invoke(
            null,
            $conditions
        );
    }
}