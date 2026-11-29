<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use Osumi\OsumiFramework\Core\OComponent;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Core\OMiddleware;
use Osumi\OsumiFramework\Debug\OProfiler;
use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;
use Osumi\OsumiFramework\Routing\ORoute;
use Osumi\OsumiFramework\Tests\Fixtures\Component\BasicComponent;
use Osumi\OsumiFramework\Tests\Fixtures\Component\ThrowingPhpComponent;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Web\OStreamResponse;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ProfiledRequestDTO extends ODTO {
    #[ODTOField(required: true)]
    public ?int $id = null;
}

/**
 * A stream-only component with a typed DTO parameter.
 */
final class ProfiledRequestComponent extends OComponent {
    /**
     * Generate a response containing the validated ID.
     *
     * @param ProfiledRequestDTO $dto The parsed request.
     *
     * @return OStreamResponse Response containing the ID.
     *
     * @throws RuntimeException If the stream cannot be created.
     */
    public function run(ProfiledRequestDTO $dto): OStreamResponse {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Could not open test stream.');
        }
        fwrite($stream, (string) $dto->id);
        rewind($stream);

        return new OStreamResponse($stream);
    }
}

final class ProfiledRequestStopMiddleware {
    /**
     * Stop the request before the component is instantiated.
     *
     * @param string $phase Middleware phase.
     * @param array<string, mixed> $data Phase data.
     *
     * @return array{stop: bool, status_code: int, message: string}|array{} Result.
     */
    public static function handle(string $phase, array $data): array {
        if ($phase !== OMiddleware::PHASE_BEFORE) {
            return [];
        }
        return ['stop' => true, 'status_code' => 403, 'message' => 'Blocked'];
    }
}

final class ProfiledRequestThrowMiddleware {
    /**
     * Raise a controlled exception after rendering.
     *
     * @param string $phase Middleware phase.
     * @param array<string, mixed> $data Phase data.
     *
     * @return array<string, mixed> Empty middleware result.
     *
     * @throws RuntimeException During the afterRender phase.
     */
    public static function handle(string $phase, array $data): array {
        if ($phase === OMiddleware::PHASE_AFTER_RENDER) {
            throw new RuntimeException('Middleware exploded.');
        }
        return [];
    }
}

final class OProfilerRequestIntegrationTest extends TestCase {
    private TemporaryProject $project;
    private OCore $core;
    private bool $had_core;
    private mixed $previous_core;
    /** @var array<string, mixed> */
    private array $previous_server;
    /** @var array<array-key, mixed> */
    private array $previous_get;
    /** @var array<array-key, mixed> */
    private array $previous_post;
    /** @var array<array-key, mixed> */
    private array $previous_files;

    /**
     * Build a disposable application environment for the HTTP pipeline.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->project = new TemporaryProject();
        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->previous_server = $_SERVER;
        $this->previous_get = $_GET;
        $this->previous_post = $_POST;
        $this->previous_files = $_FILES;

        $config = new OConfig($this->project->getBasePath());
        $config->setLog('name', 'request-profiler-test');
        $this->core = new OCore();
        $this->core->config = $config;
        $GLOBALS['core'] = $this->core;

        $template_directory = $config->getDir('ofw_template');
        if (!mkdir($template_directory, 0755, true) && !is_dir($template_directory)) {
            throw new RuntimeException('Could not create test template directory.');
        }

        $composer_file = $config->getDir('ofw_base') . 'composer.json';

        $composer_content = json_encode(
            ['version' => '9.9.0'],
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents(
            $composer_file,
            $composer_content,
            LOCK_EX
        ) === false) {
            throw new RuntimeException(
                'Could not create temporary framework composer.json.'
            );
        }

        if (file_put_contents(
            $template_directory . 'error.html',
            '<h1>Error {{status_code}}</h1><p>{{message}}</p>',
            LOCK_EX
        ) === false) {
            throw new RuntimeException('Could not write test error template.');
        }

        $this->setProfilerEnabled(true);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/profile';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        ORoute::$routes = [];
        OMiddleware::setGlobal([]);
        OMiddleware::reset();
        http_response_code(200);
    }

    /**
     * Restore global request state after each test.
     *
     * @return void
     */
    protected function tearDown(): void {
        ORoute::$routes = [];
        OMiddleware::setGlobal([]);
        OMiddleware::reset();
        $_SERVER = $this->previous_server;
        $_GET = $this->previous_get;
        $_POST = $this->previous_post;
        $_FILES = $this->previous_files;
        if ($this->had_core) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }
        http_response_code(200);
        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Inject an enabled or disabled profiler without loading a real application.
     *
     * @param bool $enabled Whether to collect timings.
     *
     * @return void
     */
    private function setProfilerEnabled(bool $enabled): void {
        $property = new ReflectionProperty(OCore::class, 'profiler');
        $property->setValue($this->core, new OProfiler($enabled));
    }

