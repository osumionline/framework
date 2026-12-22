<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use InvalidArgumentException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OOrmTimestampConfigurationTest extends TestCase {
    private TemporaryProject $project;

    /**
     * Create an isolated project for configuration testing.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
    }

    /**
     * Remove the isolated project after each test.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Verify that automatic timestamps default to second precision.
     *
     * @return void
     */
    public function testDefaultTimestampPrecisionIsZero(): void {
        $config = new OConfig(
            $this->project->getBasePath()
        );

        self::assertSame(
            0,
            $config->getOrmTimestampPrecision()
        );
    }

    /**
     * Verify that all supported precisions can be configured.
     *
     * @param int $precision Configured timestamp precision.
     *
     * @return void
     */
    #[DataProvider('validPrecisionProvider')]
    public function testConfiguredPrecisionIsLoaded(
        int $precision
    ): void {
        $this->project->writeConfig([
            'orm' => [
                'timestamp_precision' => $precision
            ]
        ]);

        $config = new OConfig(
            $this->project->getBasePath()
        );

        self::assertSame(
            $precision,
            $config->getOrmTimestampPrecision()
        );
    }

    /**
     * Provide all supported timestamp precisions.
     *
     * @return array<string, array{int}> Valid precisions.
     */
    public static function validPrecisionProvider(): array {
        return [
            'seconds' => [0],
            'one digit' => [1],
            'two digits' => [2],
            'milliseconds' => [3],
            'four digits' => [4],
            'five digits' => [5],
            'microseconds' => [6]
        ];
    }

    /**
     * Verify that timestamp precision can be changed programmatically.
     *
     * @return void
     */
    public function testPrecisionCanBeSetProgrammatically(): void {
        $config = new OConfig(
            $this->project->getBasePath()
        );

        $config->setOrmTimestampPrecision(6);

        self::assertSame(
            6,
            $config->getOrmTimestampPrecision()
        );

        $config->setOrmTimestampPrecision(0);

        self::assertSame(
            0,
            $config->getOrmTimestampPrecision()
        );
    }

    /**
     * Verify that environment configuration can override the base precision.
     *
     * @return void
     */
    public function testEnvironmentCanOverridePrecision(): void {
        $this->project->writeConfig([
            'environment' => 'dev',
            'orm' => [
                'timestamp_precision' => 3
            ]
        ]);

        $this->project->writeConfig([
            'orm' => [
                'timestamp_precision' => 0
            ]
        ], 'dev');

        $config = new OConfig(
            $this->project->getBasePath()
        );

        self::assertSame(
            0,
            $config->getOrmTimestampPrecision()
        );
    }

    /**
     * Verify that omitted environment settings preserve the base precision.
     *
     * @return void
     */
    public function testEnvironmentInheritsBasePrecision(): void {
        $this->project->writeConfig([
            'environment' => 'dev',
            'orm' => [
                'timestamp_precision' => 3
            ]
        ]);

        $this->project->writeConfig([
            'name' => 'Development'
        ], 'dev');

        $config = new OConfig(
            $this->project->getBasePath()
        );

        self::assertSame(
            3,
            $config->getOrmTimestampPrecision()
        );
    }

    /**
     * Verify that invalid JSON configuration values are rejected.
     *
     * @param mixed $value Invalid configuration value.
     *
     * @return void
     */
    #[DataProvider('invalidConfigurationProvider')]
    public function testInvalidConfiguredPrecisionIsRejected(
        mixed $value
    ): void {
        $this->project->writeConfig([
            'orm' => [
                'timestamp_precision' => $value
            ]
        ]);

        $this->expectException(
            InvalidArgumentException::class
        );

        new OConfig(
            $this->project->getBasePath()
        );
    }

    /**
     * Provide invalid timestamp precision configuration values.
     *
     * @return array<string, array{mixed}> Invalid values.
     */
    public static function invalidConfigurationProvider(): array {
        return [
            'negative' => [-1],
            'above maximum' => [7],
            'numeric string' => ['3'],
            'float' => [3.5],
            'boolean' => [true],
            'null' => [null],
            'array' => [[3]]
        ];
    }

    /**
     * Verify that an invalid ORM configuration section is rejected.
     *
     * @return void
     */
    public function testInvalidOrmSectionIsRejected(): void {
        $this->project->writeConfig([
            'orm' => true
        ]);

        $this->expectException(
            InvalidArgumentException::class
        );

        new OConfig(
            $this->project->getBasePath()
        );
    }

    /**
     * Verify that invalid precision values cannot be set programmatically.
     *
     * @param int $precision Invalid precision.
     *
     * @return void
     */
    #[DataProvider('invalidPrecisionProvider')]
    public function testInvalidProgrammaticPrecisionIsRejected(
        int $precision
    ): void {
        $config = new OConfig(
            $this->project->getBasePath()
        );

        $this->expectException(
            InvalidArgumentException::class
        );

        $this->expectExceptionMessage(
            'Timestamp precision must be between 0 and 6.'
        );

        $config->setOrmTimestampPrecision($precision);
    }

    /**
     * Provide unsupported integer precision values.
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
