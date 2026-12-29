<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use LogicException;
use PDO;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractConnectionContainer;
use Osumi\OsumiFramework\Tests\Support\ORM\SqlContractPDO;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Exceptions\ODatabaseManagedRefreshException;
use Osumi\OsumiFramework\Exceptions\OInsertIdentityException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OModelDatabaseManagedRefreshTest extends TestCase {
	private TemporaryProject $project;
	private SqlContractPDO $pdo;
	private bool $had_core;
	private mixed $previous_core;
	private string $previous_timezone;

	protected function setUp(): void {
		parent::setUp();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;
		$this->previous_timezone = date_default_timezone_get();

		$this->project = new TemporaryProject();

		$config = new OConfig($this->project->getBasePath());

		$config->setOrmTimestampPrecision(0);
		$config->setOrmResultsCacheEnabled(true);

		$this->pdo = new SqlContractPDO();

		$GLOBALS['core'] = (object) [
			'config' => $config,
			'db_container' => new SqlContractConnectionContainer($this->pdo)
		];

		date_default_timezone_set('UTC');

		OModel::invalidateResultsCache();
	}

	protected function tearDown(): void {
		OModel::invalidateResultsCache();

		if ($this->had_core) {
			$GLOBALS['core'] = $this->previous_core;
		} else {
			unset($GLOBALS['core']);
		}

		date_default_timezone_set($this->previous_timezone);

		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Create a complete synthetic database row.
	 *
	 * @return array<string, string|int|null>
	 */
	private function row(): array {
		return [
			'id' => 7,
			'label' => 'original',
			'computed_amount' => '12.50',
			'computed_number' => '100',
			'managed_payload' => '{"value":1}',
			'processed_at' => '2026-01-01 10:00:00.123',
			'created_at' => '2026-01-01 10:00:00',
			'updated_at' => '2026-01-01 10:00:00'
		];
	}

	/**
	 * Create a refresh response containing managed columns only.
	 *
	 * @return array<string, string|null>
	 */
	private function managedRow(): array {
		return [
			'computed_amount' => '0025.5',
			'computed_number' => '18446744073709551615',
			'managed_payload' => ' { "value": 2.5000 } ',
			'processed_at' => '2026-01-02 12:34:56.789'
		];
	}

	public function testRefreshNormalizesAndSynchronizesManagedValues(): void {
		$model = DatabaseManagedRefreshModel::from($this->row());

		$model->label = 'pending change';
		$model->computed_amount = '999.99';

		$this->pdo->next_rows = [$this->managedRow()];

		$model->refreshDatabaseManagedFields();

		self::assertCount(1, $this->pdo->queries);

		self::assertSame(
			'SELECT `computed_amount`,`computed_number`,' .
				'`managed_payload`,`processed_at` ' .
				'FROM `database_managed_refresh_records` ' .
				'WHERE `id` = :id LIMIT 2',
			$this->pdo->lastSql()
		);

		self::assertSame([':id' => 7], $this->pdo->statements[0]->bound);

		self::assertSame(PDO::PARAM_INT, $this->pdo->statements[0]->bound_types[':id']);

		self::assertSame(7, $model->id);

		self::assertSame('pending change', $model->label);

		self::assertSame('2026-01-01 10:00:00', $model->created_at);

		self::assertSame('2026-01-01 10:00:00', $model->updated_at);

		self::assertSame('25.50', $model->computed_amount);

		self::assertSame('18446744073709551615', $model->computed_number);

		self::assertSame(' { "value": 2.5000 } ', $model->managed_payload);

		self::assertSame('2026-01-02 12:34:56.789', $model->processed_at);

		$original = $model->originalValuesForTest();

		self::assertSame('original', $original['label']);

		self::assertSame($model->computed_amount, $original['computed_amount']);

		self::assertSame($model->computed_number, $original['computed_number']);

		self::assertSame($model->managed_payload, $original['managed_payload']);

		self::assertSame($model->processed_at, $original['processed_at']);

		self::assertSame('2026-01-01 10:00:00', $original['updated_at']);
	}

	public function testRefreshSupportsNullableManagedValues(): void {
		$model = DatabaseManagedRefreshModel::from($this->row());

		$this->pdo->next_rows = [
			[
				'computed_amount' => '0.00',
				'computed_number' => null,
				'managed_payload' => null,
				'processed_at' => null
			]
		];

		$model->refreshDatabaseManagedFields();

		self::assertSame('0.00', $model->computed_amount);
		self::assertNull($model->computed_number);
		self::assertNull($model->managed_payload);
		self::assertNull($model->processed_at);

		$original = $model->originalValuesForTest();

		self::assertSame('0.00', $original['computed_amount']);
		self::assertNull($original['computed_number']);
		self::assertNull($original['managed_payload']);
		self::assertNull($original['processed_at']);
	}

	public function testRefreshBypassesAndInvalidatesResultsCache(): void {
		$this->pdo->next_rows = [$this->row()];

		$model = DatabaseManagedRefreshModel::findOne(['id' => 7]);

		self::assertInstanceOf(DatabaseManagedRefreshModel::class, $model);

		self::assertSame(
			'12.50',
			DatabaseManagedRefreshModel::findOne([
				'id' => 7
			])?->computed_amount
		);

		self::assertCount(1, $this->pdo->queries);

		$this->pdo->next_rows = [$this->managedRow()];

		$model->refreshDatabaseManagedFields();

		self::assertSame('25.50', $model->computed_amount);
		self::assertCount(2, $this->pdo->queries);

		$this->pdo->next_rows = [
			array_replace($this->row(), [
				'computed_amount' => '30.00'
			])
		];

		$reloaded = DatabaseManagedRefreshModel::findOne([
			'id' => 7
		]);

		self::assertInstanceOf(DatabaseManagedRefreshModel::class, $reloaded);

		self::assertSame('30.00', $reloaded->computed_amount);
		self::assertCount(3, $this->pdo->queries);

		self::assertSame(
			'30.00',
			DatabaseManagedRefreshModel::findOne([
				'id' => 7
			])?->computed_amount
		);

		self::assertCount(3, $this->pdo->queries);
	}

	/**
	 * Provide query and result failure scenarios.
	 *
	 * @return array<string, array{string}>
	 */
	public static function failureScenarios(): array {
		return [
			'prepare failure' => ['prepare'],
			'execute failure' => ['execute'],
			'missing row' => ['missing row'],
			'multiple rows' => ['multiple rows'],
			'missing column' => ['missing column'],
			'unexpected column' => ['unexpected column'],
			'invalid decimal' => ['invalid decimal'],
			'invalid unsigned integer' => ['invalid unsigned integer'],
			'invalid JSON' => ['invalid JSON'],
			'invalid datetime' => ['invalid datetime']
		];
	}

	#[DataProvider('failureScenarios')]
	public function testFailedRefreshPreservesModelState(string $scenario): void {
		$model = DatabaseManagedRefreshModel::from($this->row());

		$model->label = 'pending change';

		$previous_values = $model->toArray();
		$previous_original = $model->originalValuesForTest();

		$row = $this->managedRow();
		$rows = [$row];

		switch ($scenario) {
			case 'prepare':
				$this->pdo->next_prepare_result = false;
				break;

			case 'execute':
				$this->pdo->next_execute_result = false;
				break;

			case 'missing row':
				$rows = [];
				break;

			case 'multiple rows':
				$rows = [$row, $row];
				break;

			case 'missing column':
				unset($row['managed_payload']);
				$rows = [$row];
				break;

			case 'unexpected column':
				unset($row['managed_payload']);
				$row['unexpected'] = 'value';
				$rows = [$row];
				break;

			case 'invalid decimal':
				$row['computed_amount'] = '25.555';
				$rows = [$row];
				break;

			case 'invalid unsigned integer':
				$row['computed_number'] = '18446744073709551616';
				$rows = [$row];
				break;

			case 'invalid JSON':
				$row['managed_payload'] = '{"value":}';
				$rows = [$row];
				break;

			case 'invalid datetime':
				$row['processed_at'] = 'invalid';
				$rows = [$row];
				break;
		}

		$this->pdo->next_rows = $rows;

		try {
			$model->refreshDatabaseManagedFields();

			self::fail('An invalid refresh result was accepted.');
		} catch (ODatabaseManagedRefreshException $exception) {
			self::assertSame('Database-managed field refresh failed.', $exception->getMessage());

			self::assertFalse($exception->wasWriteExecuted());

			self::assertNotNull($exception->getPrevious());
		}

		self::assertCount(1, $this->pdo->queries);

		self::assertSame($previous_values, $model->toArray());

		self::assertSame($previous_original, $model->originalValuesForTest());
	}

	public function testFailedRefreshInvalidatesResultsCache(): void {
		$this->pdo->next_rows = [$this->row()];

		$model = DatabaseManagedRefreshModel::findOne(['id' => 7]);

		self::assertInstanceOf(DatabaseManagedRefreshModel::class, $model);

		$this->pdo->next_execute_result = false;

		try {
			$model->refreshDatabaseManagedFields();

			self::fail('A failed refresh was accepted.');
		} catch (ODatabaseManagedRefreshException $exception) {
			self::assertFalse($exception->wasWriteExecuted());
		}

		self::assertSame('12.50', $model->computed_amount);
		self::assertCount(2, $this->pdo->queries);

		$this->pdo->next_rows = [
			array_replace($this->row(), [
				'computed_amount' => '50.00'
			])
		];

		$reloaded = DatabaseManagedRefreshModel::findOne([
			'id' => 7
		]);

		self::assertSame('50.00', $reloaded?->computed_amount);

		self::assertCount(3, $this->pdo->queries);
	}

	/**
	 * Provide invalid model identity scenarios.
	 *
	 * @return array<string, array{string}>
	 */
	public static function identityScenarios(): array {
		return [
			'new model' => ['new'],
			'new model with identity' => ['new with identity'],
			'modified identity' => ['modified'],
			'null identity' => ['null'],
			'uninitialized identity' => ['unset']
		];
	}

	#[DataProvider('identityScenarios')]
	public function testInvalidIdentityDoesNotReachPdo(string $scenario): void {
		$model = match ($scenario) {
			'new' => DatabaseManagedRefreshModel::create(),
			'new with identity' => DatabaseManagedRefreshModel::create([
				'id' => 7
			]),
			default => DatabaseManagedRefreshModel::from($this->row())
		};

		switch ($scenario) {
			case 'modified':
				$model->id = 8;
				break;

			case 'null':
				$model->id = null;
				break;

			case 'unset':
				unset($model->id);
				break;
		}

		try {
			$model->refreshDatabaseManagedFields();

			self::fail('An invalid model identity was accepted.');
		} catch (LogicException $exception) {
			self::assertNotSame('', $exception->getMessage());
		}

		self::assertCount(0, $this->pdo->queries);
	}

	public function testUnavailableGeneratedIdentityPreventsRefresh(): void {
		$model = DatabaseManagedRefreshModel::create([
			'label' => 'new record'
		]);

		$this->pdo->last_insert_id_result = false;

		try {
			$model->save();

			self::fail('An unavailable generated identity was accepted.');
		} catch (OInsertIdentityException $exception) {
			self::assertNotSame('', $exception->getMessage());
		}

		self::assertCount(1, $this->pdo->queries);

		try {
			$model->refreshDatabaseManagedFields();

			self::fail('A model without a recovered identity was accepted.');
		} catch (LogicException $exception) {
			self::assertStringContainsString(
				'primary key could not be recovered',
				$exception->getMessage()
			);
		}

		self::assertCount(1, $this->pdo->queries);
	}

	public function testCompositePrimaryKeyRefresh(): void {
		$model = DatabaseManagedCompositeRefreshModel::from([
			'tenant_id' => '18446744073709551615',
			'record_code' => 'alpha',
			'computed_amount' => '12.50'
		]);

		$this->pdo->next_rows = [['computed_amount' => '30.00']];

		$model->refreshDatabaseManagedFields();

		self::assertSame(
			'SELECT `computed_amount` ' .
				'FROM `database_managed_composite_refresh_records` ' .
				'WHERE `tenant_id` = CAST(:tenant_id AS UNSIGNED) ' .
				'AND `record_code` = :record_code LIMIT 2',
			$this->pdo->lastSql()
		);

		self::assertSame(
			[
				':tenant_id' => '18446744073709551615',
				':record_code' => 'alpha'
			],
			$this->pdo->statements[0]->bound
		);

		self::assertSame(PDO::PARAM_STR, $this->pdo->statements[0]->bound_types[':tenant_id']);

		self::assertSame(PDO::PARAM_STR, $this->pdo->statements[0]->bound_types[':record_code']);

		self::assertSame('30.00', $model->computed_amount);

		self::assertCount(1, $this->pdo->queries);
	}

	public function testOrdinaryModelRefreshDoesNotReachPdo(): void {
		$model = ExampleModel::create();

		$model->refreshDatabaseManagedFields();

		self::assertCount(0, $this->pdo->queries);
	}

	public function testRefreshPreservesActiveTransaction(): void {
		$model = DatabaseManagedRefreshModel::from($this->row());

		self::assertTrue($this->pdo->beginTransaction());

		try {
			$this->pdo->next_rows = [$this->managedRow()];

			$model->refreshDatabaseManagedFields();

			self::assertSame('25.50', $model->computed_amount);

			self::assertTrue($this->pdo->inTransaction());

			self::assertCount(1, $this->pdo->queries);
		} finally {
			if ($this->pdo->inTransaction()) {
				$this->pdo->rollBack();
			}
		}

		self::assertFalse($this->pdo->inTransaction());
	}
}

/**
 * Model covering normalization and synchronization during refresh.
 */
final class DatabaseManagedRefreshModel extends OModel {
	#[OPK]
	public ?int $id = null;

	#[OField(type: OField::VARCHAR, max: 50, nullable: false)]
	public ?string $label = null;

	#[OField(
		type: OField::DECIMAL,
		nullable: false,
		precision: 12,
		scale: 2,
		generated: OField::VIRTUAL
	)]
	public ?string $computed_amount = null;

	#[OField(type: OField::BIGINT, unsigned: true, generated: OField::STORED)]
	public ?string $computed_number = null;

	#[OField(type: OField::JSON, database_managed: true)]
	public ?string $managed_payload = null;

	#[OField(type: OField::DATETIME, timestamp_precision: 3, database_managed: true)]
	public ?string $processed_at = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	protected static function getTableName(): string {
		return 'database_managed_refresh_records';
	}

	/**
	 * Expose the original value snapshot for contract assertions.
	 *
	 * @return array<string, mixed>
	 */
	public function originalValuesForTest(): array {
		return $this->original_values;
	}
}

/**
 * Model covering exact composite primary keys during refresh.
 */
final class DatabaseManagedCompositeRefreshModel extends OModel {
	#[OPK(type: OField::BIGINT, incr: false, unsigned: true)]
	public ?string $tenant_id = null;

	#[OPK(type: OField::VARCHAR, incr: false, max: 20)]
	public ?string $record_code = null;

	#[OField(type: OField::DECIMAL, precision: 12, scale: 2, generated: OField::STORED)]
	public ?string $computed_amount = null;

	#[OCreatedAt]
	public ?string $created_at = null;

	#[OUpdatedAt]
	public ?string $updated_at = null;

	protected static function getTableName(): string {
		return 'database_managed_composite_refresh_records';
	}
}