    /**
     * Execute the current request and capture the emitted body.
     *
     * @return string Response body.
     *
     * @throws RuntimeException If the output buffer cannot be created.
     */
    private function captureResponse(): string {
        $level = ob_get_level();
        if (!ob_start()) {
            throw new RuntimeException('Could not start output buffering.');
        }
        try {
            $this->core->run();
            $body = ob_get_contents();
            if (!is_string($body)) {
                throw new RuntimeException('Could not read response body.');
            }
            return $body;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * Return the names of all completed profiler spans.
     *
     * @return list<string> Span names in completion order.
     */
    private function names(): array {
        return array_column($this->core->getProfiler()->getMeasurements(), 'name');
    }

    /**
     * Ensure a disabled profiler never records normal request phases.
     *
     * @return void
     */
    public function testDisabledProfilerPreservesResponse(): void {
        $this->setProfilerEnabled(false);
        ORoute::get('/profile', BasicComponent::class);
        self::assertStringContainsString('Default', $this->captureResponse());
        self::assertSame([], $this->names());
    }

    /**
     * Verify each normal HTML phase is recorded within the request span.
     *
     * @return void
     */
    public function testNormalComponentRequestRecordsAllPhases(): void {
        ORoute::get('/profile', BasicComponent::class);
        self::assertStringContainsString('Default', $this->captureResponse());
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.component.construct',
            'request.component.render',
            'request.middleware.afterRender',
            'request.middleware.afterResponse',
            'request.total'
        ], $this->names());
        $measurements = $this->core->getProfiler()->getMeasurements();
        self::assertSame(0, $measurements[count($measurements) - 1]['depth']);
        self::assertGreaterThanOrEqual(
            $measurements[0]['duration_ns'],
            $measurements[count($measurements) - 1]['duration_ns']
        );
    }

