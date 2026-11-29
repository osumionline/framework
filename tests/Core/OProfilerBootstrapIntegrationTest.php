<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OProfilerBootstrapIntegrationTest extends TestCase {
    /**
     * Create a disposable bootstrap fixture and run it in an isolated PHP process.
     *
     * @param bool $enabled Whether the fixture enables profiling.
     * @param bool $with_routes Whether to create its routes directory and route file.
     *
     * @return array{
     *     loaded: bool,
     *     error_class: string|null,
     *     enabled: bool,
     *     route_count: int,
     *     measurements: list<array<string, mixed>>
     * } Worker result.
     *
     * @throws RuntimeException If the fixture or child process fails unexpectedly.
     * @throws \JsonException If a JSON document cannot be encoded or decoded.
     */
    private static function runBootstrap(bool $enabled, bool $with_routes): array {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('The proc_open function is required.');
        }

        $root = dirname(__DIR__, 2);
        $project = new TemporaryProject();

        try {
            foreach ([
                'src/Core/OCore.php' => 'vendor/osumionline/framework/src/Core/OCore.php',
                'src/Assets/locale/es.po' => 'vendor/osumionline/framework/src/Assets/locale/es.po',
                'src/Tools/functions.php' => 'vendor/osumionline/framework/src/Tools/functions.php'
            ] as $source => $destination) {
                $contents = file_get_contents($root . '/' . $source);

                if ($contents === false) {
                    throw new RuntimeException("Cannot read fixture source '{$source}'.");
                }

                self::writeFile($project, $destination, $contents);
            }

            $project->writeConfig([
                'lang' => 'es',
                'log' => ['name' => 'profiler-bootstrap-test'],
                'profiler' => ['enabled' => $enabled]
            ]);

            if ($with_routes) {
                self::writeFile(
                    $project,
                    'src/Routes/BenchmarkRoutes.php',
                    <<<'ROUTES'
<?php

declare(strict_types=1);

\Osumi\OsumiFramework\Routing\ORoute::get('/benchmark', 'Bench\\Component');
ROUTES
                );
            }

            self::writeFile(
                $project,
                'worker.php',
                <<<'WORKER'
<?php

declare(strict_types=1);

use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Routing\ORoute;

$root = $argv[1] ?? null;

if (!is_string($root)) {
    throw new RuntimeException('Missing framework root.');
}

require_once $root . '/vendor/autoload.php';
require_once __DIR__ . '/vendor/osumionline/framework/src/Core/OCore.php';

$core = new OCore();
$GLOBALS['core'] = $core;
$error_class = null;

try {
    $core->load(true);
} catch (Throwable $error) {
    $error_class = $error::class;
}

echo json_encode([
    'loaded' => $error_class === null,
    'error_class' => $error_class,
    'enabled' => $core->getProfiler()->isEnabled(),
    'route_count' => count(ORoute::$routes),
    'measurements' => $core->getProfiler()->getMeasurements()
], JSON_THROW_ON_ERROR) . "\n";
WORKER
            );

            $process = proc_open(
                [PHP_BINARY, $project->getPath('worker.php'), $root],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w']
                ],
                $pipes
            );

            if (!is_resource($process)) {
                throw new RuntimeException('Could not start bootstrap worker.');
            }

            fclose($pipes[0]);

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);

            fclose($pipes[1]);
            fclose($pipes[2]);

            $exit_code = proc_close($process);

            if (
                $exit_code !== 0 ||
                !is_string($stdout) ||
                !is_string($stderr) ||
                $stderr !== ''
            ) {
                throw new RuntimeException(
                    'Bootstrap worker failed: ' . (string) $stderr
                );
            }

            $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

            if (
                !is_array($result) ||
                !is_bool($result['loaded'] ?? null) ||
                !is_bool($result['enabled'] ?? null) ||
                !is_int($result['route_count'] ?? null) ||
                !is_array($result['measurements'] ?? null) ||
                !array_key_exists('error_class', $result)
            ) {
                throw new RuntimeException('Bootstrap worker returned invalid data.');
            }

            return $result;
        } finally {
            $project->remove();
        }
    }

    /**
     * Write a file inside an isolated fixture, creating its parent directories.
     *
     * @param TemporaryProject $project Destination project.
     * @param string $relative_path Relative file path.
     * @param string $content File contents.
     *
     * @return void
     *
     * @throws RuntimeException If the destination cannot be created or written.
     */
    private static function writeFile(
        TemporaryProject $project,
        string $relative_path,
        string $content
    ): void {
        $path = $project->getPath($relative_path);
        $directory = dirname($path);

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0755, true) &&
            !is_dir($directory)
        ) {
            throw new RuntimeException("Cannot create directory '{$directory}'.");
        }

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException("Cannot write fixture file '{$path}'.");
        }
    }

    /**
     * Ensure a successful bootstrap does not collect measurements by default.
     *
     * @return void
     */
    public function testDisabledProfilerDoesNotRecordBootstrap(): void {
        $result = self::runBootstrap(false, true);

        self::assertTrue($result['loaded']);
        self::assertNull($result['error_class']);
        self::assertFalse($result['enabled']);
        self::assertSame(1, $result['route_count']);
        self::assertSame([], $result['measurements']);
    }

    /**
     * Ensure enabled profiling records correctly nested bootstrap phases.
     *
     * @return void
     */
    public function testEnabledProfilerRecordsNestedBootstrapMeasurements(): void {
        $result = self::runBootstrap(true, true);

        self::assertTrue($result['loaded']);
        self::assertNull($result['error_class']);
        self::assertTrue($result['enabled']);
        self::assertSame(1, $result['route_count']);

        $measurements = $result['measurements'];

        self::assertCount(2, $measurements);
        self::assertSame(
            ['core.routes.load', 'core.bootstrap.after_config'],
            array_column($measurements, 'name')
        );
        self::assertSame(
            [1, 0],
            array_column($measurements, 'depth')
        );
        self::assertGreaterThan(0, $measurements[0]['duration_ns']);
        self::assertGreaterThanOrEqual(
            $measurements[0]['duration_ns'],
            $measurements[1]['duration_ns']
        );
    }

    /**
     * Confirm both active spans are closed if the routes directory is missing.
     *
     * @return void
     */
    public function testEnabledProfilerClosesMeasurementsOnBootstrapFailure(): void {
        $result = self::runBootstrap(true, false);

        self::assertFalse($result['loaded']);
        self::assertSame(RuntimeException::class, $result['error_class']);
        self::assertTrue($result['enabled']);
        self::assertSame(
            ['core.routes.load', 'core.bootstrap.after_config'],
            array_column($result['measurements'], 'name')
        );
        self::assertSame(
            [1, 0],
            array_column($result['measurements'], 'depth')
        );
    }

    /**
     * Confirm disabled profiling does not change error propagation.
     *
     * @return void
     */
    public function testDisabledProfilerPreservesBootstrapFailure(): void {
        $result = self::runBootstrap(false, false);

        self::assertFalse($result['loaded']);
        self::assertSame(RuntimeException::class, $result['error_class']);
        self::assertFalse($result['enabled']);
        self::assertSame([], $result['measurements']);
    }
}
