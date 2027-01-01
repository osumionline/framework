<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use PDOException;
use Osumi\OsumiFramework\ORM\ODBContainer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ODBConnectionErrorTest extends TestCase {
	/**
	 * Provide recognized and unrecognized database errors.
	 *
	 * @return array<string, array{
	 *     string,
	 *     array<int, mixed>|null,
	 *     int|string,
	 *     bool
	 * }>
	 */
	public static function connectionErrors(): array {
		return [
			// Recognized MySQL client errors.
			'server gone away' => ['mysql', ['HY000', 2006], 0, true],
			'connection lost during query' => ['mysql', ['HY000', 2013], 0, true],
			'extended connection loss' => ['mysql', ['HY000', 2055], 0, true],
			'string native code' => ['mysql', ['HY000', '2006'], 0, true],
			'communication failure' => ['mysql', ['08S01', 2013], 0, true],

			// MariaDB connection termination.
			'connection killed' => ['mysql', ['70100', 1927], 0, true],
			'connection killed string code' => ['mysql', ['70100', '1927'], 0, true],

			// Explicit connection-related SQLSTATE values.
			'connection does not exist' => ['mysql', ['08003', null], 0, true],
			'connection failure' => ['pgsql', ['08006', null], 0, true],

			// SQLSTATE fallback.
			'fallback connection failure' => ['mysql', null, '08006', true],
			'fallback with native code' => ['mysql', [null, 2006], 'HY000', true],

			// Failed connection establishment.
			'connection refused' => ['mysql', ['HY000', 2002], 0, false],
			'unknown host' => ['mysql', ['HY000', 2005], 0, false],
			'client unable to connect' => ['mysql', ['08001', null], 0, false],
			'server rejected connection' => ['mysql', ['08004', null], 0, false],
			'authentication failure' => ['mysql', ['28000', 1045], 0, false],

			// SQL and application errors.
			'syntax error' => ['mysql', ['42000', 1064], 0, false],
			'duplicate key' => ['mysql', ['23000', 1062], 0, false],
			'foreign key violation' => ['mysql', ['23000', 1452], 0, false],
			'lock wait timeout' => ['mysql', ['HY000', 1205], 0, false],
			'deadlock' => ['mysql', ['40001', 1213], 0, false],
			'query interrupted' => ['mysql', ['70100', 1317], 0, false],
			'commands out of sync' => ['mysql', ['HY000', 2014], 0, false],

			// Ambiguous or insufficient information.
			'unknown command' => ['mysql', ['08S01', 1047], 0, false],
			'ambiguous server error' => ['mysql', ['HY000', 4031], 0, false],
			'unknown transaction resolution' => ['mysql', ['08007', null], 0, false],
			'generic connection exception' => ['mysql', ['08000', null], 0, false],
			'generic database error' => ['mysql', ['HY000', null], 0, false],
			'unspecified communication failure' => ['mysql', ['08S01', null], 0, false],
			'missing error information' => ['mysql', null, 0, false],
			'native code without SQLSTATE' => ['mysql', null, 2006, false],

			// Prevent accidental driver-specific matches.
			'foreign driver native code' => ['pgsql', ['HY000', 2006], 0, false],
			'sqlite native code' => ['sqlite', ['HY000', 2013], 0, false],
			'conflicting SQLSTATE' => ['mysql', ['23000', 2006], 0, false],

			// Prevent implicit scalar conversions.
			'floating point native code' => ['mysql', ['HY000', 2006.0], 0, false],
			'malformed native code' => ['mysql', ['HY000', '2006invalid'], 0, false],
			'boolean native code' => ['mysql', ['HY000', true], 0, false]
		];
	}

	/**
	 * Verify classification using structured PDO error information.
	 *
	 * @param string $driver PDO driver name.
	 * @param array<int, mixed>|null $error_info PDO error information.
	 * @param int|string $code Exception code.
	 * @param bool $expected Expected classification.
	 */
	#[DataProvider('connectionErrors')]
	public function testConnectionLossClassification(
		string $driver,
		?array $error_info,
		int|string $code,
		bool $expected
	): void {
		$failure = new class ($code) extends PDOException {
			public function __construct(int|string $code) {
				parent::__construct('Simulated database error.');
				$this->code = $code;
			}
		};

		$failure->errorInfo = $error_info;

		self::assertSame($expected, ODBContainer::isConnectionLost($driver, $failure));

		self::assertSame($error_info, $failure->errorInfo);
		self::assertSame($code, $failure->getCode());
	}

	/**
	 * Verify that exception messages are never used
	 * as evidence of connection loss.
	 */
	public function testErrorMessageAloneDoesNotIdentifyConnectionLoss(): void {
		$failure = new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');

		self::assertFalse(ODBContainer::isConnectionLost('mysql', $failure));
	}
}
