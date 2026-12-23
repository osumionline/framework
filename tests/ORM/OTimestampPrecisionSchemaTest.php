<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\ORM;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\CurrentTimestampDefaultModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\TimestampPrecisionModel;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;

final class OTimestampPrecisionSchemaTest extends TestCase {
	private TemporaryProject $project;
	private OConfig $config;
	private bool $had_core;
	private mixed $previous_core;

	/**
	 * Install an isolated framework configuration.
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

		$this->project = new TemporaryProject();

		$this->config = new OConfig(
			$this->project->getBasePath()
		);

		$GLOBALS['core'] = (object) [
			'config' => $this->config
		];
	}

	/**
	 * Restore the original framework core and remove the temporary project.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->had_core) {
			$GLOBALS['core'] = $this->previous_core;
		} else {
			unset($GLOBALS['core']);
		}

		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Verify that legacy timestamp fields default to second precision.
	 *
	 * @return void
	 */
	public function testLegacyTimestampMetadataDefaultsToSeconds(): void {
		$model = new ExampleModel();
		$schema = $model->getModel();

		foreach (
			['created_at', 'updated_at', 'deleted_at']
			as $field_name
		) {
			self::assertSame(
				0,
				$schema['fields'][$field_name]['timestamp_precision']
			);
		}
	}

	/**
	 * Verify that explicit timestamp precisions override the configuration.
	 *
	 * @return void
	 */
	public function testMetadataResolvesEffectivePrecisions(): void {
		$this->config->setOrmTimestampPrecision(4);

		$model = new TimestampPrecisionModel();
		$schema = $model->getModel();

		$expected = [
			'id' => null,
			'name' => null,
			'processed_at' => 6,
			'legacy_at' => 0,
			'received_at' => 3,
			'event_date' => null,
			'amount' => null,
			'created_at' => 3,
			'updated_at' => 4,
			'deleted_at' => 0
		];

		foreach ($expected as $field_name => $precision) {
			self::assertSame(
				$precision,
				$schema['fields'][$field_name]['timestamp_precision'],
				"Unexpected precision for field '{$field_name}'."
			);
		}

		self::assertSame(
			12,
			$schema['fields']['amount']['precision']
		);

		self::assertSame(
			4,
			$schema['fields']['amount']['scale']
		);
	}

	/**
	 * Verify that all automatic timestamps inherit the configured precision.
	 *
	 * @return void
	 */
	public function testGlobalPrecisionAppliesToAutomaticTimestamps(): void {
		$this->config->setOrmTimestampPrecision(5);

		$model = new ExampleModel();
		$schema = $model->getModel();

		foreach (
			['created_at', 'updated_at', 'deleted_at']
			as $field_name
		) {
			self::assertSame(
				5,
				$schema['fields'][$field_name]['timestamp_precision']
			);
		}
	}

	/**
	 * Verify that configuration changes do not pollute cached model metadata.
	 *
	 * @return void
	 */
	public function testConfigurationChangesPreserveCachedMetadata(): void {
		$this->config->setOrmTimestampPrecision(3);

		$model = new TimestampPrecisionModel();
		$first_schema = $model->getModel();

		self::assertSame(
			3,
			$first_schema['fields']['updated_at']['timestamp_precision']
		);

		self::assertStringContainsString(
			'`updated_at` DATETIME(3),',
			$model->toSQL()
		);

		$this->config->setOrmTimestampPrecision(6);

		self::assertStringContainsString(
			'`updated_at` DATETIME(6),',
			$model->toSQL()
		);

		$second_schema = $model->getModel();

		self::assertSame(
			6,
			$second_schema['fields']['updated_at']['timestamp_precision']
		);

		self::assertSame(
			3,
			$second_schema['fields']['created_at']['timestamp_precision']
		);

		self::assertSame(
			0,
			$second_schema['fields']['deleted_at']['timestamp_precision']
		);

		$replacement_config = new OConfig(
			$this->project->getBasePath()
		);

		$replacement_config->setOrmTimestampPrecision(1);

		$GLOBALS['core'] = (object) [
			'config' => $replacement_config
		];

		$third_schema = $model->getModel();

		self::assertSame(
			1,
			$third_schema['fields']['updated_at']['timestamp_precision']
		);

		$another_model = new TimestampPrecisionModel();

		self::assertSame(
			1,
			$another_model->getModel()['fields']['updated_at']['timestamp_precision']
		);

		self::assertStringContainsString(
			'`updated_at` DATETIME(1),',
			$another_model->toSQL()
		);

		self::assertSame(
			3,
			$first_schema['fields']['updated_at']['timestamp_precision']
		);
	}

