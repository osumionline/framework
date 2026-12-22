<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Support;

use RuntimeException;

/**
 * Coordinate isolated native OLog writer processes.
 *
 * Output is redirected to files rather than process pipes to avoid
 * pipe-buffer deadlocks and Windows-specific non-blocking pipe behavior.
 */
final class OLogProcessRunner {
    private const int START_TIMEOUT_NS = 15000000000;
    private const int WRITE_TIMEOUT_NS = 30000000000;
    private const int STOP_TIMEOUT_NS = 3000000000;

    /**
     * Run a synchronized wave of independent PHP writers.
     *
     * @param TemporaryProject $project Isolated test project.
     * @param array<int, int> $workers Map of worker IDs to message counts.
     * @param int $payload_size Number of payload bytes per message.
     * @param int $max_file_size Maximum file size in MiB.
     * @param int $max_num_files Configured history count.
     * @param string $log_name Log file name without extension.
     *
     * @return array<int, array{
     *     pid: int,
     *     worker: int,
     *     attempted: int,
     *     accepted: int,
     *     rejected: int,
     *     warnings: list<string>,
     *     exceptions: list<string>
     * }> Writer results indexed by worker ID.
     */
    public function runWave(
        TemporaryProject $project,
        array $workers,
        int $payload_size,
        int $max_file_size = 1,
        int $max_num_files = 3,
        string $log_name = 'olog-test'
    ): array {
        if ($workers === []) {
            throw new RuntimeException('A writer wave must not be empty.');
        }

        $project_path = rtrim($project->getBasePath(), '/\\');
        $wave_path = $project->getPath(
            'olog-wave-' . bin2hex(random_bytes(8))
        );

        if (!mkdir($wave_path, 0700)) {
            throw new RuntimeException('Could not create writer wave directory.');
        }

        $fixture = dirname(__DIR__) . '/Fixtures/Log/OLogWriter.php';
        $processes = [];
        $results = [];

        try {
            foreach ($workers as $worker => $count) {
                $command = [
                    PHP_BINARY,
                    '-d',
                    'display_errors=stderr',
                    '-d',
                    'log_errors=0',
                    $fixture,
                    $project_path,
                    $wave_path,
                    (string) $worker,
                    (string) $count,
                    (string) $payload_size,
                    $log_name,
                    (string) $max_file_size,
                    (string) $max_num_files
                ];

                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['file', $wave_path . '/stdout-' . $worker, 'w'],
                    2 => ['file', $wave_path . '/stderr-' . $worker, 'w']
                ];

                $process = proc_open(
                    $command,
                    $descriptors,
                    $pipes,
                    dirname(__DIR__, 2),
                    null,
                    ['bypass_shell' => true]
                );

                if (!is_resource($process)) {
                    throw new RuntimeException("Could not start writer {$worker}.");
                }

                $processes[$worker] = $process;
                fclose($pipes[0]);
            }

            $deadline = hrtime(true) + self::START_TIMEOUT_NS;

            do {
                $all_ready = true;

                foreach ($processes as $worker => $process) {
                    $status = proc_get_status($process);

                    if (!$status['running']) {
                        throw new RuntimeException(
                            "Writer {$worker} exited before the start gate: "
                            . $this->readOutput($wave_path . '/stderr-' . $worker)
                        );
                    }

                    $ready_path = $wave_path . '/ready-' . $worker;
                    clearstatcache(true, $ready_path);

                    if (!is_file($ready_path)) {
                        $all_ready = false;
                    }
                }

                if ($all_ready) {
                    break;
                }

                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Writer readiness timed out.');
                }

                usleep(5000);
            } while (true);

            if (file_put_contents($wave_path . '/start', 'start') !== 5) {
                throw new RuntimeException('Could not release the start gate.');
            }

            $deadline = hrtime(true) + self::WRITE_TIMEOUT_NS;

            while ($processes !== []) {
                foreach ($processes as $worker => $process) {
                    $status = proc_get_status($process);

                    if ($status['running']) {
                        continue;
                    }

                    $exit_code = $status['exitcode'];
                    $close_code = proc_close($process);
                    unset($processes[$worker]);

                    $stderr = $this->readOutput($wave_path . '/stderr-' . $worker);
                    $stdout = $this->readOutput($wave_path . '/stdout-' . $worker);

                    if (($exit_code === -1 ? $close_code : $exit_code) !== 0) {
                        throw new RuntimeException(
                            "Writer {$worker} failed (exit {$exit_code}): {$stderr}"
                        );
                    }

                    if ($stderr !== '') {
                        throw new RuntimeException(
                            "Writer {$worker} emitted diagnostics: {$stderr}"
                        );
                    }

                    $results[$worker] = $this->decodeResult(
                        $stdout,
                        $worker,
                        $workers[$worker]
                    );
                }

                if ($processes === []) {
                    break;
                }

                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Writer execution timed out.');
                }

                usleep(5000);
            }
        } finally {
            $this->stopProcesses($processes);
        }

        ksort($results);

        return $results;
    }

    /**
     * Read the complete contents of a writer output file.
     */
    private function readOutput(string $path): string {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException("Could not read writer output: {$path}");
        }

        return $content;
    }

    /**
     * Validate the writer protocol before returning its result.
     *
     * @return array{
     *     pid: int,
     *     worker: int,
     *     attempted: int,
     *     accepted: int,
     *     rejected: int,
     *     warnings: list<string>,
     *     exceptions: list<string>
     * }
     */
    private function decodeResult(string $output, int $worker, int $count): array {
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        if (
            !is_array($result) ||
            !is_int($result['pid'] ?? null) ||
            $result['pid'] <= 0 ||
            ($result['worker'] ?? null) !== $worker ||
            ($result['attempted'] ?? null) !== $count ||
            !is_int($result['accepted'] ?? null) ||
            !is_int($result['rejected'] ?? null) ||
            $result['accepted'] < 0 ||
            $result['rejected'] < 0 ||
            !$this->isStringList($result['warnings'] ?? null) ||
            !$this->isStringList($result['exceptions'] ?? null) ||
            $result['accepted'] + $result['rejected'] + count($result['exceptions']) !== $count
        ) {
            throw new RuntimeException("Invalid result from writer {$worker}.");
        }

        return $result;
    }

    /**
     * Check that a decoded diagnostic list contains only strings.
     */
    private function isStringList(mixed $value): bool {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stop and reap only child processes owned by the current wave.
     *
     * @param array<int, resource> $processes Running or exited children.
     */
    private function stopProcesses(array $processes): void {
        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
        }

        $deadline = hrtime(true) + self::STOP_TIMEOUT_NS;

        while ($processes !== [] && hrtime(true) < $deadline) {
            foreach ($processes as $worker => $process) {
                if (!proc_get_status($process)['running']) {
                    proc_close($process);
                    unset($processes[$worker]);
                }
            }

            if ($processes !== []) {
                usleep(10000);
            }
        }

        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
        }

        $deadline = hrtime(true) + self::STOP_TIMEOUT_NS;

        while ($processes !== [] && hrtime(true) < $deadline) {
            foreach ($processes as $worker => $process) {
                if (!proc_get_status($process)['running']) {
                    proc_close($process);
                    unset($processes[$worker]);
                }
            }

            if ($processes !== []) {
                usleep(10000);
            }
        }

        if ($processes !== []) {
            throw new RuntimeException('Could not stop all OLog test writers.');
        }
    }
}
