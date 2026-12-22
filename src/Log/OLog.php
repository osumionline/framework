<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Log;

use Osumi\OsumiFramework\Tools\OTools;

/**
 * OLog - Class to log information to a debug log file
 */
class OLog {
	private string | null $class_name = null;
	private string | null $log_dir = null;
	private string $log_file_name = 'osumi';
	private string $log_file_ext  = 'log';
	private string $log_path      = '';
	private int $max_file_size    = 50;
	private int $max_num_files    = 3;
	private string $log_level     = 'ALL';
	private array $levels         = ['ALL', 'DEBUG', 'INFO', 'ERROR'];

	/**
	 * Start up the object by getting the logging configuration from the global config
	 *
	 * @param string | null $class_name Name of the class where the logger is used
	 */
	function __construct(string | null $class_name = null) {
		global $core;
		OTools::checkOfw('logs');
		$this->log_dir = $core->config->getDir('ofw_logs');
		$this->log_file_name = $core->config->getLog('name');
		$this->log_path = $this->log_dir . $this->log_file_name . '.' . $this->log_file_ext;
		$this->max_file_size = $core->config->getLog('max_file_size');
		$this->max_num_files = $core->config->getLog('max_num_files');
		$log_level = $core->config->getLog('level');

		$this->log_level = (is_string($log_level) &&
			in_array(
				$log_level,
				$this->levels,
				true
			)
		)
			? $log_level
			: 'ALL';

		if (!is_null($class_name)) {
			$this->class_name = $class_name;
		}
	}

	/**
	 * Log a debug message when the configured level allows it.
	 *
	 * @param string $str Message to log.
	 *
	 * @return bool Whether the message was written successfully.
	 */
	public function debug(string $str): bool {
		if (!in_array(
			$this->log_level,
			[
				'ALL',
				'DEBUG'
			],
			true
		)) {
			return false;
		}

		$caller = debug_backtrace(
			DEBUG_BACKTRACE_IGNORE_ARGS,
			1
		)[0] ?? [];

		return $this->putLog(
			'DEBUG',
			$str,
			$caller
		);
	}

	/**
	 * Log an informational message when the configured level allows it.
	 *
	 * @param string $str Message to log.
	 *
	 * @return bool Whether the message was written successfully.
	 */
	public function info(string $str): bool {
		if (!in_array(
			$this->log_level,
			[
				'ALL',
				'DEBUG',
				'INFO'
			],
			true
		)) {
			return false;
		}

		$caller = debug_backtrace(
			DEBUG_BACKTRACE_IGNORE_ARGS,
			1
		)[0] ?? [];

		return $this->putLog(
			'INFO',
			$str,
			$caller
		);
	}

	/**
	 * Log an error message.
	 *
	 * @param string $str Message to log.
	 *
	 * @return bool Whether the message was written successfully.
	 */
	public function error(string $str): bool {
		$caller = debug_backtrace(
			DEBUG_BACKTRACE_IGNORE_ARGS,
			1
		)[0] ?? [];

		return $this->putLog(
			'ERROR',
			$str,
			$caller
		);
	}

	/**
	 * Write a log entry to the configured log file.
	 *
	 * The log file is rotated or truncated when the configured maximum size is
	 * exceeded.
	 *
	 * @param string $level Log importance level (DEBUG, INFO or ERROR).
	 * @param string $str Message to log.
	 * @param array<string, mixed> $caller Information about the caller.
	 *
	 * @return bool Whether the log entry was written successfully.
	 */
	private function putLog(
		string $level,
		string $str,
		array $caller
	): bool {
		$data = '['
			. date('Y-m-d H:i:s')
			. '] - ['
			. $level . '] - ';
		if ($this->class_name !== null) {
			$data .= '['
				. $this->class_name
				. '] - ';
		}

		$data .= '[' . basename((string)($caller['file'] ?? 'unknown'))
			. ' - '
			. (string) ($caller['line'] ?? 0)
			. '] - ';

		$data .= $str . "\n";

		/*
		 * The lock file is independent of the active log and its histories.
		 * Never delete, rename or truncate it: all writers must continue to
		 * synchronize on the same file across rotations.
		 */
		$lock_handle = fopen(
			$this->log_path . '.lock',
			'c+b'
		);

		if ($lock_handle === false) {
			return false;
		}

		try {
			if (!flock(
				$lock_handle,
				LOCK_EX
			)) {
				return false;
			}

			/*
			 * Another process may have changed the active log or its
			 * histories while this writer was waiting for the lock.
			 */
			clearstatcache();

			return $this->writeLocked($data);
		} finally {
			// Closing the stream releases its lock, including on exceptions.
			fclose($lock_handle);
		}
	}