    /**
     * Verify static views are rendered in their own measured phase.
     *
     * @return void
     */
    public function testStaticViewRecordsViewRender(): void {
        $path = $this->project->getPath('src/page.html');
        if (file_put_contents($path, 'view-content', LOCK_EX) === false) {
            throw new RuntimeException('Could not create static view.');
        }
        ORoute::view('/profile', 'page.html');
        self::assertSame('view-content', $this->captureResponse());
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.view.render',
            'request.middleware.afterRender',
            'request.middleware.afterResponse',
            'request.total'
        ], $this->names());
    }

    /**
     * Verify a typed DTO and streamed response pass through the same profiler.
     *
     * @return void
     */
    public function testDtoStreamRequestRecordsDtoAndBothMiddlewarePhases(): void {
        ORoute::get('/profile/:id', ProfiledRequestComponent::class);
        $_SERVER['REQUEST_URI'] = '/profile/42';
        self::assertSame('42', $this->captureResponse());
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.component.construct',
            'request.dto',
            'request.component.render',
            'request.middleware.afterRender',
            'request.middleware.afterResponse',
            'request.total'
        ], $this->names());
    }

    /**
     * Verify a before-middleware stop skips component spans.
     *
     * @return void
     */
    public function testBeforeStopRecordsOnlyExecutedPhases(): void {
        ORoute::get('/profile', BasicComponent::class, [
            'before' => [ProfiledRequestStopMiddleware::class]
        ]);
        $body = $this->captureResponse();
        self::assertStringContainsString('<h1>Error 403</h1>', $body);
        self::assertSame(403, http_response_code());
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.middleware.afterResponse',
            'request.total'
        ], $this->names());
    }

    /**
     * Verify OPTIONS exits cleanly without executing middlewares or components.
     *
     * @return void
     */
    public function testOptionsReturnClosesRequestSpan(): void {
        ORoute::get('/profile', BasicComponent::class);
        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        self::assertSame('', $this->captureResponse());
        self::assertSame([
            'request.routing',
            'request.total'
        ], $this->names());
    }

    /**
     * Verify an exception during route preparation closes both active spans.
     *
     * @return void
     */
    public function testRoutingExceptionClosesRequestAndRoutingSpans(): void {
        ORoute::get('/profile', BasicComponent::class);
        $_GET = [0 => 'invalid'];
        try {
            $this->captureResponse();
            self::fail('Expected an invalid parameter exception.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('parameter keys', $exception->getMessage());
        }
        self::assertSame(['request.routing', 'request.total'], $this->names());
    }

    /**
     * Verify template-rendering exceptions retain their original meaning.
     *
     * @return void
     */
    public function testComponentRenderExceptionClosesAllSpans(): void {
        ORoute::get('/profile', ThrowingPhpComponent::class);
        try {
            $this->captureResponse();
            self::fail('Expected a template exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('Template exploded.', $exception->getMessage());
        }
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.component.construct',
            'request.component.render',
            'request.total'
        ], $this->names());
    }

    /**
     * Verify streamed middleware failures still close the request span.
     *
     * @return void
     */
    public function testStreamMiddlewareExceptionClosesAllSpans(): void {
        ORoute::get('/profile/:id', ProfiledRequestComponent::class, [
            'afterRender' => [ProfiledRequestThrowMiddleware::class]
        ]);
        $_SERVER['REQUEST_URI'] = '/profile/42';
        try {
            $this->captureResponse();
            self::fail('Expected a middleware exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('Middleware exploded.', $exception->getMessage());
        }
        self::assertSame([
            'request.routing',
            'request.middleware.before',
            'request.component.construct',
            'request.dto',
            'request.component.render',
            'request.middleware.afterRender',
            'request.total'
        ], $this->names());
        self::assertFalse(OMiddleware::isStreamingResponse());
    }

    /**
     * Verify enabled file output preserves the HTTP body and writes a report.
     *
     * @return void
     *
     * @throws \JsonException If the report is not valid JSON.
     */
    public function testFileOutputPreservesResponseAndWritesReport(): void {
        $this->core->config->setProfilerOutput('file');
        ORoute::get('/profile', BasicComponent::class);

        $body = $this->captureResponse();

        self::assertStringContainsString('Default', $body);

        $path = $this->project->getPath('ofw/logs/profiler.jsonl');
        self::assertFileExists($path);

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $record['record_format_version']);
        self::assertTrue($record['report']['complete']);
        self::assertSame(
            'request.total',
            $record['report']['measurements'][count($record['report']['measurements']) - 1]['name']
        );
    }

    /**
     * Verify file output remains disabled when profiling is disabled.
     *
     * @return void
     */
    public function testDisabledProfilerDoesNotWriteFile(): void {
        $this->setProfilerEnabled(false);
        $this->core->config->setProfilerOutput('file');

        ORoute::get('/profile', BasicComponent::class);

        self::assertStringContainsString('Default', $this->captureResponse());

        self::assertFileDoesNotExist(
            $this->project->getPath('ofw/logs/profiler.jsonl')
        );
    }

    /**
     * Verify application exceptions propagate even when file output is enabled.
     *
     * @return void
     *
     * @throws \JsonException If the report is not valid JSON.
     */
    public function testExceptionStillWritesCompletedProfilerReport(): void {
        $this->core->config->setProfilerOutput('file');
        ORoute::get('/profile', ThrowingPhpComponent::class);

        try {
            $this->captureResponse();
            self::fail('Expected a template exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('Template exploded.', $exception->getMessage());
        }

        $path = $this->project->getPath('ofw/logs/profiler.jsonl');
        self::assertFileExists($path);

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);

        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($record['report']['complete']);
        self::assertContains(
            'request.total',
            array_column($record['report']['measurements'], 'name')
        );
    }
}
