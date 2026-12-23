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

    /**
     * Verify timestamp normalization produces canonical values without
     * losing significant fractional digits.
     *
     * @param string $value Raw timestamp.
     * @param int $precision Effective precision.
     * @param string|null $expected Expected normalized value.
     *
     * @return void
     */
    #[DataProvider('normalizationProvider')]
    public function testTimestampNormalization(
        string $value,
        int $precision,
        ?string $expected
    ): void {
        self::assertSame(
            $expected,
            OTimestampPrecision::normalizeDateTimeValue(
                $value,
                $precision
            )
        );
    }

    /**
     * Provide canonical, non-canonical and invalid timestamp values.
     *
     * @return array<string, array{string, int, string|null}>
     */
    public static function normalizationProvider(): array {
        $base = '2026-12-23 10:34:12';

        return [
            'canonical seconds' => [
                $base,
                0,
                $base
            ],
            'canonical tenths' => [
                $base . '.1',
                1,
                $base . '.1'
            ],
            'canonical hundredths' => [
                $base . '.12',
                2,
                $base . '.12'
            ],
            'canonical milliseconds' => [
                $base . '.123',
                3,
                $base . '.123'
            ],
            'canonical four digits' => [
                $base . '.1234',
                4,
                $base . '.1234'
            ],
            'canonical five digits' => [
                $base . '.12345',
                5,
                $base . '.12345'
            ],
            'canonical microseconds' => [
                $base . '.123456',
                6,
                $base . '.123456'
            ],
            'leading fractional zeros' => [
                $base . '.007',
                3,
                $base . '.007'
            ],
            'missing fraction' => [
                $base,
                3,
                $base . '.000'
            ],
            'shorter fraction' => [
                $base . '.1',
                3,
                $base . '.100'
            ],
            'excess zero digits' => [
                $base . '.123000',
                3,
                $base . '.123'
            ],
            'legacy zero fraction' => [
                $base . '.000000',
                0,
                $base
            ],
            'loss of precision' => [
                $base . '.123001',
                3,
                null
            ],
            'invalid millisecond date' => [
                '2026-02-30 10:34:12.123',
                3,
                null
            ],
            'invalid microsecond date' => [
                '2026-02-30 10:34:12.123456',
                6,
                null
            ],
            'invalid millisecond time' => [
                '2026-12-23 25:34:12.123',
                3,
                null
            ],
            'invalid microsecond time' => [
                '2026-12-23 25:34:12.123456',
                6,
                null
            ],
            'invalid fractional separator' => [
                $base . ',123',
                3,
                null
            ],
            'excess fractional digits' => [
                $base . '.1234560',
                6,
                null
            ]
        ];
    }

    /**
     * Verify that canonical timestamp fast paths do not accept local
     * times that are skipped by a daylight saving time transition.
     *
     * @return void
     */
    public function testRejectsNonexistentLocalTimestamp(): void {
        $previous_timezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Europe/Madrid');

            self::assertNull(
                OTimestampPrecision::normalizeDateTimeValue(
                    '2026-03-29 02:30:00',
                    0
                )
            );

            self::assertNull(
                OTimestampPrecision::normalizeDateTimeValue(
                    '2026-03-29 02:30:00.123',
                    3
                )
            );

            self::assertNull(
                OTimestampPrecision::normalizeDateTimeValue(
                    '2026-03-29 02:30:00.123456',
                    6
                )
            );
        } finally {
            date_default_timezone_set($previous_timezone);
        }
    }
}
