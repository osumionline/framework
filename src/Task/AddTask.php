<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Task;

use Osumi\OsumiFramework\Core\OTask;
use Osumi\OsumiFramework\Tools\OTools;
use Osumi\OsumiFramework\Tools\OBuild;

/**
 * Add new actions, services, tasks, model components, components or middlewares.
 */
class AddTask extends OTask {
	public function __toString(): string {
		return $this->getColors()->getColoredString('add', 'light_green') . ': ' . OTools::getMessage('TASK_ADD');
	}

	/**
	 * Check whether a value can safely be used as a PHP identifier.
	 *
	 * @param string $value Value to validate.
	 *
	 * @return bool Whether the value is a valid PHP identifier.
	 */
	private function isValidIdentifier(string $value): bool {
		return preg_match(
			'/^[A-Za-z_][A-Za-z0-9_]*$/D',
			$value
		) === 1;
	}

	/**
	 * Check whether a slash-separated value contains only valid PHP identifiers.
	 *
	 * @param string $value Value to validate.
	 *
	 * @return bool Whether every path segment is a valid PHP identifier.
	 */
	private function isValidIdentifierPath(string $value): bool {
		if ($value === '') {
			return false;
		}

		$parts = explode('/', $value);

		foreach ($parts as $part) {
			if (!$this->isValidIdentifier($part)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Creates a new action with the given parameters
	 *
	 * @param array Array with the action "action", name of the new action, URL of the action and optionally action type
	 *
	 * @return void
	 */
	private function createAction(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template') . 'add/createAction.php';
		$values = [
			'colors'          => $this->getColors(),
			'folders'         => '',
			'action_folder'   => '',
			'action_name'     => '',
			'action_url'      => '',
			'action_type'     => '',
			'action_file'     => '',
			'action_template' => '',
			'error'           => 0
		];

		if (count($params) < 3) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		if (
			!array_key_exists('name', $params) ||
			!is_string($params['name']) ||
			!$this->isValidIdentifierPath($params['name']) ||
			!array_key_exists('url', $params) ||
			!is_string($params['url'])
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$action_type = $params['type'] ?? 'html';

		if (
			!is_string($action_type) ||
			!in_array(
				$action_type,
				['html', 'json', 'xml', 'php'],
				true
			)
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$action_name_parts = explode('/', $params['name']);
		for ($i = 0; $i < count($action_name_parts); $i++) {
			$action_name_parts[$i] = ucfirst($action_name_parts[$i]);
		}
		$values['folders'] = implode('/', $action_name_parts);
		$values['action_folder']   = $this->getConfig()->getDir('app') . $values['folders'] . '/';
		$values['action_name']     = $action_name_parts[count($action_name_parts) - 1];
		$values['action_url']      = $params['url'];
		$values['action_type']     = $action_type;
		$values['action_file']     = $values['action_folder'] . $values['action_name'] . 'Component.php';
		$values['action_template'] = $values['action_folder'] . $values['action_name'] . 'Template.' . $values['action_type'];

		$add = OBuild::addAction($values);

		if ($add === 'action-exists') {
			$values['error'] = 2;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'template-exists') {
			$values['error'] = 3;
			echo OTools::getPartial($path, $values);
			exit;
		}

		echo OTools::getPartial($path, $values);
		exit;
	}

	/**
	 * Creates a new service with the given parameters
	 *
	 * @param array Array with the action "service" and the name of the new service
	 *
	 * @return void
	 */
	private function createService(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template') . 'add/createService.php';
		$values = [
			'colors'       => $this->getColors(),
			'service_name' => '',
			'service_file' => '',
			'error'        => 0
		];

		if (count($params) < 2) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		if (
			!array_key_exists('name', $params) ||
			!is_string($params['name']) ||
			!$this->isValidIdentifier($params['name'])
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$values['service_name'] = $params['name'];
		$values['service_file'] = $this->getConfig()->getDir('app_service') . ucfirst($values['service_name']) . 'Service.php';

		$add = OBuild::addService($values['service_name']);

		if ($add['status'] === 'exists') {
			$values['error'] = 2;
			echo OTools::getPartial($path, $values);
			exit;
		}

		echo OTools::getPartial($path, $values);
		exit;
	}

	/**
	 * Creates a new task with the given parameters
	 *
	 * @param array Array with the action "task" and the name of the new task
	 *
	 * @return void
	 */
	private function createTask(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template') . 'add/createTask.php';
		$values = [
			'colors'    => $this->getColors(),
			'task_name' => '',
			'task_file' => '',
			'error'     => 0
		];

		if (count($params) < 2) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		if (
			!array_key_exists('name', $params) ||
			!is_string($params['name']) ||
			!$this->isValidIdentifier($params['name'])
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$values['task_name'] = $params['name'];
		$values['task_file'] = $this->getConfig()->getDir('app_task') . ucfirst($values['task_name']) . 'Task.php';

		$add = OBuild::addTask($values['task_name']);

		if ($add['status'] === 'exists') {
			$values['error'] = 2;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add['status'] === 'ofw-exists') {
			$values['error'] = 2;
			$values['task_file'] = $this->getConfig()->getDir('ofw_task') . ucfirst($values['task_name']) . 'Task.php';
			echo OTools::getPartial($path, $values);
			exit;
		}

		echo OTools::getPartial($path, $values);
		exit;
	}

	/**
	 * Creates a new model component with the given parameters
	 *
	 * @param array Array with the action "modelComponent" and the name of the model whose component should be created
	 *
	 * @return void
	 */
	private function createModelComponent(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template') . 'add/createModelComponent.php';
		$values = [
			'colors'           => $this->getColors(),
			'model_name'       => '',
			'model_file'       => '',
			'model'            => null,
			'list_folder'      => '',
			'list_file'        => '',
			'component_folder' => '',
			'component_file'   => '',
			'error'            => 0
		];

		if (count($params) < 2) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		if (
			!array_key_exists('name', $params) ||
			!is_string($params['name'])
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$model_reference = str_replace('\\', '/', $params['name']);

		if (!$this->isValidIdentifierPath($model_reference)) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$values['model_name'] = $model_reference;

		try {
			$model = OBuild::resolveModel($model_reference);
		} catch (\InvalidArgumentException $exception) {
			$values['error'] = 11;
			$values['model_error'] = $exception->getMessage();

			echo OTools::getPartial($path, $values);
			exit;
		}

		if ($model === null) {
			$values['error'] = 2;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$prefix = 'Osumi\\OsumiFramework\\App\\Model\\';

		$relative_class = substr(
			$model::class,
			strlen($prefix)
		);

		$class_parts = explode('\\', $relative_class);
		$model_name = end($class_parts);

		$relative_path = str_replace('\\', '/', $relative_class);

		$reflection = new \ReflectionClass($model);
		$model_file = $reflection->getFileName();

		if ($model_file === false) {
			throw new \RuntimeException(
				"Could not resolve source file for model '" . $model::class . "'."
			);
		}

		$component_path = $this->getConfig()->getDir(
			'app_component'
		);

		$values['model_name'] = $model_name;
		$values['model_name_lower'] = strtolower($model_name);
		$values['model_path_namespace'] = $relative_class;
		$values['model_class'] = $model::class;
		$values['model_file'] = $model_file;
		$values['model'] = $model->getModel();
		$values['list_name'] = $model_name . 'ListComponent';
		$values['list_folder'] = $component_path . 'Model/' . $relative_path . 'List/';
		$values['list_file'] = $model_name . 'ListComponent.php';
		$values['list_template_file'] = $model_name . 'ListTemplate.php';
		$values['component_name'] = $model_name;
		$values['component_folder'] = $component_path . 'Model/' . $relative_path . '/';
		$values['component_file'] = $model_name . 'Component.php';
		$values['component_template_file'] = $model_name . 'Template.php';

		$add = OBuild::addModelComponent($values);

		if ($add === 'list-folder-exists') {
			$values['error'] = 3;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'list-file-exists') {
			$values['error'] = 4;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'component-folder-exists') {
			$values['error'] = 5;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'component-file-exists') {
			$values['error'] = 6;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'list-folder-cant-create') {
			$values['error'] = 7;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'component-folder-cant-create') {
			$values['error'] = 8;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'list-file-cant-create') {
			$values['error'] = 9;
			echo OTools::getPartial($path, $values);
			exit;
		}
		if ($add === 'component-file-cant-create') {
			$values['error'] = 10;
			echo OTools::getPartial($path, $values);
			exit;
		}

		echo OTools::getPartial($path, $values);
		exit;
	}

	/**
	 * Creates a new component with the given parameters
	 *
	 * @param array Array with the action "component" and the name of the new component
	 *
	 * @return void
	 */
	private function createComponent(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template') . 'add/createComponent.php';
		$values = [
			'colors'         => $this->getColors(),
			'folders'        => '',
			'path'           => '',
			'component_name' => '',
			'component_file' => '',
			'template_file'  => '',
			'error'          => 0
		];

		if (count($params) < 2) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		if (
			!array_key_exists('name', $params) ||
			!is_string($params['name']) ||
			!$this->isValidIdentifierPath($params['name'])
		) {
			$values['error'] = 1;
			echo OTools::getPartial($path, $values);
			exit;
		}

		$component_name_parts = explode('/', $params['name']);
		for ($i = 0; $i < count($component_name_parts); $i++) {
			$component_name_parts[$i] = ucfirst($component_name_parts[$i]);
		}
		$values['folders']        = implode('/', $component_name_parts);
		$values['path']           = $this->getConfig()->getDir('app_component') . $values['folders'] . '/';
		$values['component_name'] = $component_name_parts[count($component_name_parts) - 1];
		$values['component_file'] = $values['path'] . $values['component_name'] . 'Component.php';
		$values['template_file']  = $values['path'] . $values['component_name'] . 'Template.php';

		$add = OBuild::addComponent($values);

		if ($add === 'exists') {
			$values['error'] = 2;
			echo OTools::getPartial($path, $values);
			exit;
		}

		echo OTools::getPartial($path, $values);
		exit;
	}

	/**
	 * Create a new middleware with the given parameters.
	 *
	 * @param array<string, string|false> $params Command line options containing
	 *                                            the middleware name.
	 *
	 * @return void
	 */
	private function createMiddleware(array $params): void {
		$path = $this->getConfig()->getDir('ofw_template')
			. 'add/createMiddleware.php';

		$values = [
			'colors' => $this->getColors(),
			'middleware_name' => '',
			'middleware_file' => '',
			'error' => 0
		];

		if (count($params) < 2) {
			$values['error'] = 1;
			echo OTools::getPartial(
				$path,
				$values
			);
			exit;
		}

		if (
			!array_key_exists(
				'name',
				$params
			) ||
			!is_string($params['name']) ||
			!$this->isValidIdentifier(
				$params['name']
			)
		) {
			$values['error'] = 1;
			echo OTools::getPartial(
				$path,
				$values
			);
			exit;
		}

		$values['middleware_name'] = ucfirst(
			$params['name']
		);

		$values['middleware_file'] = $this->getConfig()->getDir(
			'app_middleware'
		)
			. $values['middleware_name']
			. 'Middleware.php';

		$add = OBuild::addMiddleware(
			$values
		);

		if ($add === 'exists') {
			$values['error'] = 2;
			echo OTools::getPartial(
				$path,
				$values
			);
			exit;
		}

		echo OTools::getPartial(
			$path,
			$values
		);
		exit;
	}

	/**
	 * Run the task.
	 *
	 * @param array<string, string|false> $params Command line options.
	 *
	 * @return void
	 */
	public function run(array $params): void {
		$available_options = [
			'action',
			'service',
			'task',
			'modelComponent',
			'component',
			'middleware'
		];
		$option = (array_key_exists('option', $params)) ? $params['option'] : 'none';
		$option = in_array($option, $available_options) ? $option : 'none';

		switch ($option) {
			case 'action': {
					$this->createAction($params);
				}
				break;
			case 'service': {
					$this->createService($params);
				}
				break;
			case 'task': {
					$this->createTask($params);
				}
				break;
			case 'modelComponent': {
					$this->createModelComponent($params);
				}
				break;
			case 'component': {
					$this->createComponent($params);
				}
				break;
			case 'middleware': {
					$this->createMiddleware(
						$params
					);
				}
				break;
			case 'none': {
					$path   = $this->getConfig()->getDir('ofw_template') . 'add/add.php';
					$values = [
						'colors' => $this->getColors()
					];

					echo OTools::getPartial($path, $values);
				}
		}
	}
}