	/**
	 * Verify that models remain usable without a global framework core.
	 *
	 * @return void
	 */
	public function testMissingCoreUsesDefaultPrecision(): void {
		unset($GLOBALS['core']);

		$model = new TimestampPrecisionModel();
		$schema = $model->getModel();

		self::assertSame(
			0,
			$schema['fields']['updated_at']['timestamp_precision']
		);

		self::assertSame(
			3,
			$schema['fields']['created_at']['timestamp_precision']
		);

		self::assertStringContainsString(
			'`updated_at` DATETIME,',
			$model->toSQL()
		);

		self::assertArrayNotHasKey(
			'core',
			$GLOBALS
		);
	}

	/**
	 * Verify that models remain usable before configuration is loaded.
	 *
	 * @return void
	 */
	public function testUninitializedCoreUsesDefaultPrecision(): void {
		$GLOBALS['core'] = (object) [
			'config' => null
		];

		$model = new ExampleModel();
		$schema = $model->getModel();

		self::assertSame(
			0,
			$schema['fields']['created_at']['timestamp_precision']
		);

		self::assertStringContainsString(
			'`created_at` DATETIME,',
			$model->toSQL()
		);
	}

	/**
	 * Verify that SQL generation supports every timestamp precision.
	 *
	 * @return void
	 */
	public function testSqlSupportsEveryTimestampPrecision(): void {
		$model = new ExampleModel();

		for ($precision = 0; $precision <= 6; $precision++) {
			$this->config->setOrmTimestampPrecision($precision);

			$sql = $model->toSQL();

			$sql_type = $precision === 0
				? 'DATETIME'
				: "DATETIME({$precision})";

			foreach (
				['created_at', 'updated_at', 'deleted_at']
				as $field_name
			) {
				self::assertStringContainsString(
					"`{$field_name}` {$sql_type},",
					$sql
				);
			}
		}
	}

	/**
	 * Verify SQL generation for explicit and inherited field precisions.
	 *
	 * @return void
	 */
	public function testSqlRespectsExplicitFieldPrecisions(): void {
		$this->config->setOrmTimestampPrecision(4);

		$model = new TimestampPrecisionModel();
		$sql = $model->toSQL();

		$expected_definitions = [
			'`processed_at` DATETIME(6),',
			'`legacy_at` DATETIME,',
			'`received_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),',
			'`event_date` DATE,',
			'`amount` DECIMAL(12,4),',
			'`created_at` DATETIME(3) COMMENT ',
			'`updated_at` DATETIME(4),',
			'`deleted_at` DATETIME,'
		];

		foreach ($expected_definitions as $definition) {
			self::assertStringContainsString(
				$definition,
				$sql
			);
		}

		self::assertStringNotContainsString(
			"DEFAULT 'CURRENT_TIMESTAMP(3)'",
			$sql
		);

		self::assertStringNotContainsString(
			'DATETIME(0)',
			$sql
		);
	}

	/**
	 * Verify that ordinary CURRENT_TIMESTAMP defaults do not inherit
	 * the global automatic timestamp precision.
	 *
	 * @return void
	 */
	public function testLegacyCurrentTimestampDefaultRemainsUnchanged(): void {
		$this->config->setOrmTimestampPrecision(6);

		$model = new CurrentTimestampDefaultModel();
		$sql = $model->toSQL();

		self::assertStringContainsString(
			'`joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,',
			$sql
		);

		self::assertStringContainsString(
			'`created_at` DATETIME(6),',
			$sql
		);

		self::assertStringContainsString(
			'`updated_at` DATETIME(6),',
			$sql
		);

		self::assertStringNotContainsString(
			'CURRENT_TIMESTAMP(0)',
			$sql
		);
	}
}