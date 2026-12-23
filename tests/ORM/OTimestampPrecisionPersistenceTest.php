<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use DateTimeImmutable;
use DateTimeZone;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampPrecisionModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;

final class OTimestampPrecisionPersistenceTest extends TestCase {
	private TemporaryProject $project;
	private OConfig $config;
	private SqlContractPDO $pdo;
	private bool $had_core;
	private mixed $previous_core;
	private string $previous_timezone;

	/**
	 * Install an isolated configuration and SQL-spy connection.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->had_core = array_key_exists(
			'core',
			$GLOBALS
		);

		$this->previous_core = $GLOBALS['core'] ?? null;
		$this->previous_timezone = date_default_timezone_get();

		$this->project = new TemporaryProject();

		$this->config = new OConfig(
			$this->project->getBasePath()
		);

		$this->config->setOrmTimestampPrecision(3);

		$this->pdo = new SqlContractPDO();

		$GLOBALS['core'] = (object) [
			'config' => $this->config,
			'db_container' => new SqlContractConnectionContainer(
				$this->pdo
			)
		];

		date_default_timezone_set('UTC');
	}

	/**
	 * Restore the original framework context.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->had_core) {
			$GLOBALS['core'] = $this->previous_core;
		} else {
			unset($GLOBALS['core']);
		}

		date_default_timezone_set(
			$this->previous_timezone
		);

		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Create a model using a deterministic ORM timestamp.
	 *
	 * @param string $instant Fixed UTC timestamp.
	 *
	 * @return TimestampPrecisionModel New model.
	 */
	private function newModel(
		string $instant = '2026-12-23 23:59:59.999999'
	): TimestampPrecisionModel {
		$model = new TimestampPrecisionModel([
			'name' => 'Timestamp contract'
		]);

		$this->setModelInstant(
			$model,
			$instant
		);

		return $model;
	}

	/**
	 * Set the deterministic timestamp of a model.
	 *
	 * @param TimestampPrecisionModel $model Model to configure.
	 * @param string $instant Fixed UTC timestamp.
	 *
	 * @return void
	 */
	private function setModelInstant(
		TimestampPrecisionModel $model,
		string $instant
	): void {
		$model->setTimestampForTest(
			new DateTimeImmutable(
				$instant,
				new DateTimeZone('UTC')
			)
		);
	}

	/**
	 * Verify that INSERT generates both automatic timestamps
	 * using a single clock read.
	 *
	 * @return void
	 */
	public function testInsertUsesSingleInstantForAutomaticTimestamps(): void {
		$model = $this->newModel(
			'2026-12-23 10:34:12.347891'
		);

		$model->received_at = '2026-12-22 12:00:00.100';

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			1,
			$model->getClockReadsForTest()
		);

		self::assertSame(
			'2026-12-23 10:34:12.347',
			$model->created_at
		);

		self::assertSame(
			$model->created_at,
			$model->updated_at
		);

		self::assertSame(7, $model->id);

		$params = $this->pdo->statements[0]->bound;

		self::assertSame(
			$model->created_at,
			$params[':created_at']
		);

		self::assertSame(
			$model->updated_at,
			$params[':updated_at']
		);

