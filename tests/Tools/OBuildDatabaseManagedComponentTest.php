<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Tools;

use JsonException;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use Osumi\OsumiFramework\Tools\OPipeFunctions;
use PHPUnit\Framework\TestCase;

final class OBuildDatabaseManagedComponentTest extends TestCase {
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

		$config->setLog('name', 'database-managed-component-test');

		$GLOBALS['core'] = (object) [
			'config' => $config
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
	 * Verify actual rendering of generated model and list components.
	 */
	public function testGeneratedComponentsPreserveManagedScalars(): void {
		$class_name = 'DatabaseManagedRenderRecord';
		$model_name_lower = strtolower($class_name);

		$document =
			' { "token": "{{ databasemanagedrenderrecord.id }}", ' .
			'"amount": 12.3400, ' .
			'"amount": 15, ' .
			'"path": "C:\\\\tmp", ' .
			'"unicode": "🚀" } ';

		$text = 'Text {{ databasemanagedrenderrecord.id }} "🚀" $1';

		$model = DatabaseManagedRenderRecord::from([
			'id' => 7,
			'calculated_quantity' => 42,
			'calculated_ratio' => 1.234375,
			'calculated_amount' => '12.34',
			'external_identifier' => '18446744073709551615',
			'calculated_flag' => false,
			'external_payload' => $document,
			'external_text' => $text,
			'processed_at' => '2026-12-28 15:30:45.123456',
			'processed_date' => '2026-12-28',
			'ordinary_text' => 'Hello world',
			'ordinary_ratio' => 1.234375,
			'ordinary_date' => '2026-12-28'
		]);

		$components = $this->project->getPath('src/Component/Model');

		$component_folder = $components . '/' . $class_name . '/';
		$list_folder = $components . '/' . $class_name . 'List/';

		$component_file = $class_name . 'Component.php';
		$component_template_file = $class_name . 'Template.php';

		$list_file = $class_name . 'ListComponent.php';
		$list_template_file = $class_name . 'ListTemplate.php';

		self::assertSame(
			'ok',
			OBuild::addModelComponent([
				'model_name' => $class_name,
				'model_name_lower' => $model_name_lower,
				'model_path_namespace' => $class_name,
				'model_class' => $model::class,
				'model' => $model->getModel(),
				'list_name' => $class_name . 'ListComponent',
				'list_folder' => $list_folder,
				'list_file' => $list_file,
				'list_template_file' => $list_template_file,
				'component_folder' => $component_folder,
				'component_file' => $component_file,
				'component_template_file' => $component_template_file
			])
		);

		$template = file_get_contents($component_folder . $component_template_file);

		self::assertIsString($template);

		foreach ($model->getModel()['database_managed_fields'] as $field) {
			self::assertStringContainsString(
				'{{ ' . $model_name_lower . '.' . $field . ' | scalar }}',
				$template
			);
		}

		self::assertStringContainsString(
			'{{ ' . $model_name_lower . '.ordinary_text | string }}',
			$template
		);

		self::assertStringContainsString(
			'{{ ' . $model_name_lower . '.ordinary_ratio | number }}',
			$template
		);

		self::assertStringContainsString(
			'{{ ' . $model_name_lower . '.ordinary_date | date }}',
			$template
		);

		require_once $component_folder . $component_file;
		require_once $list_folder . $list_file;

		$namespace = 'Osumi\\OsumiFramework\\App\\Component\\Model\\';

		$component_class = $namespace . $class_name . '\\' . $class_name . 'Component';

		$list_class = $namespace . $class_name . 'List\\' . $class_name . 'ListComponent';

		$component = new $component_class([
			$model_name_lower => $model
		]);

		$decoded = json_decode((string) $component, true, 512, JSON_THROW_ON_ERROR);

		$expected = [
			'id' => 7,
			'createdAt' => null,
			'updatedAt' => null,
			'calculatedQuantity' => 42,
			'calculatedRatio' => 1.234375,
			'calculatedAmount' => '12.3400',
			'externalIdentifier' => '18446744073709551615',
			'calculatedFlag' => false,
			'externalPayload' => $document,
			'externalText' => $text,
			'processedAt' => '2026-12-28 15:30:45.123456',
			'processedDate' => '2026-12-28',
			'ordinaryText' => 'Hello+world',
			'ordinaryRatio' => 1.23,
			'ordinaryDate' => '28/12/2026'
		];

		self::assertSame($expected, $decoded);

		// A partial model may not have received its managed values yet.
		$partial_model = DatabaseManagedRenderRecord::from([
			'id' => 8
		]);

		$partial_component = new $component_class([
			$model_name_lower => $partial_model
		]);

		$partial_decoded = json_decode((string) $partial_component, true, 512, JSON_THROW_ON_ERROR);

		self::assertSame(8, $partial_decoded['id']);

		foreach (array_keys($expected) as $key) {
			self::assertArrayHasKey($key, $partial_decoded);

			if ($key !== 'id') {
				self::assertNull($partial_decoded[$key]);
			}
		}

		// Distinguish the JSON document null from SQL NULL.
		$json_null_model = DatabaseManagedRenderRecord::from([
			'id' => 9,
			'external_payload' => 'null'
		]);

		$json_null_component = new $component_class([
			$model_name_lower => $json_null_model
		]);

		$json_null_decoded = json_decode((string) $json_null_component, true, 512, JSON_THROW_ON_ERROR);

		self::assertSame('null', $json_null_decoded['externalPayload']);

		// Generated list templates render comma-separated model components.
		$list_component = new $list_class([
			'list' => [$model, $partial_model, $json_null_model]
		]);

		$list_decoded = json_decode(
			'[' . (string) $list_component . ']',
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		self::assertSame([$expected, $partial_decoded, $json_null_decoded], $list_decoded);

		$empty_component = new $component_class();

		self::assertSame('null', trim((string) $empty_component));
	}

	/**
	 * Verify scalar encoding through a direct component property.
	 */
	public function testStandaloneScalarPipe(): void {
		$component_path = $this->project->getPath('ScalarPipeContractComponent.php');

		$template_path = $this->project->getPath('ScalarPipeContractTemplate.json');

		$source = <<<'PHP'
		<?php

		declare(strict_types=1);

		namespace Osumi\OsumiFramework\Tests\Tools;

		use Osumi\OsumiFramework\Core\OComponent;

		final class ScalarPipeContractComponent extends OComponent {
			public string | int | float | bool | null $value = null;
		}
		PHP;

		self::assertNotFalse(file_put_contents($component_path, $source, LOCK_EX));

		self::assertNotFalse(file_put_contents($template_path, '{{ value | scalar }}', LOCK_EX));

		require_once $component_path;

		$values = [
			null,
			42,
			-42,
			0,
			0.0,
			12.0,
			1.234375,
			true,
			false,
			'',
			'null',
			'false',
			'12.3400',
			'18446744073709551615',
			'{"number":12.3400}',
			'{{ value }}',
			'Text with "quotes", $1 and 🚀'
		];

		foreach ($values as $value) {
			$component = new ScalarPipeContractComponent([
				'value' => $value
			]);

			self::assertSame($value, json_decode((string) $component, true, 512, JSON_THROW_ON_ERROR));
		}
	}

	/**
	 * Reject values that cannot be represented as JSON.
	 */
	public function testNonFiniteScalarIsRejected(): void {
		$this->expectException(JsonException::class);

		OPipeFunctions::getScalarValue(INF);
	}
}

final class DatabaseManagedRenderRecord extends OModel {
	#[OPK]
	public ?int $id;

	#[OCreatedAt]
	public ?string $created_at;

	#[OUpdatedAt]
	public ?string $updated_at;

	#[OField(type: OField::INT, nullable: false, generated: OField::VIRTUAL)]
	public ?int $calculated_quantity;

	#[OField(type: OField::DOUBLE, generated: OField::STORED)]
	public ?float $calculated_ratio;

	#[OField(type: OField::DECIMAL, precision: 12, scale: 4, generated: OField::VIRTUAL)]
	public ?string $calculated_amount;

	#[OField(type: OField::BIGINT, unsigned: true, database_managed: true)]
	public ?string $external_identifier;

	#[OField(type: OField::BOOL, generated: OField::STORED)]
	public ?bool $calculated_flag;

	#[OField(type: OField::JSON, database_managed: true)]
	public ?string $external_payload;

	#[OField(type: OField::VARCHAR, max: 150, database_managed: true)]
	public ?string $external_text;

	#[OField(type: OField::DATETIME, timestamp_precision: 6, database_managed: true)]
	public ?string $processed_at;

	#[OField(type: OField::DATE, database_managed: true)]
	public ?string $processed_date;

	#[OField(type: OField::VARCHAR)]
	public ?string $ordinary_text;

	#[OField(type: OField::DOUBLE)]
	public ?float $ordinary_ratio;

	#[OField(type: OField::DATE)]
	public ?string $ordinary_date;
}
