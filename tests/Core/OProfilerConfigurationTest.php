<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use InvalidArgumentException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;

final class OProfilerConfigurationTest extends TestCase {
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
     * Remove the isolated project after every test.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Verify profiling is disabled when no configuration is provided.
     *
     * @return void
     */
    public function testProfilerIsDisabledByDefault(): void {
        $config = new OConfig($this->project->getBasePath());

        self::assertFalse($config->getProfilerEnabled());
    }

    /**
     * Verify profiling can be enabled through Config.json.
     *
     * @return void
     */
    public function testProfilerCanBeEnabled(): void {
        $this->project->writeConfig([
            'profiler' => ['enabled' => true]
        ]);

        $config = new OConfig($this->project->getBasePath());

        self::assertTrue($config->getProfilerEnabled());
    }

    /**
     * Verify explicit disabling is supported.
     *
     * @return void
     */
    public function testProfilerCanBeExplicitlyDisabled(): void {
        $this->project->writeConfig([
            'profiler' => ['enabled' => false]
        ]);

        $config = new OConfig($this->project->getBasePath());

        self::assertFalse($config->getProfilerEnabled());
    }

    /**
     * Verify environment configuration overrides the base setting.
     *
     * @return void
     */
    public function testEnvironmentCanOverrideProfilerSetting(): void {
        $this->project->writeConfig([
            'environment' => 'dev',
            'profiler' => ['enabled' => false]
        ]);

        $this->project->writeConfig(
            ['profiler' => ['enabled' => true]],
            'dev'
        );

        $config = new OConfig($this->project->getBasePath());

        self::assertTrue($config->getProfilerEnabled());
    }

    /**
     * Verify the enabled flag must be a boolean.
     *
     * @return void
     */
    public function testRejectsNonBooleanProfilerSetting(): void {
        $this->project->writeConfig([
            'profiler' => ['enabled' => 'true']
        ]);

        $this->expectException(InvalidArgumentException::class);

        new OConfig($this->project->getBasePath());
    }

    /**
     * Verify the profiler configuration must be an object.
     *
     * @return void
     */
    public function testRejectsInvalidProfilerConfiguration(): void {
        $this->project->writeConfig([
            'profiler' => true
        ]);

        $this->expectException(InvalidArgumentException::class);

        new OConfig($this->project->getBasePath());
    }

    /**
     * Verify a new core exposes a disabled profiler before loading.
     *
     * @return void
     */
    public function testCoreStartsWithDisabledProfiler(): void {
        $core = new OCore();

        self::assertFalse($core->getProfiler()->isEnabled());
        self::assertSame(
            [],
            $core->getProfiler()->getMeasurements()
        );
    }

    /**
     * Verify the profiler does not write reports by default.
     *
     * @return void
     */
    public function testProfilerOutputDefaultsToNone(): void {
        $config = new OConfig($this->project->getBasePath());

        self::assertSame('none', $config->getProfilerOutput());
    }

    /**
     * Verify environment configuration can override the report destination.
     *
     * @return void
     */
    public function testEnvironmentCanOverrideProfilerOutput(): void {
        $this->project->writeConfig([
            'environment' => 'dev',
            'profiler' => [
                'enabled' => true,
                'output' => 'none'
            ]
        ]);

        $this->project->writeConfig([
            'profiler' => ['output' => 'file']
        ], 'dev');

        $config = new OConfig($this->project->getBasePath());

        self::assertTrue($config->getProfilerEnabled());
        self::assertSame('file', $config->getProfilerOutput());
    }

    /**
     * Reject unsupported profiler output destinations.
     *
     * @return void
     */
    public function testRejectsUnsupportedProfilerOutput(): void {
        $this->project->writeConfig([
            'profiler' => ['output' => 'stdout']
        ]);

        $this->expectException(InvalidArgumentException::class);

        new OConfig($this->project->getBasePath());
    }

    /**
     * Reject non-string profiler output configuration.
     *
     * @return void
     */
    public function testRejectsNonStringProfilerOutput(): void {
        $this->project->writeConfig([
            'profiler' => ['output' => true]
        ]);

        $this->expectException(InvalidArgumentException::class);

        new OConfig($this->project->getBasePath());
    }
}