		self::assertSame(
			'2026-12-22 12:00:00.100',
			$params[':received_at']
		);
	}

	/**
	 * Verify independent field precisions and dynamic temporal defaults.
	 *
	 * @return void
	 */
	public function testInsertUsesIndependentTimestampPrecisions(): void {
		$this->config->setOrmTimestampPrecision(6);

		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			'2026-12-23 23:59:59.999',
			$model->created_at
		);

		self::assertSame(
			'2026-12-23 23:59:59.999999',
			$model->updated_at
		);

		self::assertSame(
			'2026-12-23 23:59:59.999',
			$model->received_at
		);

		self::assertSame(
			2,
			$model->getClockReadsForTest()
		);

		$params = $this->pdo->statements[0]->bound;

		self::assertSame(
			$model->created_at,
			$params[':created_at']
		);

		self::assertSame(
			$model->updated_at,
			$params[':updated_at']
		);

		self::assertSame(
			$model->received_at,
			$params[':received_at']
		);

		self::assertSame(
			'999000',
			$model->get('received_at', 'u')
		);

		self::assertSame(
			'999999',
			$model->get('updated_at', 'u')
		);
	}

	/**
	 * Verify that UPDATE generates a new updated_at value
	 * while preserving creation and default timestamps.
	 *
	 * @return void
	 */
	public function testUpdatePreservesCreationTimestamp(): void {
		$this->config->setOrmTimestampPrecision(6);

		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		$this->setModelInstant(
			$model,
			'2026-12-24 00:00:00.001234'
		);

		$model->name = 'Updated name';

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			'2026-12-23 23:59:59.999',
			$model->created_at
		);

		self::assertSame(
			'2026-12-24 00:00:00.001234',
			$model->updated_at
		);

		self::assertSame(
			'2026-12-23 23:59:59.999',
			$model->received_at
		);

		self::assertCount(
			2,
			$this->pdo->queries
		);

		$params = $this->pdo->statements[1]->bound;

		self::assertArrayNotHasKey(
			':created_at',
			$params
		);

		self::assertArrayNotHasKey(
			':received_at',
			$params
		);

		self::assertSame(
			$model->updated_at,
			$params[':updated_at']
		);

		self::assertSame(
			'Updated name',
			$params[':name']
		);
	}

	/**
	 * Verify that an unchanged model does not read the clock
	 * or execute another SQL statement.
	 *
	 * @return void
	 */
	public function testUnchangedModelDoesNotGenerateTimestamp(): void {
		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		$updated_at = $model->updated_at;
		$clock_reads = $model->getClockReadsForTest();

		$this->setModelInstant(
			$model,
			'2026-12-24 12:00:00.123456'
		);

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			$updated_at,
			$model->updated_at
		);

		self::assertSame(
			$clock_reads,
			$model->getClockReadsForTest()
		);

		self::assertCount(
			1,
			$this->pdo->queries
		);
	}

	/**
	 * Verify that soft deletion respects explicit timestamp precision.
	 *
	 * @return void
	 */
	public function testSoftDeleteUsesExplicitPrecision(): void {
		$this->config->setOrmTimestampPrecision(6);

		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		$updated_at = $model->updated_at;

		$this->setModelInstant(
			$model,
			'2026-12-24 10:00:00.987654'
		);

		self::assertTrue(
			$model->delete()
		);

		self::assertSame(
			'2026-12-24 10:00:00',
			$model->deleted_at
		);

		self::assertSame(
			$updated_at,
			$model->updated_at
		);

		$params = $this->pdo->statements[1]->bound;

		self::assertSame(
			$model->deleted_at,
			$params[':deleted_at']
		);

		self::assertArrayNotHasKey(
			':updated_at',
			$params
		);
	}

	/**
	 * Verify that soft deletion inherits global timestamp precision
	 * when no explicit attribute precision is provided.
	 *
	 * @return void
	 */
	public function testSoftDeleteInheritsGlobalPrecision(): void {
		$model = ExampleModel::from([
			'id' => 7
		]);

		self::assertTrue(
			$model->delete()
		);

		self::assertIsString(
			$model->deleted_at
		);

		self::assertMatchesRegularExpression(
			'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/D',
			$model->deleted_at
		);

		self::assertSame(
			$model->deleted_at,
			$this->pdo->statements[0]->bound[':deleted_at']
		);
	}

	/**
	 * Verify that failed insertion does not publish generated
	 * automatic timestamps or a primary key.
	 *
	 * @return void
	 */
	public function testFailedInsertDoesNotPublishAutomaticTimestamps(): void {
		$model = $this->newModel();

		$this->pdo->next_execute_result = false;

		self::assertFalse(
			$model->save()
		);

		self::assertNull($model->id);
		self::assertNull($model->created_at);
		self::assertNull($model->updated_at);
	}

	/**
	 * Verify that a failed update preserves the previous timestamp
	 * and can be retried successfully.
	 *
	 * @return void
	 */
	public function testFailedUpdatePreservesPreviousTimestamp(): void {
		$this->config->setOrmTimestampPrecision(6);

		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		$updated_at = $model->updated_at;

		$this->setModelInstant(
			$model,
			'2026-12-24 12:00:00.123456'
		);

		$model->name = 'Retry update';

		$this->pdo->next_execute_result = false;

		self::assertFalse(
			$model->save()
		);

		self::assertSame(
			$updated_at,
			$model->updated_at
		);

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			'2026-12-24 12:00:00.123456',
			$model->updated_at
		);

		self::assertCount(
			3,
			$this->pdo->queries
		);
	}

	/**
	 * Verify that failed soft deletion does not publish deleted_at.
	 *
	 * @return void
	 */
	public function testFailedSoftDeleteDoesNotPublishTimestamp(): void {
		$model = $this->newModel();

		self::assertTrue(
			$model->save()
		);

		$this->pdo->next_execute_result = false;

		self::assertFalse(
			$model->delete()
		);

		self::assertNull(
			$model->deleted_at
		);
	}

	/**
	 * Verify compatibility with zero fractional digits returned
	 * by a DATETIME column with higher physical precision.
	 *
	 * @return void
	 */
	public function testLegacyZeroFractionCanBeReadAndSaved(): void {
		$this->config->setOrmTimestampPrecision(0);

		$model = ExampleModel::from([
			'id' => 7,
			'name' => 'Legacy model',
			'active' => true,
			'created_at' => '2026-12-23 10:34:12.000',
			'updated_at' => '2026-12-23 10:34:12.000'
		]);

		self::assertSame(
			'2026-12-23 10:34:12',
			$model->get('created_at', 'Y-m-d H:i:s')
		);

		$model->name = 'Updated legacy model';

		self::assertTrue(
			$model->save()
		);

		self::assertSame(
			'2026-12-23 10:34:12.000',
			$model->created_at
		);

		self::assertIsString(
			$model->updated_at
		);

		self::assertMatchesRegularExpression(
			'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
			$model->updated_at
		);

		self::assertArrayNotHasKey(
			':created_at',
			$this->pdo->statements[0]->bound
		);
	}

	/**
	 * Verify that non-representable fractional values
	 * are rejected before database access.
	 *
	 * @return void
	 */
	public function testPrecisionRejectsLossOfSignificantDigits(): void {
		$model = $this->newModel();

		$model->received_at =
			'2026-12-23 10:34:12.347891';

		$this->expectException(
			\Exception::class
		);

		$this->expectExceptionMessage(
			'fractional precision 3'
		);

		try {
			$model->save();
		} finally {
			self::assertCount(
				0,
				$this->pdo->queries
			);
		}
	}

	/**
	 * Verify that existing models without explicit precision
	 * support every global timestamp precision.
	 *
	 * @return void
	 */
	public function testGlobalPrecisionAppliesToExistingModels(): void {
		for ($precision = 0; $precision <= 6; $precision++) {
			$this->config->setOrmTimestampPrecision(
				$precision
			);

			$model = new ExampleModel();

			self::assertTrue(
				$model->save()
			);

			self::assertIsString(
				$model->created_at
			);

			self::assertSame(
				$model->created_at,
				$model->updated_at
			);

			$pattern = '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}';

			if ($precision > 0) {
				$pattern .= '\.\d{' . $precision . '}';
			}

			self::assertMatchesRegularExpression(
				'/' . $pattern . '$/D',
				$model->created_at
			);

			$params =
				$this->pdo->statements[$precision]->bound;

			self::assertSame(
				$model->created_at,
				$params[':created_at']
			);

			self::assertSame(
				$model->updated_at,
				$params[':updated_at']
			);
		}

		self::assertCount(
			7,
			$this->pdo->queries
		);
	}
}
