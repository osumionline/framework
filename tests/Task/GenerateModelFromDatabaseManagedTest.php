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

final class GenerateModelFromDatabaseManagedTest extends TestCase {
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
			['name' => 'id', 'decorator' => 'OPK'],
			['name' => 'created_at', 'decorator' => 'OCreatedAt'],
			['name' => 'updated_at', 'decorator' => 'OUpdatedAt']
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function managedFields(): array {
		return [
			[
				'name' => 'virtual_amount',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::DECIMAL',
				'precision' => 12,
				'scale' => 2,
				'nullable' => false,
				'default' => null,
				'generated' => 'OField::VIRTUAL'
			],
			[
				'name' => 'stored_number',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::BIGINT',
				'unsigned' => true,
				'database_managed' => false,
				'generated' => 'OField::STORED'
			],
			[
				'name' => 'external_payload',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::JSON',
				'database_managed' => true
			],
			[
				'name' => 'processed_at',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::DATETIME',
				'timestamp_precision' => 3,
				'database_managed' => true,
				'generated' => null
			],
			[
				'name' => 'external_parent_id',
				'decorator' => 'OField',
				'attribute_type' => 'int',
				'type' => 'OField::INT',
				'ref' => 'parent.id',
				'database_managed' => true
			],
			[
				'name' => 'ordinary',
				'decorator' => 'OField',
				'attribute_type' => 'string',
				'type' => 'OField::VARCHAR',
				'max' => 50,
				'default' => 'ordinary',
				'database_managed' => false,
				'generated' => null
			],
			[
				'name' => 'legacy_field',
				'decorator' => 'OField',
				'attribute_type' => 'int',
				'type' => 'OField::NUMBER',
				'default' => 0
			]
		];
	}