	/**
	 * Write a formatted log entry while holding the stable exclusive lock.
	 *
	 * All existence and size checks, history changes and writes must run
	 * within the same critical section.
	 *
	 * @param string $data Complete formatted log entry.
	 *
	 * @return bool Whether the log entry was written successfully.
	 */
	private function writeLocked(string $data): bool {
		$data_file_size = strlen($data);
		$max_size = $this->max_file_size * 1024 * 1024;

		$log_exists = is_file(
			$this->log_path
		);
		if (!$log_exists) {
			return $this->writeCompleteFile(
				$data,
				LOCK_EX
			);
		}

		$log_file_size = filesize(
			$this->log_path
		);
		if ($log_file_size === false) {
			return false;
		}

		if (($log_file_size + $data_file_size) <= $max_size) {
			return $this->writeCompleteFile(
				$data,
				FILE_APPEND | LOCK_EX
			);
		}

		if ($this->max_num_files <= 1) {
			/*
			 * A single log entry may itself be larger than the configured maximum
			 * size. Preserve the complete entry rather than truncating it.
			 */
			if ($data_file_size >= $max_size) {
				return $this->writeCompleteFile(
					$data,
					LOCK_EX
				);
			}

			$old_log = file_get_contents(
				$this->log_path
			);
			if ($old_log === false) {
				return false;
			}

			$available_size = $max_size - $data_file_size;
			if (strlen($old_log) > $available_size) {
				$old_log = substr(
					$old_log,
					-$available_size
				);
			}

			return $this->writeCompleteFile(
				$old_log . $data,
				LOCK_EX
			);
		}

		$last_log = $this->log_dir
			. $this->log_file_name
			. '_'
			. $this->max_num_files
			. '.'
			. $this->log_file_ext;
		if (
			is_file($last_log) &&
			!unlink($last_log)
		) {
			return false;
		}

		for (
			$i = $this->max_num_files - 1;
			$i > 0;
			$i--
		) {
			$from = $this->log_dir
				. $this->log_file_name
				. '_'
				. $i
				. '.'
				. $this->log_file_ext;

			$to = $this->log_dir
				. $this->log_file_name
				. '_'
				. ($i + 1)
				. '.'
				. $this->log_file_ext;
			if (
				is_file($from) &&
				!rename(
					$from,
					$to
				)
			) {
				return false;
			}
		}

		$first_log = $this->log_dir
			. $this->log_file_name
			. '_1.'
			. $this->log_file_ext;

		if (!rename(
			$this->log_path,
			$first_log
		)) {
			return false;
		}

		return $this->writeCompleteFile(
			$data,
			LOCK_EX
		);
	}

	/**
	 * Write the requested bytes while holding the stable exclusive lock.
	 * A short write is a failure even when PHP reports a numeric byte count.
	 * This check does not roll back bytes already written to the file.
	 *
	 * @param string $data Complete byte sequence to write.
	 * @param int $flags Native file_put_contents() flags.
	 * @return bool Whether all requested bytes were written.
	 */
	private function writeCompleteFile(string $data, int $flags): bool {
		return file_put_contents(
			$this->log_path,
			$data,
			$flags
		) === strlen($data);
	}
}
