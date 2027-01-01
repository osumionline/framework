<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use Osumi\OsumiFramework\Tools\OTools;
use Osumi\OsumiFramework\ORM\OField;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OFloatType;
use Osumi\OsumiFramework\ORM\OTextType;
use Osumi\OsumiFramework\ORM\OJsonType;
use Osumi\OsumiFramework\ORM\OSqlCollation;
use Osumi\OsumiFramework\ORM\OSqlIndex;
use Osumi\OsumiFramework\ORM\OSqlForeignKey;

/**
 * OBuild - Utility class with tools to build framework components
 */
class OBuild {
	/**
	 * Discover and instantiate application ORM models in deterministic order.
	 *
	 * Only real PHP files within the configured model directory are considered.
	 * The class namespace is inferred from its relative directory. Non-model
	 * classes and abstract models are not returned.
	 *
	 * @return list<OModel> Concrete models ordered by their fully qualified name.
	 * @throws RuntimeException If a model file is unreadable, does not declare
	 *                          the expected class, or resolves outside its file.
	 */
	public static function getModelList(): array {
		global $core;

		$model_directory = rtrim($core->config->getDir('app_model'), '/\\');

		if (!is_dir($model_directory)) {
			return [];
		}

		if (!is_readable($model_directory)) {
			throw new RuntimeException("Model directory '{$model_directory}' is not readable.");
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($model_directory, FilesystemIterator::SKIP_DOTS)
		);

		/** @var array<class-string<OModel>, class-string<OModel>> $classes */
		$classes = [];

		foreach ($iterator as $file) {
			if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== 'php') {
				continue;
			}

			$path = $file->getPathname();

			$relative_path = substr($path, strlen($model_directory) + 1, -4);

			$segments = explode('/', str_replace('\\', '/', $relative_path));

			foreach ($segments as $segment) {
				if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment) !== 1) {
					continue 2;
				}
			}

			if (!is_readable($path)) {
				throw new RuntimeException("Model file '{$path}' is not readable.");
			}

			$class = 'Osumi\\OsumiFramework\\App\\Model\\' . implode('\\', $segments);

			if (!class_exists($class)) {
				throw new RuntimeException(
					"Model file '{$path}' does not declare expected class '{$class}'."
				);
			}

			$reflection = new ReflectionClass($class);
			$declared_file = $reflection->getFileName();

			if ($declared_file === false || realpath($declared_file) !== realpath($path)) {
				throw new RuntimeException(
					"Model class '{$class}' is not declared in expected file '{$path}'."
				);
			}

			if (!$reflection->isSubclassOf(OModel::class) || $reflection->isAbstract()) {
				continue;
			}

			$classes[$class] = $class;
		}

		ksort($classes, SORT_STRING);

		$models = [];

		foreach ($classes as $class) {
			$models[] = new $class();
		}

		return $models;
	}

	/**
	 * Resolve a model by short name, relative model path, or fully qualified name.
	 *
	 * @param string $reference Model class reference.
	 * @return OModel|null Matching model, or null when none exists.
	 * @throws \InvalidArgumentException If the reference is invalid or ambiguous.
	 */
	public static function resolveModel(string $reference): ?OModel {
		$prefix = 'Osumi\\OsumiFramework\\App\\Model\\';
		$normalized = ltrim(str_replace('/', '\\', trim($reference)), '\\');

		if (str_starts_with($normalized, $prefix)) {
			$normalized = substr($normalized, strlen($prefix));
		}

		$segments = explode('\\', $normalized);

		foreach ($segments as $segment) {
			if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $segment) !== 1) {
				throw new \InvalidArgumentException("Invalid model reference '{$reference}'.");
			}
		}

		$qualified = count($segments) > 1;
		$matches = [];

		foreach (self::getModelList() as $model) {
			$relative = substr($model::class, strlen($prefix));

			$parts = explode('\\', $relative);
			$short = end($parts);

			if (($qualified && $relative === $normalized) || (!$qualified && $short === $normalized)) {
				$matches[] = $model;
			}
		}

		if (count($matches) > 1) {
			$choices = array_map(
				static fn(OModel $model): string => str_replace(
					'\\',
					'/',
					substr($model::class, strlen($prefix))
				),
				$matches
			);

			sort($choices, SORT_STRING);

			throw new \InvalidArgumentException(
				"Ambiguous model reference '{$reference}'. Use one of: " . implode(', ', $choices) . '.'
			);
		}

		return $matches[0] ?? null;
	}

	/**
	 * Generates a SQL file to build the database based on models defined by the user
	 *
	 * @return string SQL string to build all the tables in the database (also written to ofw/export/model.sql)
	 * @throws \RuntimeException If the generated SQL file cannot be written.
	 */
	public static function generateModel(): string {
		global $core;
		$sql =
			"/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n\n";
		$models = self::getModelList();

		foreach ($models as $model) {
			if (method_exists($model, 'toSQL')) {
				$sql .= $model->toSQL() . "\n\n";
			}
		}

		$sql .= "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n";

		OTools::checkOfw('export');
		$sql_file = $core->config->getDir('ofw_export') . 'model.sql';
		if (file_put_contents($sql_file, $sql, LOCK_EX) === false) {
			throw new \RuntimeException("Could not write generated model SQL file '{$sql_file}'.");
		}

		return $sql;
	}

	/**
	 * Updates or creates a route file.
	 *
	 * @param string $file_path Path of the route file.
	 *
	 * @param string $new_route New route to be added.
	 *
	 * @param string $new_use_statement New "use" statement for the action.
	 *
	 * @return void
	 */
	public static function updateRoutesFile(
		string $file_path,
		string $new_route,
		string $new_use_statement
	): void {
		global $core;

		// Read the current file contents
		if (file_exists($file_path)) {
			$contents = file_get_contents($file_path);
		} else {
			$template_path = $core->config->getDir('ofw_template') . 'add/urlsTemplate.tpl';
			$contents = file_get_contents($template_path);
		}

		// Split the file into lines
		$lines = explode("\n", $contents);

		// Find the last 'use' statement
		$last_use_index = -1;
		$use_statement_exists = false;
		foreach ($lines as $index => $line) {
			if (strpos($line, 'use ') === 0) {
				$last_use_index = $index;
				// Check if the use statement already exists
				if (trim($line) === trim($new_use_statement)) {
					$use_statement_exists = true;
				}
			}
		}

		// Add the new 'use' statement after the last existing one
		if (!$use_statement_exists && $last_use_index !== -1) {
			array_splice($lines, $last_use_index + 1, 0, $new_use_statement);
		}

		// Find the last line with content (ignoring empty lines at the end)
		$last_content_line = count($lines) - 1;
		while ($last_content_line >= 0 && trim($lines[$last_content_line]) === '') {
			$last_content_line--;
		}

		// Add the new route
		if ($last_content_line >= 0) {
			// Add a blank line if the last line isn't already blank
			if (trim($lines[$last_content_line]) !== '') {
				$last_content_line++;
				$lines[$last_content_line] = '';
			}
			$last_content_line++;
			$lines[$last_content_line] = $new_route;
		}

		// Combine lines back into a single string
		$new_contents = implode("\n", $lines) . "\n";

		// Write the updated contents back to the file
		file_put_contents($file_path, $new_contents);
	}

	/**
	 * Creates a new empty action with the given name, URL and type
	 *
	 * @param array $values New actions configuration options
	 *
	 * @return string Status of the operation
	 */
	public static function addAction(array $values): string {
		global $core;

		if (file_exists($values['action_file'])) {
			return 'action-exists';
		}
		if (file_exists($values['action_folder'])) {
			return 'action-exists';
		}
		if (file_exists($values['action_template'])) {
			return 'template-exists';
		}

		// Create action's folder
		mkdir($values['action_folder'], 0755, true);

		// New action's content
		$str_template = OTools::getMessage('TASK_ADD_ACTION_TEMPLATE', [$values['action_name']]);
		$template_path = $core->config->getDir('ofw_template') . 'add/actionTemplate.tpl';
		$folders = str_ireplace('/', '\\', $values['folders']);
		$str_action = OTools::getTemplate($template_path, '', [
			'folders' => $folders,
			'action' => $values['action_name'],
			'str_template' => $str_template
		]);

		file_put_contents($values['action_file'], $str_action);
		file_put_contents($values['action_template'], $str_template);

		// Update URLs file
		$urls_path = $core->config->getDir('app_routes') . 'Web.php';

		$route = var_export($values['action_url'], true);

		$new_url = 'ORoute::get(' . $route . ', ' . $values['action_name'] . 'Component::class);';
		$use_url =
			'use Osumi\OsumiFramework\App\\' . $folders . '\\' . $values['action_name'] . 'Component;';

		self::updateRoutesFile($urls_path, $new_url, $use_url);

		return 'ok';
	}

	/**
	 * Creates a new empty service with the given name
	 *
	 * @param string $name Name of the new service
	 *
	 * @return array Status of the operation (status and service name)
	 */
	public static function addService(string $name): array {
		global $core;

		// If services folder does not exist I create it before doing anything else
		if (!is_dir($core->config->getDir('app_service'))) {
			mkdir($core->config->getDir('app_service'), 0755, true);
		}

		$service_file = $core->config->getDir('app_service') . ucfirst($name) . 'Service.php';

		if (file_exists($service_file)) {
			return ['status' => 'exists', 'name' => $name];
		}

		$template_path = $core->config->getDir('ofw_template') . 'add/serviceTemplate.tpl';
		$str_service = OTools::getTemplate($template_path, '', [
			'uc_name' => ucfirst($name)
		]);

		file_put_contents($service_file, $str_service);

		return ['status' => 'ok', 'name' => $name];
	}

	/**
	 * Creates a new empty task with the given name
	 *
	 * @param string $name Name of the new task
	 *
	 * @return array Status of the operation (status and task name)
	 */
	public static function addTask(string $name): array {
		global $core;

		// If tasks folder does not exist I create it before doing anything else
		$tasks_path = $core->config->getDir('app_task');
		if (!is_dir($tasks_path)) {
			mkdir($tasks_path, 0755, true);
		}

		$task_file = $tasks_path . ucfirst($name) . 'Task.php';
		$ofw_task_file = $core->config->getDir('ofw_task') . ucfirst($name) . 'Task.php';

		if (file_exists($task_file)) {
			return ['status' => 'exists', 'name' => $name];
		}
		if (file_exists($ofw_task_file)) {
			return ['status' => 'ofw-exists', 'name' => $name];
		}

		$task_description = var_export(
			$name . ': ' . OTools::getMessage('TASK_ADD_TASK_MESSAGE', [$name]),
			true
		);

		$template_path = $core->config->getDir('ofw_template') . 'add/taskTemplate.tpl';
		$str_task = OTools::getTemplate($template_path, '', [
			'uc_name' => ucfirst($name),
			'task_description' => $task_description
		]);
		file_put_contents($task_file, $str_task);

		return ['status' => 'ok', 'name' => $name];
	}

	/**
	 * Creates a model component file and a component for lists of such model
	 *
	 * @param array $values Information about the files that have to be created
	 *
	 * @return string Status of the operation
	 */
	public static function addModelComponent(array $values): string {
		global $core;

		if (file_exists($values['list_folder'])) {
			return 'list-folder-exists';
		}
		if (file_exists($values['list_folder'] . $values['list_file'])) {
			return 'list-file-exists';
		}
		if (file_exists($values['list_folder'] . $values['list_template_file'])) {
			return 'list-file-exists';
		}
		if (file_exists($values['component_folder'])) {
			return 'component-folder-exists';
		}
		if (file_exists($values['component_folder'] . $values['component_file'])) {
			return 'component-file-exists';
		}
		if (file_exists($values['component_folder'] . $values['component_template_file'])) {
			return 'component-file-exists';
		}
		if (!mkdir($values['list_folder'], 0755, true)) {
			return 'list-folder-cant-create';
		}
		if (!mkdir($values['component_folder'], 0755, true)) {
			return 'component-folder-cant-create';
		}

		$text_fields = [
			OField::CHAR,
			OField::VARCHAR,
			OField::TEXT,
			OField::TINYTEXT,
			OField::MEDIUMTEXT,
			OField::LONGTEXT
		];
		$number_fields = [
			OField::TINYINT,
			OField::SMALLINT,
			OField::MEDIUMINT,
			OField::INT,
			OField::NUMBER,
			OField::BIGINT,
			OField::FLOAT,
			OField::DOUBLE
		];
		$date_fields = [OField::DATE, OField::DATETIME];
		$cont = 0;

		$component_name = $values['model_name'] . 'Component';

		$template_path = $core->config->getDir('ofw_template') . 'add/modelListComponentTemplate.tpl';
		$list_component_content = OTools::getTemplate($template_path, '', [
			'model_name' => $values['model_name'],
			'list_name' => $values['list_name'],
			'model_path_namespace' => $values['model_path_namespace']
		]);

		$template_path = $core->config->getDir('ofw_template') . 'add/modelListTemplate.tpl';
		$list_template_content = OTools::getTemplate($template_path, '', [
			'model_name' => $values['model_name'],
			'model_name_lower' => $values['model_name_lower'],
			'component_name' => $component_name,
			'model_path_namespace' => $values['model_path_namespace']
		]);

		if (
			file_put_contents($values['list_folder'] . $values['list_file'], $list_component_content) ===
			false
		) {
			return 'list-file-cant-create';
		}
		if (
			file_put_contents(
				$values['list_folder'] . $values['list_template_file'],
				$list_template_content
			) === false
		) {
			return 'list-file-cant-create';
		}

		$template_path = $core->config->getDir('ofw_template') . 'add/modelComponentTemplate.tpl';
		$component_content = OTools::getTemplate($template_path, '', [
			'component_name' => $component_name,
			'model_name' => $values['model_name'],
			'model_name_lower' => $values['model_name_lower'],
			'model_path_namespace' => $values['model_path_namespace'],
			'model_class' => $values['model_class']
		]);

		$str_fields = '';
		foreach ($values['model']['fields'] as $field_name => $field) {
			$cont++;
			$str_fields .= "	\"" . OTools::underscoresToCamelCase($field_name) . "\": ";

			if ($field['database_managed'] ?? false) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | scalar }}';
			} elseif (
				$field['type'] === OField::DECIMAL ||
				$field['type'] === OField::JSON ||
				($field['type'] === OField::BIGINT && ($field['unsigned'] ?? false)) ||
				(OTextType::isCharacterType($field['type']) && ($field['primary'] ?? false))
			) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | plain }}';
			} elseif (array_key_exists('primary', $field) && $field['primary'] === true) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' }}';
			} elseif ($field['type'] === OField::BOOL) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | bool }}';
			} elseif (in_array($field['type'], $date_fields)) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | date }}';
			} elseif (in_array($field['type'], $text_fields)) {
				$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | string }}';
			} elseif (in_array($field['type'], $number_fields)) {
				if ($field['nullable']) {
					$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' | number }}';
				} else {
					$str_fields .= '{{ ' . $values['model_name_lower'] . '.' . $field_name . ' }}';
				}
			}

			if ($cont < count($values['model']['fields'])) {
				$str_fields .= ',';
			}

			$str_fields .= "\n";
		}

		$template_path = $core->config->getDir('ofw_template') . 'add/modelTemplate.tpl';
		$template_content = OTools::getTemplate($template_path, '', [
			'model_name' => $values['model_name'],
			'model_name_lower' => $values['model_name_lower'],
			'str_fields' => $str_fields
		]);

		if (
			file_put_contents(
				$values['component_folder'] . $values['component_file'],
				$component_content
			) === false
		) {
			return 'component-file-cant-create';
		}
		if (
			file_put_contents(
				$values['component_folder'] . $values['component_template_file'],
				$template_content
			) === false
		) {
			return 'component-file-cant-create';
		}

		return 'ok';
	}

	/**
	 * Creates a empty component file
	 *
	 * @param array $values Information about the files that have to be created
	 *
	 * @return string Status of the operation
	 */
	public static function addComponent(array $values): string {
		global $core;

		// If components folder does not exist I create it before doing anything else
		if (!is_dir($core->config->getDir('app_component'))) {
			mkdir($core->config->getDir('app_component'), 0755, true);
		}

		// Check if component already exists
		if (file_exists($values['component_file'])) {
			return 'exists';
		}

		// Create component's folder recursively
		mkdir($values['path'], 0755, true);

		$template_path = $core->config->getDir('ofw_template') . 'add/componentTemplate.tpl';
		$str_component = OTools::getTemplate($template_path, '', [
			'name' => $values['component_name'],
			'path' => str_ireplace('/', '\\', $values['folders'])
		]);
		file_put_contents($values['component_file'], $str_component);

		file_put_contents(
			$values['template_file'],
			OTools::getMessage('TASK_ADD_COMPONENT_TEMPLATE', [$values['component_name']])
		);

		return 'ok';
	}

	/**
	 * Create an empty middleware class.
	 *
	 * @param array{
	 *     middleware_name: string,
	 *     middleware_file: string
	 * } $values Middleware generation values.
	 *
	 * @return string Generation status.
	 *
	 * @throws \RuntimeException If the middleware directory or file cannot be
	 *                           created.
	 */
	public static function addMiddleware(array $values): string {
		global $core;

		$middleware_path = $core->config->getDir('app_middleware');

		if (!is_dir($middleware_path) && !mkdir($middleware_path, 0755, true)) {
			throw new \RuntimeException("Could not create middleware directory '{$middleware_path}'.");
		}

		if (is_file($values['middleware_file'])) {
			return 'exists';
		}

		$template_path = $core->config->getDir('ofw_template') . 'add/middlewareTemplate.tpl';

		$content = OTools::getTemplate($template_path, '', [
			'name' => $values['middleware_name']
		]);

		if (file_put_contents($values['middleware_file'], $content, LOCK_EX) === false) {
			throw new \RuntimeException(
				"Could not create middleware file '{$values['middleware_file']}'."
			);
		}

		return 'ok';
	}

	/**
	 * Validate a canonical textual field definition before model generation.
	 *
	 * Legacy TEXT is deliberately excluded from this contract.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return void
	 * @throws \InvalidArgumentException If the definition is invalid.
	 */
	public static function validateTextFieldDefinition(array $field): void {
		$field_type = $field['type'] ?? null;

		if (
			$field_type === null &&
			$field['decorator'] === 'OField' &&
			($field['attribute_type'] ?? null) === 'string'
		) {
			$field_type = 'OField::VARCHAR';
		}

		$type = match ($field_type) {
			'OField::CHAR' => OField::CHAR,
			'OField::VARCHAR' => OField::VARCHAR,
			'OField::TINYTEXT' => OField::TINYTEXT,
			'OField::MEDIUMTEXT' => OField::MEDIUMTEXT,
			'OField::LONGTEXT' => OField::LONGTEXT,
			default => null
		};

		if ($type === null) {
			return;
		}

		$field_name = $field['name'];

		$is_primary = $field['decorator'] === 'OPK';

		$is_byte_limited = OTextType::isByteLimitedType($type);

		if ($is_primary && $is_byte_limited) {
			throw new \InvalidArgumentException(
				"Primary key field '{$field_name}' cannot use OField::{$type}."
			);
		}

		if ($is_primary && ($field['incr'] ?? true)) {
			throw new \InvalidArgumentException(
				"Auto-increment primary key '{$field_name}' " . 'must use an integer ORM field type.'
			);
		}

		if ($is_byte_limited && ($field['ref'] ?? '') !== '') {
			throw new \InvalidArgumentException(
				"Foreign key field '{$field_name}' cannot use OField::{$type}."
			);
		}

		if ($field['unsigned'] ?? false) {
			throw new \InvalidArgumentException(
				"ORM field '{$field_name}' of type '{$type}' " . 'does not support UNSIGNED.'
			);
		}

		if (!$is_primary && !array_key_exists('attribute_type', $field)) {
			throw new \InvalidArgumentException("Field '{$field_name}' must define an attribute type.");
		}

		if (array_key_exists('attribute_type', $field) && $field['attribute_type'] !== 'string') {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' type '{$field_type}' is incompatible with PHP attribute type."
			);
		}

		$max = array_key_exists('max', $field) ? $field['max'] : 50;

		if (!is_int($max) || $max <= 0) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'max' must be a positive integer."
			);
		}

		if ($type === OField::CHAR && $max > OTextType::CHAR_MAX_LENGTH) {
			throw new \InvalidArgumentException(
				"CHAR field '{$field_name}' cannot define a maximum length greater than " .
					OTextType::CHAR_MAX_LENGTH .
					'.'
			);
		}

		if (!isset($field['default'])) {
			return;
		}

		$default = $field['default'];

		if ($default === OField::CURRENT_TIMESTAMP) {
			throw new \InvalidArgumentException(
				"CURRENT_TIMESTAMP default can only be used with DATETIME field '{$field_name}'."
			);
		}

		if (!is_string($default)) {
			throw new \InvalidArgumentException(
				"{$type} field '{$field_name}' default value must be a string."
			);
		}

		try {
			if ($is_byte_limited) {
				OTextType::normalizeByteLimitedValue($field_name, $type, $default);
			} else {
				OTextType::normalizeCharacterValue($field_name, $type, $default, $max);
			}
		} catch (\UnexpectedValueException $exception) {
			throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
		}
	}

	/**
	 * Validate a JSON field definition before model generation.
	 *
	 * JSON defaults must contain their original encoded documents.
	 * No implicit PHP-to-JSON conversion is performed.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the definition is invalid.
	 */
	public static function validateJsonFieldDefinition(array $field): void {
		if (($field['type'] ?? null) !== 'OField::JSON') {
			return;
		}

		$field_name = $field['name'] ?? null;

		if (!is_string($field_name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field_name) !== 1) {
			throw new \InvalidArgumentException('Every JSON field must contain a valid "name".');
		}

		if (($field['decorator'] ?? null) === 'OPK') {
			throw new \InvalidArgumentException(
				"Primary key field '{$field_name}' cannot use OField::JSON."
			);
		}

		if (($field['decorator'] ?? null) !== 'OField') {
			throw new \InvalidArgumentException(
				"JSON field '{$field_name}' must use the OField decorator."
			);
		}

		if (!array_key_exists('attribute_type', $field)) {
			throw new \InvalidArgumentException("Field '{$field_name}' must define an attribute type.");
		}

		if ($field['attribute_type'] !== 'string') {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' type 'OField::JSON' " . 'is incompatible with PHP attribute type.'
			);
		}

		if (array_key_exists('ref', $field) && $field['ref'] !== '') {
			throw new \InvalidArgumentException(
				"Foreign key field '{$field_name}' cannot use OField::JSON."
			);
		}

		if (array_key_exists('unsigned', $field) && $field['unsigned'] !== false) {
			throw new \InvalidArgumentException(
				"ORM field '{$field_name}' of type 'JSON' " . 'does not support UNSIGNED.'
			);
		}

		if (array_key_exists('precision', $field) || array_key_exists('scale', $field)) {
			throw new \InvalidArgumentException(
				'Precision and scale can only be defined for ' . "OField::DECIMAL field '{$field_name}'."
			);
		}

		if (array_key_exists('timestamp_precision', $field)) {
			throw new \InvalidArgumentException(
				'Timestamp precision can only be defined for DATETIME ' .
					"or automatic timestamp field '{$field_name}'."
			);
		}

		if (array_key_exists('max', $field) && (!is_int($field['max']) || $field['max'] <= 0)) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'max' must be a positive integer."
			);
		}

		foreach (['nullable', 'visible'] as $key) {
			if (array_key_exists($key, $field) && !is_bool($field[$key])) {
				throw new \InvalidArgumentException(
					"Field '{$field_name}' property '{$key}' must be boolean."
				);
			}
		}

		if (array_key_exists('comment', $field) && !is_string($field['comment'])) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'comment' must be a string."
			);
		}

		if (array_key_exists('incr', $field)) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' contains unsupported property 'incr'."
			);
		}

		if (!isset($field['default'])) {
			return;
		}

		$default = $field['default'];

		if ($default === OField::CURRENT_TIMESTAMP) {
			throw new \InvalidArgumentException(
				'CURRENT_TIMESTAMP default can only be used with ' . "DATETIME field '{$field_name}'."
			);
		}

		if (!is_string($default)) {
			throw new \InvalidArgumentException(
				"JSON field '{$field_name}' default value must be a string."
			);
		}

		try {
			OJsonType::normalizeValue($field_name, $default);
		} catch (\UnexpectedValueException $exception) {
			throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
		}
	}

	/**
	 * Validate database-managed metadata before model generation.
	 *
	 * Generated column expressions belong to the application SQL schema
	 * and must not be included in model definitions.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the metadata is invalid.
	 */
	public static function validateDatabaseManagedFieldDefinition(array $field): void {
		if (
			!array_key_exists('database_managed', $field) &&
			!array_key_exists('generated', $field) &&
			!array_key_exists('generation_expression', $field)
		) {
			return;
		}

		$field_name = $field['name'] ?? null;

		if (!is_string($field_name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field_name) !== 1) {
			throw new \InvalidArgumentException(
				'Every database-managed field must contain a valid "name".'
			);
		}

		if (array_key_exists('generation_expression', $field)) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' cannot define a generation expression. " .
					'Define it in the application SQL schema.'
			);
		}

		if (($field['decorator'] ?? null) !== 'OField') {
			throw new \InvalidArgumentException(
				"Database-managed metadata on field '{$field_name}' requires the OField decorator."
			);
		}

		$allowed_keys = [
			'name',
			'decorator',
			'attribute_type',
			'type',
			'nullable',
			'default',
			'max',
			'comment',
			'visible',
			'ref',
			'precision',
			'scale',
			'timestamp_precision',
			'unsigned',
			'database_managed',
			'generated',
			'collation'
		];

		foreach (array_keys($field) as $key) {
			if (!in_array($key, $allowed_keys, true)) {
				throw new \InvalidArgumentException(
					"Field '{$field_name}' contains unsupported property '{$key}'."
				);
			}
		}

		if (
			!isset($field['attribute_type']) ||
			!in_array($field['attribute_type'], ['string', 'int', 'float', 'bool'], true)
		) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' must define a valid attribute type."
			);
		}

		if (array_key_exists('database_managed', $field) && !is_bool($field['database_managed'])) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'database_managed' must be boolean."
			);
		}

		$generated = match ($field['generated'] ?? null) {
			null => null,
			'OField::VIRTUAL' => OField::VIRTUAL,
			'OField::STORED' => OField::STORED,
			default => throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'generated' " .
					'must be OField::VIRTUAL, OField::STORED or null.'
			)
		};

		if (array_key_exists('ref', $field) && !is_string($field['ref'])) {
			throw new \InvalidArgumentException("Field '{$field_name}' property 'ref' must be a string.");
		}

		try {
			new OField(
				default: $field['default'] ?? null,
				ref: $field['ref'] ?? '',
				database_managed: $field['database_managed'] ?? false,
				generated: $generated
			);
		} catch (\InvalidArgumentException $exception) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}': " . $exception->getMessage(),
				0,
				$exception
			);
		}
	}

	/**
	 * Validate optional column collation metadata before model generation.
	 *
	 * @param array<string, mixed> $field Field definition.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the collation metadata is invalid.
	 */
	public static function validateCollationFieldDefinition(array $field): void {
		if (!array_key_exists('collation', $field)) {
			return;
		}

		$field_name = $field['name'] ?? null;

		if (!is_string($field_name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field_name) !== 1) {
			throw new \InvalidArgumentException(
				'Every field with collation metadata must contain a valid "name".'
			);
		}

		$decorator = $field['decorator'] ?? null;

		if (!in_array($decorator, ['OField', 'OPK'], true)) {
			throw new \InvalidArgumentException(
				"Collation metadata on field '{$field_name}' requires the OField or OPK decorator."
			);
		}

		$collation = $field['collation'];

		if ($collation === null) {
			return;
		}

		if (!is_string($collation)) {
			throw new \InvalidArgumentException(
				"Field '{$field_name}' property 'collation' must be a string or null."
			);
		}

		OSqlCollation::assertValid($collation);

		$field_type = $field['type'] ?? null;

		if (
			$field_type === null &&
			$decorator === 'OField' &&
			($field['attribute_type'] ?? null) === 'string'
		) {
			$field_type = 'OField::VARCHAR';
		}

		if (
			!is_string($field_type) ||
			!str_starts_with($field_type, 'OField::') ||
			!OSqlCollation::supportsFieldType(substr($field_type, strlen('OField::')))
		) {
			throw new \InvalidArgumentException(
				"Collation metadata on field '{$field_name}' requires a supported textual ORM type."
			);
		}
	}

	/**
	 * Validate optional model table metadata.
	 *
	 * The metadata describes the arguments supported by OTable.
	 * SQL comment serialization restrictions are deliberately not
	 * applied when generating PHP model classes.
	 *
	 * When field definitions are provided, explicit indexes and
	 * foreign keys are also validated against the model fields.
	 *
	 * @param mixed $table Table metadata definition.
	 * @param list<array<string, mixed>>|null $fields Model field definitions.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If the metadata is invalid.
	 */
	public static function validateTableMetadata(mixed $table, ?array $fields = null): void {
		if (!is_array($table)) {
			throw new \InvalidArgumentException('Model table metadata must be an array.');
		}

		$allowed_keys = ['name', 'comment', 'collation', 'indexes', 'foreign_keys'];

		foreach (array_keys($table) as $key) {
			if (!is_string($key) || !in_array($key, $allowed_keys, true)) {
				throw new \InvalidArgumentException(
					"Model table metadata contains unsupported property '{$key}'."
				);
			}
		}

		if (
			array_key_exists('name', $table) &&
			$table['name'] !== null &&
			(!is_string($table['name']) ||
				preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table['name']) !== 1)
		) {
			throw new \InvalidArgumentException(
				"Model table property 'name' must be a valid identifier or null."
			);
		}

		if (array_key_exists('comment', $table) && !is_string($table['comment'])) {
			throw new \InvalidArgumentException("Model table property 'comment' must be a string.");
		}

		if (array_key_exists('collation', $table)) {
			$collation = $table['collation'];

			if ($collation !== null && !is_string($collation)) {
				throw new \InvalidArgumentException(
					"Model table property 'collation' must be a string or null."
				);
			}

			OSqlCollation::assertValid($collation);
		}

		foreach (['indexes', 'foreign_keys'] as $key) {
			if (array_key_exists($key, $table) && !is_array($table[$key])) {
				throw new \InvalidArgumentException("Model table property '{$key}' must be an array.");
			}
		}

		$indexes = OSqlIndex::normalize($table['indexes'] ?? []);

		$foreign_keys = OSqlForeignKey::normalize($table['foreign_keys'] ?? []);

		if ($fields !== null && ($indexes !== [] || $foreign_keys !== [])) {
			self::validateTableConstraintFields($indexes, $foreign_keys, $fields);
		}
	}

	/**
	 * Adapt model generator field definitions to the schema metadata
	 * required by the shared ORM constraint validators.
	 *
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     unique: bool
	 * }> $indexes Validated index definitions.
	 * @param list<array{
	 *     name: string,
	 *     columns: list<string>,
	 *     referenced_table: string,
	 *     referenced_columns: list<string>,
	 *     on_delete: string,
	 *     on_update: string
	 * }> $foreign_keys Validated foreign key definitions.
	 * @param list<array<string, mixed>> $fields Model field definitions.
	 *
	 * @return void
	 */
	private static function validateTableConstraintFields(
		array $indexes,
		array $foreign_keys,
		array $fields
	): void {
		$schema_fields = [];
		$primary_key = [];
		$field_names = [];

		foreach ($fields as $field) {
			if (
				!is_array($field) ||
				!is_string($field['name'] ?? null) ||
				preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $field['name']) !== 1
			) {
				throw new \InvalidArgumentException('Every model field must contain a valid name.');
			}

			$name = $field['name'];
			$normalized_name = strtolower($name);

			if (isset($field_names[$normalized_name])) {
				throw new \InvalidArgumentException("Duplicate model field name '{$name}'.");
			}

			$field_names[$normalized_name] = true;

			$decorator = $field['decorator'] ?? null;

			$type = match ($decorator) {
				'OPK' => $field['type'] ?? 'OField::INT',

				'OField' => $field['type'] ??
					match ($field['attribute_type'] ?? null) {
						'int' => 'OField::INT',
						'string' => 'OField::VARCHAR',
						'float' => 'OField::FLOAT',
						'bool' => 'OField::BOOL',

						default => throw new \InvalidArgumentException(
							"Cannot infer ORM type for field '{$name}'."
						)
					},

				'OCreatedAt', 'OUpdatedAt', 'ODeletedAt' => 'OField::DATETIME',

				default => throw new \InvalidArgumentException(
					"Field '{$name}' contains an invalid decorator."
				)
			};

			if (!is_string($type) || !str_starts_with($type, 'OField::')) {
				throw new \InvalidArgumentException("Field '{$name}' contains an invalid ORM type.");
			}

			$nullable = array_key_exists('nullable', $field) ? $field['nullable'] : $decorator !== 'OPK';

			$ref = array_key_exists('ref', $field) ? $field['ref'] : '';

			if (!is_bool($nullable) || !is_string($ref)) {
				throw new \InvalidArgumentException(
					"Field '{$name}' contains invalid constraint metadata."
				);
			}

			$schema_fields[$name] = [
				'type' => substr($type, strlen('OField::')),
				'nullable' => $nullable,
				'ref' => $ref,
				'generated' => $field['generated'] ?? null
			];

			if ($decorator === 'OPK') {
				$primary_key[] = $name;
			}
		}

		OSqlIndex::assertModelColumns($indexes, $schema_fields);

		OSqlForeignKey::assertModelCompatibility($foreign_keys, $schema_fields, $primary_key, $indexes);
	}

	/**
	 * Quote a comment for use in a generated PHP attribute.
	 *
	 * Preserve its original bytes independently of source file
	 * line endings and prevent PHP string interpolation.
	 *
	 * @param string $comment Original comment.
	 *
	 * @return string PHP string literal.
	 */
	private static function quoteModelComment(string $comment): string {
		$replacements = [
			'\\' => '\\\\',
			'"' => '\\"',
			'$' => '\\$',
			"\r" => '\\r',
			"\n" => '\\n',
			"\t" => '\\t',
			"\x7F" => '\\x7F'
		];

		for ($byte = 0; $byte < 32; $byte++) {
			$replacements[chr($byte)] ??= sprintf('\\x%02X', $byte);
		}

		// Preserve non-UTF-8 metadata without inserting invalid source bytes.
		if (preg_match('//u', $comment) !== 1) {
			for ($byte = 128; $byte <= 255; $byte++) {
				$replacements[chr($byte)] = sprintf('\\x%02X', $byte);
			}
		}

		return '"' . strtr($comment, $replacements) . '"';
	}

	/**
	 * Render validated constraint definitions as PHP array literals.
	 *
	 * @param list<array<string, string|bool|list<string>>> $definitions
	 *     Validated index or foreign key definitions.
	 *
	 * @return string PHP array literal.
	 */
	private static function renderTableConstraintList(array $definitions): string {
		if ($definitions === []) {
			return '[]';
		}

		$entries = [];

		foreach ($definitions as $definition) {
			$properties = [];

			foreach ($definition as $key => $value) {
				if (is_array($value)) {
					$literal =
						'[' .
						implode(
							', ',
							array_map(static fn(string $column): string => var_export($column, true), $value)
						) .
						']';
				} else {
					$literal = var_export($value, true);
				}

				$properties[] = "\t\t\t" . var_export($key, true) . ' => ' . $literal;
			}

			$entries[] = "\t\t[\n" . implode(",\n", $properties) . "\n\t\t]";
		}

		return "[\n" . implode(",\n", $entries) . "\n\t]";
	}

	/**
	 * Create a model class.
	 *
	 * @param array{
	 *     table_name: string,
	 *     table?: array{
	 *         name?: string|null,
	 *         comment?: string,
	 *         collation?: string|null,
	 *         indexes?: list<array{
	 *             name: string,
	 *             columns: list<string>,
	 *             unique: bool
	 *         }>,
	 *         foreign_keys?: list<array{
	 *             name: string,
	 *             columns: list<string>,
	 *             referenced_table: string,
	 *             referenced_columns: list<string>,
	 *             on_delete?: string,
	 *             on_update?: string
	 *         }>
	 *     },
	 *     class_file: string,
	 *     fields: list<array{
	 *         name: string,
	 *         decorator: string,
	 *         attribute_type?: string,
	 *         type?: string,
	 *         unsigned?: bool,
	 *         database_managed?: bool,
	 *         generated?: string|null,
	 *         nullable?: bool,
	 *         default?: string|int|float|bool|null,
	 *         max?: int,
	 *         comment?: string,
	 *         collation?: string|null,
	 *         precision?: int,
	 *         scale?: int,
	 *         timestamp_precision?: int|null,
	 *         visible?: bool,
	 *         ref?: string,
	 *         incr?: bool,
	 *     }>,
	 *     refs: list<array{
	 *         to: string,
	 *         field_from: string,
	 *         field_to: string
	 *     }>
	 * } $values Model class definition.
	 *
	 * @return string Generation status.
	 * @throws \RuntimeException If the generated model class cannot be written.
	 * @throws \InvalidArgumentException If a generated primary key definition is invalid.
	 */
	public static function addModelClass(array $values): string {
		global $core;

		// Check if class file already exists
		if (file_exists($values['class_file'])) {
			return 'error-exists';
		}

		if (array_key_exists('table', $values)) {
			self::validateTableMetadata($values['table'], $values['fields']);
		}

		$table = $values['table'] ?? [];

		// Validations
		$has_pk = false;
		$has_created_at = false;
		$has_updated_at = false;
		$fields = '';

		// Add fields and check validations
		foreach ($values['fields'] as $field) {
			self::validateDatabaseManagedFieldDefinition($field);
			self::validateCollationFieldDefinition($field);
			self::validateTextFieldDefinition($field);
			self::validateJsonFieldDefinition($field);

			if (array_key_exists('comment', $field) && !is_string($field['comment'])) {
				throw new \InvalidArgumentException(
					"Field '{$field['name']}' property 'comment' must be a string."
				);
			}

			if (
				in_array(
					$field['type'] ?? null,
					['OField::TINYTEXT', 'OField::MEDIUMTEXT', 'OField::LONGTEXT', 'OField::JSON'],
					true
				)
			) {
				// Native text and JSON types use intrinsic byte limits.
				unset($field['max']);
			}

			if ($field['decorator'] === 'OPK' && ($field['type'] ?? null) === 'OField::DECIMAL') {
				throw new \InvalidArgumentException(
					"Primary key field '{$field['name']}' cannot use OField::DECIMAL."
				);
			}

			if ($field['decorator'] === 'OPK') {
				$has_pk = true;
			}

			if ($field['decorator'] === 'OCreatedAt') {
				$has_created_at = true;
			}

			if ($field['decorator'] === 'OUpdatedAt') {
				$has_updated_at = true;
			}

			if (in_array($field['decorator'], ['OCreatedAt', 'OUpdatedAt', 'ODeletedAt'])) {
				$field['attribute_type'] = 'string';
			}

			if ($field['decorator'] === 'OPK' && !array_key_exists('attribute_type', $field)) {
				$field_type = $field['type'] ?? 'OField::INT';

				$field['attribute_type'] = match ($field_type) {
					'OField::TINYINT',
					'OField::SMALLINT',
					'OField::MEDIUMINT',
					'OField::INT',
					'OField::NUMBER'
						=> 'int',

					'OField::BIGINT' => $field['unsigned'] ?? false ? 'string' : 'int',

					'OField::FLOAT', 'OField::DOUBLE' => 'float',

					'OField::BOOL' => 'bool',

					'OField::CHAR',
					'OField::VARCHAR',
					'OField::TEXT',
					'OField::DATE',
					'OField::DATETIME'
						=> 'string',

					default => throw new \InvalidArgumentException(
						"Unsupported primary key field type '{$field_type}'."
					)
				};
			}

			$fields .= '	#[' . $field['decorator'] . "(\n";
			$field_properties = [];
			foreach ($field as $key => $value) {
				if (!in_array($key, ['name', 'decorator', 'attribute_type'])) {
					if (is_null($value)) {
						$field_value = 'null';
					} elseif (is_bool($value)) {
						$field_value = $value ? 'true' : 'false';
					} elseif (is_string($value)) {
						if ($key === 'comment') {
							$field_value = self::quoteModelComment($value);
						} elseif (
							$key === 'default' &&
							($field['type'] ?? null) === 'OField::DATETIME' &&
							$value === OField::CURRENT_TIMESTAMP
						) {
							$field_value = 'OField::CURRENT_TIMESTAMP';
						} elseif ($key === 'default' && ($field['type'] ?? null) === 'OField::JSON') {
							// Preserve JSON bytes independently of source file line endings.
							$field_value =
								'"' .
								strtr($value, [
									'\\' => '\\\\',
									'"' => '\\"',
									'$' => '\\$',
									"\r" => '\\r',
									"\n" => '\\n',
									"\t" => '\\t'
								]) .
								'"';
						} elseif (!in_array($key, ['type', 'generated'], true)) {
							$field_value = var_export($value, true);
						} else {
							$field_value = $value;
						}
					} elseif (is_float($value)) {
						$field_value = OFloatType::formatSqlValue($value);

						if ($value === 0.0 && fdiv(1.0, $value) === -INF) {
							$field_value = '-0.0';
						} elseif (!str_contains($field_value, '.') && strpbrk($field_value, 'eE') === false) {
							$field_value .= '.0';
						}
					} else {
						$field_value = (string) $value;
					}
					$field_properties[] = '		' . $key . ': ' . $field_value;
				}
			}
			$fields .= implode(",\n", $field_properties) . "\n";
			$fields .= "	)]\n";
			$fields .= '	public ?' . $field['attribute_type'] . " $" . $field['name'] . ";\n\n";
		}

		// Check validations
		if (!$has_pk) {
			return 'error-pk';
		}
		if (!$has_created_at) {
			return 'error-created-at';
		}
		if (!$has_updated_at) {
			return 'error-updated-at';
		}

		// Add references to other tables
		if (count($values['refs']) > 0) {
			$ref_template_path =
				$core->config->getDir('ofw_template') . 'generateModelFrom/refTemplate.php';
			foreach ($values['refs'] as $ref) {
				$fields .= OTools::getTemplate($ref_template_path, '', [
					'to' => OTools::underscoresToCamelCase($ref['to'], true),
					'to_name' => $ref['to'],
					'to_field' => $ref['field_to'],
					'from_field' => $ref['field_from']
				]);
			}
		}

		// Generate optional table metadata
		$table_properties = [];

		if (isset($table['name'])) {
			$table_properties[] = 'name: ' . var_export($table['name'], true);
		}

		if (($table['comment'] ?? '') !== '') {
			$table_properties[] = 'comment: ' . self::quoteModelComment($table['comment']);
		}

		if (isset($table['collation'])) {
			$table_properties[] = 'collation: ' . var_export($table['collation'], true);
		}

		$indexes = OSqlIndex::normalize($table['indexes'] ?? []);

		if ($indexes !== []) {
			$table_properties[] = 'indexes: ' . self::renderTableConstraintList($indexes);
		}

		$foreign_keys = OSqlForeignKey::normalize($table['foreign_keys'] ?? []);

		if ($foreign_keys !== []) {
			$table_properties[] = 'foreign_keys: ' . self::renderTableConstraintList($foreign_keys);
		}

		$table_import = '';
		$table_attribute = '';

		if ($table_properties !== []) {
			$table_import = "use Osumi\\OsumiFramework\\ORM\\OTable;\n";

			$table_attribute = "#[OTable(\n\t" . implode(",\n\t", $table_properties) . "\n)]\n";
		}

		$template_path = $core->config->getDir('ofw_template') . 'generateModelFrom/modelTemplate.tpl';

		$template = OTools::getTemplate($template_path, '', []);

		if (
			$table_attribute !== '' &&
			(stripos($template, '{{table_import}}') === false ||
				stripos($template, '{{table_attribute}}') === false)
		) {
			throw new \RuntimeException('The model template does not support table metadata.');
		}

		$replacements = [
			'table_name' => $values['table_name'],
			'table_import' => $table_import,
			'table_attribute' => $table_attribute,
			'fields' => $fields
		];

		// Replace template placeholders in a single pass so that generated
		// comments and field values cannot be interpreted as placeholders.
		$str_component = preg_replace_callback(
			'/\{\{(table_name|table_import|table_attribute|fields)\}\}/i',
			static fn(array $matches): string => $replacements[strtolower($matches[1])],
			$template
		);

		if ($str_component === null) {
			throw new \RuntimeException('Could not render the model template.');
		}

		if (file_put_contents($values['class_file'], $str_component, LOCK_EX) === false) {
			throw new \RuntimeException("Could not write model class '{$values['class_file']}'.");
		}

		return 'ok';
	}
}
