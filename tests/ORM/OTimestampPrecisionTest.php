<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Osumi\OsumiFramework\ORM\OTimestampPrecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OTimestampPrecisionTest extends TestCase {
    /**
     * Verify formatting for every supported timestamp precision.
     *
     * @param int $precision Fractional-second precision.
     * @param string $expected Expected formatted value.
     *
     * @return void
     */
    #[DataProvider('precisionProvider')]
    public function testTimestampFormatting(
        int $precision,
        string $expected
    ): void {
        $instant = new DateTimeImmutable(
            '2026-12-23 10:34:12.347891',
            new DateTimeZone('UTC')
        );

        self::assertSame(
            $expected,
            OTimestampPrecision::format(
                $instant,
                $precision
            )
        );
    }

    /**
     * Provide expected values for all supported precisions.
     *
     * @return array<string, array{int, string}> Expected formats.
     */
    public static function precisionProvider(): array {
        return [
            'seconds' => [
                0,
                '2026-12-23 10:34:12'
            ],
            'one digit' => [
                1,
                '2026-12-23 10:34:12.3'
            ],
            'two digits' => [
                2,
                '2026-12-23 10:34:12.34'
            ],
            'milliseconds' => [
                3,
                '2026-12-23 10:34:12.347'
            ],
            'four digits' => [
                4,
                '2026-12-23 10:34:12.3478'
            ],
            'five digits' => [
                5,
                '2026-12-23 10:34:12.34789'
            ],
            'microseconds' => [
                6,
                '2026-12-23 10:34:12.347891'
            ]
        ];
    }

    /**
     * Verify that fractional leading and trailing zeros are preserved.
     *
     * @return void
     */
    public function testFractionalZerosArePreserved(): void {
        $instant = new DateTimeImmutable(
            '2026-12-23 10:34:12.007000',
            new DateTimeZone('UTC')
        );

        self::assertSame(
            '2026-12-23 10:34:12.007',
            OTimestampPrecision::format($instant, 3)
        );

        self::assertSame(
            '2026-12-23 10:34:12.007000',
            OTimestampPrecision::format($instant, 6)
        );

        self::assertSame(
            '2026-12-23 10:34:12.00',
            OTimestampPrecision::format($instant, 2)
        );
    }

    /**
     * Verify that precision reduction never rounds into the next second.
     *
     * @return void
     */
    public function testTimestampIsTruncatedWithoutRounding(): void {
        $instant = new DateTimeImmutable(
            '2026-12-31 23:59:59.999999',
            new DateTimeZone('UTC')
        );

        self::assertSame(
            '2026-12-31 23:59:59.999',
            OTimestampPrecision::format($instant, 3)
        );

        self::assertSame(
            '2026-12-31 23:59:59',
            OTimestampPrecision::format($instant, 0)
        );
    }

    /**
     * Verify that formatting preserves the supplied timezone.
     *
     * @return void
     */
    public function testTimestampTimezoneIsPreserved(): void {
        $instant = new DateTimeImmutable(
            '2026-12-23 10:34:12.347891',
            new DateTimeZone('UTC')
        );

        $local_instant = $instant->setTimezone(
            new DateTimeZone('Europe/Madrid')
        );

        self::assertSame(
            '2026-12-23 10:34:12.347',
            OTimestampPrecision::format($instant, 3)
        );

        self::assertSame(
            '2026-12-23 11:34:12.347',
            OTimestampPrecision::format($local_instant, 3)
        );
    }

    /**
     * Verify that unsupported precision values are rejected.
     *
     * @param int $precision Invalid precision.
     *
     * @return void
     */
    #[DataProvider('invalidPrecisionProvider')]
    public function testInvalidPrecisionIsRejected(
        int $precision
    ): void {
        $instant = new DateTimeImmutable(
            '2026-12-23 10:34:12.347891',
            new DateTimeZone('UTC')
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Timestamp precision must be between 0 and 6.'
        );

        OTimestampPrecision::format(
            $instant,
            $precision
        );
    }

    /**
     * Provide unsupported timestamp precisions.
     *
     * @return array<string, array{int}> Invalid precisions.
     */
    public static function invalidPrecisionProvider(): array {
        return [
            'negative' => [-1],
            'above maximum' => [7]
        ];
    }
}
