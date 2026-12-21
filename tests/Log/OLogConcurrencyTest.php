<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Log;

use Osumi\OsumiFramework\Tests\Support\OLogProcessRunner;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;

final class OLogConcurrencyTest extends TestCase {
    private TemporaryProject $project;
    private OLogProcessRunner $runner;

    /**
     * Create an isolated project with an existing logging directory.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
        $this->runner = new OLogProcessRunner();

        self::assertTrue(mkdir($this->project->getPath('logs'), 0700));
    }

    /**
     * Remove the fixture after all writer processes have been reaped.
     */
    protected function tearDown(): void {
        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Validate the process harness with a seeded log and concurrent appends.
     *
     * This is a control scenario, not a proof of rotation safety.
     */
    public function testProcessWavesPreserveRecordsWithoutRotation(): void {
        $payload_size = 128;

        $seed_results = $this->runner->runWave(
            $this->project,
            [0 => 2],
            $payload_size
        );

        $writer_results = $this->runner->runWave(
            $this->project,
            [1 => 4, 2 => 4, 3 => 4, 4 => 4],
            $payload_size
        );

        self::assertSame([0], array_keys($seed_results));
        self::assertSame([1, 2, 3, 4], array_keys($writer_results));
        $pids = array_column($writer_results, 'pid');
        self::assertCount(4, array_unique($pids));
        self::assertNotContains(getmypid(), $pids);

        $expected_workers = [0 => 2, 1 => 4, 2 => 4, 3 => 4, 4 => 4];
        $results = $seed_results + $writer_results;
        $expected = [];

        foreach ($expected_workers as $worker => $count) {
            $result = $results[$worker];

            self::assertSame($count, $result['attempted']);
            self::assertSame($count, $result['accepted']);
            self::assertSame(0, $result['rejected']);
            self::assertSame([], $result['warnings']);
            self::assertSame([], $result['exceptions']);

            for ($sequence = 1; $sequence <= $count; $sequence++) {
                $expected["{$worker}:{$sequence}"] = str_repeat(
                    chr(65 + ($worker % 26)),
                    $payload_size
                );
            }
        }

        $path = $this->project->getPath('logs/olog-test.log');
        $files = glob($this->project->getPath('logs/*.log'));

        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertFileExists($path);

        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertNotSame('', $content);
        self::assertLessThanOrEqual(1024 * 1024, strlen($content));
        self::assertStringEndsWith("\n", $content);

        $lines = explode("\n", $content);
        array_pop($lines);
        self::assertCount(count($expected), $lines);

        $observed = [];

        foreach ($lines as $line) {
            $matched = preg_match(
                '/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] - \[INFO\]'
                . ' - \[OLogProcessTest\] - \[OLogWriter\.php - \d+\]'
                . ' - OFW-OLOG worker=(\d+) seq=(\d+) payload=([A-Z]+)\r?$/D',
                $line,
                $matches
            );

            self::assertSame(1, $matched, 'Invalid OLog record: ' . $line);

            $identity = $matches[1] . ':' . $matches[2];

            self::assertArrayHasKey($identity, $expected);
            self::assertArrayNotHasKey($identity, $observed);
            self::assertSame($expected[$identity], $matches[3]);

            $observed[$identity] = $matches[3];
        }

        ksort($expected);
        ksort($observed);
        self::assertSame($expected, $observed);
    }
}