	/**
	 * @param list<array<string, mixed>> $models Model definitions.
	 */
	private function runGenerator(array $models): void {
		$content = json_encode(['model' => $models], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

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
	 * @return array<string, array{bool, string, string}>
	 */
	public static function generationModes(): array {
		return [
			'JSON task' => [
				false,
				'generated_database_managed_json_record',
				'GeneratedDatabaseManagedJsonRecord'
			],
			'direct builder' => [
				true,
				'generated_database_managed_direct_record',
				'GeneratedDatabaseManagedDirectRecord'
			]
		];
	}

	#[DataProvider('generationModes')]
	public function testGeneratedModelRoundTrip(
		bool $direct,
		string $table_name,
		string $class_name
	): void {
		$fields = [...$this->baseFields(), ...$this->managedFields()];

		$path = $this->project->getPath('src/Model/' . $class_name . '.php');

		if ($direct) {
			self::assertSame(
				'ok',
				OBuild::addModelClass([
					'table_name' => $class_name,
					'class_file' => $path,
					'fields' => $fields,
					'refs' => []
				])
			);
		} else {
			$this->runGenerator([
				[
					'name' => $table_name,
					'fields' => $fields,
					'refs' => []
				]
			]);
		}

		self::assertFileExists($path);

		$source = file_get_contents($path);

		self::assertIsString($source);

		self::assertStringContainsString('generated: OField::VIRTUAL', $source);

		self::assertStringContainsString('generated: OField::STORED', $source);

		self::assertStringContainsString('generated: null', $source);

		self::assertStringContainsString('database_managed: true', $source);

		self::assertStringContainsString('public ?string $virtual_amount;', $source);

		self::assertStringContainsString('public ?string $stored_number;', $source);

		self::assertStringNotContainsString('readonly', $source);

		require_once $path;

		$qualified_class = 'Osumi\\OsumiFramework\\App\\Model\\' . $class_name;

		$model = $qualified_class::create();

		self::assertInstanceOf(OModel::class, $model);

		$schema = $model->getModel();

		self::assertSame(
			['virtual_amount', 'stored_number', 'external_payload', 'processed_at', 'external_parent_id'],
			$schema['database_managed_fields']
		);

		$metadata = $schema['fields'];

		self::assertSame(OField::VIRTUAL, $metadata['virtual_amount']['generated']);

		self::assertTrue($metadata['virtual_amount']['database_managed']);

		self::assertFalse($metadata['virtual_amount']['nullable']);

		self::assertSame(12, $metadata['virtual_amount']['precision']);

		self::assertSame(2, $metadata['virtual_amount']['scale']);

		self::assertSame(OField::STORED, $metadata['stored_number']['generated']);

		self::assertTrue($metadata['stored_number']['database_managed']);

		self::assertTrue($metadata['stored_number']['unsigned']);

		self::assertSame(OField::JSON, $metadata['external_payload']['type']);

		self::assertNull($metadata['external_payload']['generated']);

		self::assertTrue($metadata['processed_at']['database_managed']);

		self::assertSame(3, $metadata['processed_at']['timestamp_precision']);

		self::assertSame('parent.id', $metadata['external_parent_id']['ref']);

		self::assertFalse($metadata['ordinary']['database_managed']);

		self::assertSame('ordinary', $metadata['ordinary']['default']);

		self::assertFalse($metadata['legacy_field']['database_managed']);

		self::assertSame(OField::NUMBER, $metadata['legacy_field']['type']);

		self::assertFalse($metadata['created_at']['database_managed']);

		self::assertFalse($metadata['updated_at']['database_managed']);

		self::assertNull($model->get('virtual_amount'));
		self::assertNull($model->get('stored_number'));
		self::assertNull($model->get('external_payload'));

		$document = ' { "amount": 12.5000 } ';

		$hydrated = $qualified_class::from([
			'id' => 7,
			'virtual_amount' => '12.5',
			'stored_number' => '18446744073709551615',
			'external_payload' => $document,
			'processed_at' => '2026-12-28 10:00:00.123',
			'external_parent_id' => 15
		]);

		$values = $hydrated->toArray();

		self::assertSame('12.50', $values['virtual_amount']);

		self::assertSame('18446744073709551615', $values['stored_number']);

		self::assertSame($document, $values['external_payload']);

		self::assertSame('2026-12-28 10:00:00.123', $values['processed_at']);

		self::assertSame(15, $values['external_parent_id']);

		$this->expectException(LogicException::class);

		$this->expectExceptionMessage(
			"Cannot generate SQL for database-managed field 'virtual_amount'"
		);

		$model->toSQL();
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function invalidDefinitionProvider(): array {
		$field = [
			'name' => 'invalid',
			'decorator' => 'OField',
			'attribute_type' => 'int',
			'type' => 'OField::INT'
		];

		return [
			'managed integer' => [[...$field, 'database_managed' => 1], 'must be boolean'],
			'managed string' => [[...$field, 'database_managed' => 'true'], 'must be boolean'],
			'managed null' => [[...$field, 'database_managed' => null], 'must be boolean'],
			'generated boolean' => [
				[...$field, 'generated' => true],
				'must be OField::VIRTUAL, OField::STORED or null'
			],
			'generated array' => [
				[...$field, 'generated' => ['OField::VIRTUAL']],
				'must be OField::VIRTUAL, OField::STORED or null'
			],
			'raw virtual mode' => [
				[...$field, 'generated' => 'VIRTUAL'],
				'must be OField::VIRTUAL, OField::STORED or null'
			],
			'persistent alias' => [
				[...$field, 'generated' => 'OField::PERSISTENT'],
				'must be OField::VIRTUAL, OField::STORED or null'
			],
			'arbitrary expression' => [
				[...$field, 'generated' => 'OField::VIRTUAL . "x"'],
				'must be OField::VIRTUAL, OField::STORED or null'
			],
			'generated default' => [
				[...$field, 'generated' => 'OField::STORED', 'default' => 0],
				'cannot define an ORM default'
			],
			'implied management default' => [
				[...$field, 'database_managed' => false, 'generated' => 'OField::VIRTUAL', 'default' => 1],
				'cannot define an ORM default'
			],
			'externally managed default' => [
				[...$field, 'database_managed' => true, 'default' => 0],
				'cannot define an ORM default'
			],
			'generated reference' => [
				[...$field, 'generated' => 'OField::VIRTUAL', 'ref' => 'parent.id'],
				'cannot define a foreign key reference'
			],
			'managed primary key' => [
				[...$field, 'decorator' => 'OPK', 'database_managed' => true],
				'requires the OField decorator'
			],
			'generated created timestamp' => [
				[
					'name' => 'invalid',
					'decorator' => 'OCreatedAt',
					'generated' => 'OField::VIRTUAL'
				],
				'requires the OField decorator'
			],
			'managed updated timestamp' => [
				[
					'name' => 'invalid',
					'decorator' => 'OUpdatedAt',
					'database_managed' => false
				],
				'requires the OField decorator'
			],
			'generated deleted timestamp' => [
				[
					'name' => 'invalid',
					'decorator' => 'ODeletedAt',
					'generated' => null
				],
				'requires the OField decorator'
			],
			'SQL generation expression' => [
				[...$field, 'generated' => 'OField::VIRTUAL', 'generation_expression' => 'quantity * 2'],
				'cannot define a generation expression'
			],
			'SQL generation expression without mode' => [
				[...$field, 'generation_expression' => 'quantity * 2'],
				'cannot define a generation expression'
			],
			'readonly property' => [
				[...$field, 'generated' => 'OField::STORED', 'readonly' => true],
				"unsupported property 'readonly'"
			],
			'managed JSON reference' => [
				[
					...$field,
					'attribute_type' => 'string',
					'type' => 'OField::JSON',
					'database_managed' => true,
					'ref' => 'parent.id'
				],
				'Foreign key field'
			]
		];
	}

	#[DataProvider('invalidDefinitionProvider')]
	public function testInvalidDefinitionsAreRejected(array $invalid_field, string $message): void {
		$base_fields = $this->baseFields();

		$invalid_fields = [...$base_fields, $invalid_field];

		try {
			$this->runGenerator([
				[
					'name' => 'valid_managed_model_first',
					'fields' => $base_fields,
					'refs' => []
				],
				[
					'name' => 'invalid_managed_model_second',
					'fields' => $invalid_fields,
					'refs' => []
				]
			]);

			self::fail('Invalid database-managed metadata was accepted.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString($message, $exception->getMessage());
		}

		self::assertFileDoesNotExist($this->project->getPath('src/Model/ValidManagedModelFirst.php'));

		self::assertFileDoesNotExist(
			$this->project->getPath('src/Model/InvalidManagedModelSecond.php')
		);

		$direct_path = $this->project->getPath('src/Model/InvalidDirectManagedModel.php');

		try {
			OBuild::addModelClass([
				'table_name' => 'InvalidDirectManagedModel',
				'class_file' => $direct_path,
				'fields' => $invalid_fields,
				'refs' => []
			]);

			self::fail('Invalid direct database-managed metadata was accepted.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString($message, $exception->getMessage());
		}

		self::assertFileDoesNotExist($direct_path);
	}
}
