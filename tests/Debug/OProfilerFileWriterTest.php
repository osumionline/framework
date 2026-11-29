<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Debug;

use Osumi\OsumiFramework\Debug\OProfiler;
use Osumi\OsumiFramework\Debug\OProfilerFileWriter;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OProfilerFileWriterTest extends TestCase {
    private TemporaryProject $project;

    /**
     * Create an isolated project for profiler file output.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->project = new TemporaryProject();
    }

    /**
     * Remove all diagnostic files created by the test.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Read all JSON Lines records from the output file.
     *
     * @return list<array<string, mixed>> Parsed profiler reports.
     *
     * @throws RuntimeException If the file cannot be read.
     * @throws \JsonException If a stored report is invalid JSON.
     */
    private function readReports(): array {
        $path = $this->project->getPath('ofw/logs/profiler.jsonl');
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            throw new RuntimeException('Could not read profiler JSON Lines output.');
        }

        $reports = [];
        foreach ($lines as $line) {
            $report = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($report)) {
                throw new RuntimeException('Profiler output is not a JSON object.');
            }
            $reports[] = $report;
        }

        return $reports;
    }

    /**
     * Verify disabled profiling does not create any log directory.
     *
     * @return void
     */
    public function testDisabledProfilerDoesNotWrite(): void {
        $directory = $this->project->getPath('ofw/logs');

        self::assertFalse(OProfilerFileWriter::append(new OProfiler(), $directory));
        self::assertDirectoryDoesNotExist($directory);
    }

    /**
     * Verify each completed report occupies exactly one valid JSON line.
     *
     * @return void
     */
    public function testWritesOneCompleteJsonLine(): void {
        $profiler = new OProfiler(true);
        $profiler->measure('request.routing', static fn (): int => 42);

        self::assertTrue(OProfilerFileWriter::append(
            $profiler,
            $this->project->getPath('ofw/logs')
        ));

        $reports = $this->readReports();
        self::assertCount(1, $reports);
        self::assertSame(1, $reports[0]['record_format_version']);
        self::assertIsString($reports[0]['recorded_at_utc']);
        self::assertTrue($reports[0]['report']['complete']);
        self::assertSame(1, $reports[0]['report']['measurement_count']);
        self::assertSame('request.routing', $reports[0]['report']['summary'][0]['name']);
        self::assertSame('request.routing', $reports[0]['report']['measurements'][0]['name']);
    }

    /**
     * Verify independent requests append reports instead of replacing them.
     *
     * @return void
     */
    public function testAppendsTwoIndependentReports(): void {
        $directory = $this->project->getPath('ofw/logs');

        foreach (['first', 'second'] as $name) {
            $profiler = new OProfiler(true);
            $profiler->measure($name, static fn (): bool => true);
            self::assertTrue(OProfilerFileWriter::append($profiler, $directory));
        }

        $reports = $this->readReports();
        self::assertCount(2, $reports);
        self::assertSame('first', $reports[0]['report']['summary'][0]['name']);
        self::assertSame('second', $reports[1]['report']['summary'][0]['name']);
    }

    /**
     * Verify an open span prevents persistence of an incomplete report.
     *
     * @return void
     */
    public function testRefusesIncompleteReport(): void {
        $profiler = new OProfiler(true);
        $profiler->start('request.total');

        $directory = $this->project->getPath('ofw/logs');
        self::assertFalse(OProfilerFileWriter::append($profiler, $directory));
        self::assertDirectoryDoesNotExist($directory);
    }

    /**
     * Verify an empty destination path is not accepted.
     *
     * @return void
     */
    public function testRejectsEmptyDirectory(): void {
        $profiler = new OProfiler(true);
        $profiler->measure('request.total', static function (): void {});

        self::assertFalse(OProfilerFileWriter::append($profiler, ''));
    }

    /**
     * Verify inaccessible destinations return false without PHP warnings.
     *
     * @return void
     */
    public function testRejectsFileUsedAsDirectory(): void {
        $path = $this->project->getPath('blocked');
        if (file_put_contents($path, 'occupied', LOCK_EX) === false) {
            throw new RuntimeException('Could not create blocked fixture.');
        }

        $profiler = new OProfiler(true);
        $profiler->measure('request.total', static fn (): bool => true);

        self::assertFalse(OProfilerFileWriter::append($profiler, $path));
        self::assertSame('occupied', file_get_contents($path));
    }
    /**
     * Verify the bounded log drops old records and stores a complete new line.
     *
     * @return void
     */
    public function testTruncatesLogAfterSizeLimit(): void {
        $directory = $this->project->getPath('ofw/logs');
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create log fixture directory.');
        }

        $path = $directory . '/profiler.jsonl';
        if (file_put_contents($path, str_repeat('x', 10 * 1024 * 1024)) === false) {
            throw new RuntimeException('Could not create oversized log fixture.');
        }

        $profiler = new OProfiler(true);
        $profiler->measure('request.total', static fn (): bool => true);

        self::assertTrue(OProfilerFileWriter::append($profiler, $directory));
        $reports = $this->readReports();
        self::assertCount(1, $reports);
        self::assertSame('request.total', $reports[0]['report']['summary'][0]['name']);
        self::assertLessThan(10 * 1024 * 1024, filesize($path));
    }

}
