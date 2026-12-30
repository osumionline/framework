<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Task;

use InvalidArgumentException;
use LogicException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OTranslate;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Task\GenerateModelFromTask;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenerateModelFromCollationTest extends TestCase {
	private TemporaryProject $project;
	private bool $had_core;
	private mixed $previous_core;

	protected function setUp(): void {
		parent::setUp();

		$this->project = new TemporaryProject();

		$this->had_core = array_key_exists('core', $GLOBALS);
		$this->previous_core = $GLOBALS['core'] ?? null;

		$config = new OConfig($this->project->getBasePath());

		$config->setDir('ofw_template', dirname(__DIR__, 2) . '/src/Assets/template/');

		$model_path = $config->getDir('app_model');

		if (!mkdir($model_path, 0755, true) && !is_dir($model_path)) {
			throw new \RuntimeException('Could not create temporary model directory.');
		}

		$translate = new OTranslate();

		$translate->setTranslation('TASK_GENERATE_MODEL_FROM_OK', 'Generated %s in %s');

		$GLOBALS['core'] = (object) [
			'config' => $config,
			'translate' => $translate
		];
	}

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
	 * @return list<array<string, mixed>>
	 */
	private function baseFields(): array {
		return [
			[
				'name' => 'tenant_id',
				'decorator' => 'OPK',
				'type' => 'OField::CHAR',
				'incr' => false,
				'max' => 8,
				'collation' => 'utf8mb4_unicode_ci'
			],
			[
				'name' => 'code',
				'decorator' => 'OPK',
				'type' => 'OField::VARCHAR',
				'incr' => false,
				'max' => 16
			],
			[
				'name' => 'label',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'max' => 64,
				'collation' => 'utf8mb4_general_ci'
			],
			[
				'name' => 'notes',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::LONGTEXT',
				'collation' => null
			],
			[
				'name' => 'legacy_text',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::TEXT',
				'max' => 50,
				'collation' => 'utf8mb4_unicode_ci'
			],
			[
				'name' => 'payload',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::JSON',
				'collation' => null
			],
			[
				'name' => 'amount',
				'decorator' => 'OField',
				'attribute_type' => 'int',
				'type' => 'OField::INT',
				'collation' => null
			],
			[
				'name' => 'created_at',
				'decorator' => 'OCreatedAt'
			],
			[
				'name' => 'updated_at',
				'decorator' => 'OUpdatedAt'
			]
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function definition(string $class_name): array {
		return [
			'name' => $class_name,
			'table' => [
				'collation' => 'utf8mb4_bin'
			],
			'fields' => $this->baseFields()
		];
	}

	private function modelPath(string $class_name): string {
		return $this->project->getPath('src/Model/' . $class_name . '.php');
	}

	/**
	 * @param list<array<string, mixed>> $models Model definitions.
	 */
	private function runGenerator(array $models): void {
		$content = json_encode(
			['model' => $models],
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);

		$path = $this->project->getPath('model.json');

		self::assertNotFalse(file_put_contents($path, $content, LOCK_EX));

		$buffer_level = ob_get_level();

		self::assertTrue(ob_start());

		try {
			$task = new GenerateModelFromTask();

			$task->run([
				'file' => 'model.json'
			]);
		} finally {
			while (ob_get_level() > $buffer_level) {
				ob_end_clean();
			}
		}
	}

	/**
	 * @param array<string, mixed> $definition Model definition.
	 */
	private function generate(bool $direct, array $definition): void {
		if (!$direct) {
			$this->runGenerator([$definition]);

			return;
		}

		self::assertSame(
			'ok',
			OBuild::addModelClass([
				'table_name' => $definition['name'],
				'table' => $definition['table'],
				'class_file' => $this->modelPath($definition['name']),
				'fields' => $definition['fields'],
				'refs' => []
			])
		);
	}

	private function loadModel(string $class_name): OModel {
		$path = $this->modelPath($class_name);

		self::assertFileExists($path);

		require_once $path;

		$qualified_class = 'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

		$model = $qualified_class::create();

		self::assertInstanceOf(OModel::class, $model);

		return $model;
	}

	/**
	 * @return array<string, array{bool, string}>
	 */
	public static function generationModes(): array {
		return [
			'JSON generator' => [false, 'Json'],
			'direct builder' => [true, 'Direct']
		];
	}

	#[DataProvider('generationModes')]
	public function testCollationMetadataRoundTrip(bool $direct, string $suffix): void {
		$class_name = 'GeneratedCollation' . $suffix . 'Record';

		$this->generate($direct, $this->definition($class_name));

		$source = file_get_contents($this->modelPath($class_name));

		self::assertIsString($source);

		self::assertStringContainsString('use Osumi\\OsumiFramework\\ORM\\OTable;', $source);

		self::assertStringContainsString("collation: 'utf8mb4_bin'", $source);

		$model = $this->loadModel($class_name);

		$schema = $model->getModel();

		self::assertSame('utf8mb4_bin', $schema['table_collation']);

		self::assertSame(['tenant_id', 'code'], $schema['primary_key']);

		$fields = $schema['fields'];

		self::assertSame('utf8mb4_unicode_ci', $fields['tenant_id']['collation']);

		self::assertNull($fields['code']['collation']);

		self::assertSame(OField::VARCHAR, $fields['label']['type']);

		self::assertSame('utf8mb4_general_ci', $fields['label']['collation']);

		self::assertNull($fields['notes']['collation']);

		self::assertSame('utf8mb4_unicode_ci', $fields['legacy_text']['collation']);

		self::assertNull($fields['payload']['collation']);

		self::assertNull($fields['amount']['collation']);

		$sql = $model->toSQL();

		self::assertStringContainsString(
			'`tenant_id` CHAR(8) COLLATE utf8mb4_unicode_ci NOT NULL',
			$sql
		);

		self::assertStringContainsString('`code` VARCHAR(16) COLLATE utf8mb4_bin NOT NULL', $sql);

		self::assertStringContainsString('`label` VARCHAR(64) COLLATE utf8mb4_general_ci', $sql);

		self::assertStringContainsString('`notes` LONGTEXT COLLATE utf8mb4_bin', $sql);

		self::assertStringContainsString('`legacy_text` VARCHAR(50) COLLATE utf8mb4_unicode_ci', $sql);

		self::assertStringNotContainsString('`payload` JSON COLLATE', $sql);

		self::assertStringNotContainsString('`amount` INT COLLATE', $sql);

		self::assertStringEndsWith('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;', $sql);
	}

	#[DataProvider('generationModes')]
	public function testNullTableCollationUsesHistoricalDefault(bool $direct, string $suffix): void {
		$class_name = 'GeneratedNullCollation' . $suffix . 'Record';

		$definition = $this->definition($class_name);

		$definition['table']['collation'] = null;

		$this->generate($direct, $definition);

		$source = file_get_contents($this->modelPath($class_name));

		self::assertIsString($source);

		self::assertStringNotContainsString('OTable', $source);

		$model = $this->loadModel($class_name);

		self::assertNull($model->getModel()['table_collation']);

		self::assertStringContainsString(
			'`code` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL',
			$model->toSQL()
		);

		self::assertStringEndsWith(
			'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;',
			$model->toSQL()
		);
	}

	#[DataProvider('generationModes')]
	public function testDatabaseManagedCollationMetadata(bool $direct, string $suffix): void {
		$class_name = 'GeneratedManagedCollation' . $suffix . 'Record';

		$definition = $this->definition($class_name);

		$definition['fields'][] = [
			'name' => 'generated_code',
			'decorator' => 'OField',
			'attribute_type' => 'string',
			'type' => 'OField::VARCHAR',
			'max' => 32,
			'generated' => 'OField::VIRTUAL',
			'collation' => 'utf8mb4_general_ci'
		];

		$definition['fields'][] = [
			'name' => 'managed_label',
			'decorator' => 'OField',
			'attribute_type' => 'string',
			'type' => 'OField::LONGTEXT',
			'database_managed' => true,
			'collation' => 'utf8mb4_unicode_ci'
		];

		$this->generate($direct, $definition);

		$model = $this->loadModel($class_name);

		$schema = $model->getModel();

		self::assertSame(['generated_code', 'managed_label'], $schema['database_managed_fields']);

		self::assertTrue($schema['fields']['generated_code']['database_managed']);

		self::assertSame(OField::VIRTUAL, $schema['fields']['generated_code']['generated']);

		self::assertSame('utf8mb4_general_ci', $schema['fields']['generated_code']['collation']);

		self::assertTrue($schema['fields']['managed_label']['database_managed']);

		self::assertSame('utf8mb4_unicode_ci', $schema['fields']['managed_label']['collation']);

		$this->expectException(LogicException::class);

		$model->toSQL();
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidDefinitions(): array {
		$text_field = [
			'name' => 'invalid_value',
			'decorator' => 'OField',
			'attribute_type' => 'string',
			'type' => 'OField::VARCHAR'
		];

		return [
			'invalid table collation type' => [
				['table' => ['collation' => 42]],
				"property 'collation' must be a string or null"
			],
			'empty table collation' => [['table' => ['collation' => '']], 'Invalid utf8mb4 collation'],
			'invalid table charset' => [
				['table' => ['collation' => 'latin1_swedish_ci']],
				'Invalid utf8mb4 collation'
			],
			'invalid field collation type' => [
				[
					'field' => [...$text_field, 'collation' => true]
				],
				"property 'collation' must be a string or null"
			],
			'unsafe collation' => [
				[
					'field' => [...$text_field, 'collation' => 'utf8mb4_bin;']
				],
				'Invalid utf8mb4 collation'
			],
			'JSON collation' => [
				[
					'field' => [...$text_field, 'type' => 'OField::JSON', 'collation' => 'utf8mb4_bin']
				],
				'requires a supported textual ORM type'
			],
			'inferred numeric field' => [
				[
					'field' => [
						'name' => 'invalid_value',
						'decorator' => 'OField',
						'attribute_type' => 'int',
						'collation' => 'utf8mb4_bin'
					]
				],
				'requires a supported textual ORM type'
			],
			'numeric primary key' => [
				[
					'field' => [
						'name' => 'invalid_key',
						'decorator' => 'OPK',
						'collation' => 'utf8mb4_bin'
					]
				],
				'requires a supported textual ORM type'
			],
			'automatic timestamp' => [
				[
					'field' => [
						'name' => 'deleted_at',
						'decorator' => 'ODeletedAt',
						'collation' => 'utf8mb4_bin'
					]
				],
				'requires the OField or OPK decorator'
			],
			'automatic timestamp with null collation' => [
				[
					'field' => [
						'name' => 'deleted_at',
						'decorator' => 'ODeletedAt',
						'collation' => null
					]
				],
				'requires the OField or OPK decorator'
			]
		];
	}

	/**
	 * @param array<string, mixed> $changes Invalid metadata.
	 *
	 * @return array<string, mixed>
	 */
	private function invalidDefinition(array $changes): array {
		$definition = $this->definition('InvalidGeneratedCollationRecord');

		if (array_key_exists('table', $changes)) {
			$definition['table'] = $changes['table'];
		}

		if (array_key_exists('field', $changes)) {
			$definition['fields'][] = $changes['field'];
		}

		return $definition;
	}

	/**
	 * @param array<string, mixed> $changes Invalid metadata.
	 */
	#[DataProvider('invalidDefinitions')]
	public function testInvalidJsonPreventsPartialGeneration(array $changes, string $message): void {
		$this->expectException(InvalidArgumentException::class);

		$this->expectExceptionMessage($message);

		try {
			$this->runGenerator([
				$this->definition('ValidCollationPreflightRecord'),
				$this->invalidDefinition($changes)
			]);
		} finally {
			self::assertFileDoesNotExist($this->modelPath('ValidCollationPreflightRecord'));

			self::assertFileDoesNotExist($this->modelPath('InvalidGeneratedCollationRecord'));
		}
	}

	/**
	 * @param array<string, mixed> $changes Invalid metadata.
	 */
	#[DataProvider('invalidDefinitions')]
	public function testDirectBuilderRejectsInvalidCollation(array $changes, string $message): void {
		$this->expectException(InvalidArgumentException::class);

		$this->expectExceptionMessage($message);

		try {
			$this->generate(true, $this->invalidDefinition($changes));
		} finally {
			self::assertFileDoesNotExist($this->modelPath('InvalidGeneratedCollationRecord'));
		}
	}
}
