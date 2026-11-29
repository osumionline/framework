<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Core;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Debug\OProfiler;
use Osumi\OsumiFramework\Debug\OProfilerFileWriter;
use Osumi\OsumiFramework\ORM\ODBContainer;
use Osumi\OsumiFramework\Cache\OCacheContainer;
use Osumi\OsumiFramework\Web\OSession;
use Osumi\OsumiFramework\Web\ORequest;
use Osumi\OsumiFramework\Routing\OUrl;
use Osumi\OsumiFramework\Tools\OTools;
use Osumi\OsumiFramework\Log\OLog;
use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\Web\OStreamResponse;
use ReflectionNamedType;
use PDO;
use ReflectionClass;
use Exception;
use Throwable;

/**
 * OCore - Base class for the framework with methods to load required files and start the application
 */
class OCore {
	public ?ODBContainer    $db_container = null;
	public ?OCacheContainer $cache_container = null;
	public ?OConfig         $config = null;
	public ?OSession        $session = null;
	public ?OTranslate      $translate = null;
	public ?float           $start_time = null;
	public array            $services = [];
	public array            $includes = [
		'css' => [],
		'inline_css' => [],
		'js' => [],
		'inline_js' => []
	];
	private array $return_types  = [
		'html' => 'text/html',
		'json' => 'application/json',
		'xml'  => 'text/xml'
	];
	private int $http_status = 200;
	private OProfiler $profiler;
	private bool $profiler_shutdown_registered = false;
	private int $profiler_last_persisted_measurement_count = -1;

	/**
	 * Get the start time in milliseconds to use in benchmarks
	 */
	public function __construct() {
		$this->start_time = microtime(true);
		$this->profiler = new OProfiler();
	}

	/**
	 * Get the profiler associated with this framework core.
	 *
	 * @return OProfiler Current profiler instance.
	 */
	public function getProfiler(): OProfiler {
		return $this->profiler;
	}

	/**
	 * Get whole projects base dir
	 *
	 * @return string Absolute path of the project
	 */
	private function getBaseDir(): string {
		// Start from the directory of the executed script
		$dir = dirname(__DIR__, 3);

		// Look for a marker file or directory that indicates the project root
		while (!is_dir($dir . '/vendor') && $dir !== '/') {
			$dir = dirname($dir);
		}

		// If we've reached the filesystem root without finding our marker, throw an exception
		if ($dir === '/') {
			throw new \RuntimeException("Could not locate project root directory");
		}

		return $dir . '/';
	}

	/**
	 * Load and initialize the framework.
	 *
	 * @param bool $from_cli Whether the framework is being loaded from the CLI.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the framework cannot be initialized.
	 */
	public function load(bool $from_cli = false): void {
		$this->config = new OConfig($this->getBaseDir());
		$this->profiler = new OProfiler(
			$this->config->getProfilerEnabled()
		);
		$this->profiler_last_persisted_measurement_count = -1;

		if (
			$this->profiler->isEnabled() &&
			$this->config->getProfilerOutput() === 'file' &&
			!$this->profiler_shutdown_registered
		) {
			$this->profiler_shutdown_registered = true;

			register_shutdown_function(function (): void {
				$this->persistProfilerAtShutdown();
			});
		}

		$this->profiler->start('core.bootstrap.after_config');

		try {
			if (!date_default_timezone_set($this->config->getTimezone())) {
				throw new \RuntimeException(
					"Could not configure application timezone '{$this->config->getTimezone()}'."
				);
			}

			// Check locale file
			$locale_file = $this->config->getDir('ofw_locale')
				. $this->config->getLang()
				. '.po';

			if (!is_file($locale_file)) {
				throw new \RuntimeException(
					"Locale file '{$locale_file}' was not found."
				);
			}

			// Due to a circular dependancy, check name of the log file after core loading
			if (is_null($this->config->getLog('name'))) {
				$this->config->setLog('name', OTools::slugify($this->config->getName()));
			}

			// Load framework translations
			$translate = new OTranslate();
			$translate->load(
				$locale_file
			);

			$this->translate = $translate;

			// If there is a DB connection configured, check drivers and load required classes
			if ($this->config->getDB('user') !== '' || $this->config->getDB('pass') !== '' || $this->config->getDB('host') !== '' || $this->config->getDB('name') !== '') {
				$pdo_drivers = PDO::getAvailableDrivers();
				$db_driver = $this->config->getDB('driver');

				if (
					!in_array(
						$db_driver,
						$pdo_drivers,
						true
					)
				) {
					throw new \RuntimeException(
						"PDO driver '{$db_driver}' is not available."
					);
				}

				$this->db_container = new ODBContainer();
			}

			if (!$from_cli && $this->config->getUseSession()) {
				$this->startSession();
			}

			// Set up an empty cache container
			$this->cache_container = new OCacheContainer();

			// Load routes
			$this->profiler->start('core.routes.load');
			try {
				$routes_path = rtrim(
					$this->config->getDir('app_routes'),
					'/\\'
				);

				if (!is_dir($routes_path)) {
					throw new \RuntimeException(
						"Routes directory '{$routes_path}' does not exist."
					);
				}

				if (!is_readable($routes_path)) {
					throw new \RuntimeException(
						"Routes directory '{$routes_path}' is not readable."
					);
				}

				$files = scandir($routes_path);

				if ($files === false) {
					throw new \RuntimeException(
						"Could not scan routes directory '{$routes_path}'."
					);
				}

				foreach ($files as $file) {
					$route_file = $routes_path
						. DIRECTORY_SEPARATOR
						. $file;

					if (
						!is_file($route_file) ||
						strtolower(
							pathinfo(
								$route_file,
								PATHINFO_EXTENSION
							)
						) !== 'php'
					) {
						continue;
					}

					if (!is_readable($route_file)) {
						throw new \RuntimeException(
							"Route file '{$route_file}' is not readable."
						);
					}

					require_once $route_file;
				}
			} finally {
				$this->profiler->stop('core.routes.load');
			}

			// Load global middlewares (project-level)
			OMiddleware::setGlobal([]);

			$middlewares_file = rtrim(
				$this->config->getDir('app_middleware'),
				'/\\'
			)
				. DIRECTORY_SEPARATOR
				. 'Middlewares.php';

			if (file_exists($middlewares_file)) {
				if (
					!is_file($middlewares_file) ||
					!is_readable($middlewares_file)
				) {
					throw new \RuntimeException(
						"Middleware configuration file '{$middlewares_file}' is not readable."
					);
				}

				require $middlewares_file;
			}

			// Load global functions
			require_once $this->config->getDir('ofw_tools') . 'functions.php';
		} finally {
			$this->profiler->stop('core.bootstrap.after_config');
		}
	}

	/**
	 * Process the current HTTP request and execute the matched route.
	 *
	 * The request is resolved against the registered routes, route middlewares
	 * are configured, and the middleware pipeline is executed in the following
	 * order: before, component or view rendering, afterRender, layout rendering
	 * and afterResponse. Stops raised during before or afterRender are converted
	 * into an error response and still pass through afterResponse before being
	 * emitted. A stop raised by afterResponse itself terminates that final phase
	 * and is emitted directly as the final error response.
	 *
	 * @return void
	 *
	 * @throws \LogicException If the core has not been loaded before execution.
	 * @throws \RuntimeException If a matched component, view or layout cannot be
	 *                           resolved, read or executed safely.
	 * @throws \InvalidArgumentException If middleware configuration or response
	 *                                    data contains an invalid value.
	 * @throws \UnexpectedValueException If a middleware returns an invalid result.
	 * @throws \JsonException If a JSON middleware error response cannot be encoded.
	 * @throws \Exception If a component run() method has an invalid signature.
	 */
	public function run(): void {
		if ($this->config === null) {
			throw new \LogicException(
				'OCore must be loaded before run() is called.'
			);
		}

		$this->profiler->start('request.total');
		try {
			if ($this->config->getAllowCrossOrigin()) {
				header('Access-Control-Allow-Origin: *');
				header('Access-Control-Allow-Headers: Origin, X-Requested-With, Content-Type, Accept, Authorization');
				header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
			}

			$this->profiler->start('request.routing');

			try {
				$url = new OUrl(
					$_SERVER['REQUEST_METHOD']
				);

				$url->setCheckUrl(
					$_SERVER['REQUEST_URI'],
					$_GET,
					$_POST,
					$_FILES
				);

				$url_result = $url->process();
			} finally {
				$this->profiler->stop('request.routing');
			}

			if (!$url_result['res']) {
				$this->setHttpStatus(
					404
				);
				$this->closeDbConnections();

				OTools::showErrorPage(
					$url_result,
					'404'
				);

				return;
			}

			if ($url_result['method'] === 'OPTIONS') {
				if (!headers_sent()) {
					http_response_code(
						200
					);
				}

				$this->closeDbConnections();

				return;
			}

			if ($url_result['method'] !== $url_result['component_method']) {
				$url_result['message'] = OTools::getMessage(
					'ERROR_405_MESSAGE',
					[
						$url_result['component_method'],
						$url_result['method']
					]
				);

				$this->setHttpStatus(
					405
				);
				$this->closeDbConnections();

				OTools::showErrorPage(
					$url_result,
					'405'
				);

				return;
			}

			OMiddleware::reset();
			OMiddleware::setRoute(
				$url_result['middlewares']
			);

			$expected_type = $this->getExpectedResponseType(
				$url_result
			);

			$this->prepareMiddlewareResponseHeaders(
				$expected_type
			);

			/** @var array<string, mixed> $middleware_data */
			$middleware_data = [
				'route' => $url_result,
				'params' => $url_result['params'],
				'headers' => $url_result['headers'],
				'expected_type' => $expected_type,
				'response_type' => $expected_type
			];

			$before_result = $this->runProfiledMiddlewarePhase(
				OMiddleware::PHASE_BEFORE,
				$middleware_data
			);

			if ($before_result['stop']) {
				OMiddleware::setFinalBody(
					$this->buildMiddlewareErrorBody(
						$expected_type,
						$before_result['status_code'],
						$before_result['message']
					)
				);

				$this->runAfterResponsePhase(
					$middleware_data,
					$expected_type
				);

				$this->emitMiddlewareResponse();
				$this->closeDbConnections();

				return;
			}

			$body = '';
			$return_type = $expected_type;

			if (!$url_result['is_view']) {
				$component = $url_result['component'];

				if (
					!is_string($component) ||
					$component === '' ||
					!class_exists($component)
				) {
					throw new \RuntimeException(
						'Matched route does not contain a valid component class.'
					);
				}

				$component_instance = $this->profiler->measure(
					'request.component.construct',
					static fn() => new $component()
				);
				$reflection = new ReflectionClass(
					$component_instance
				);

				if (!$reflection->hasMethod('run')) {
					$body = $this->profiler->measure(
						'request.component.render',
						static fn() => $component_instance->render()
					);
				} else {
					$run_method = $reflection->getMethod(
						'run'
					);
					$run_parameters = $run_method->getParameters();
					$run_parameter_count = count(
						$run_parameters
					);

					if ($run_parameter_count === 0) {
						$body = $this->profiler->measure(
							'request.component.render',
							static fn() => $component_instance->render()
						);
					} elseif ($run_parameter_count === 1) {
						$reflection_param_type = $run_parameters[0]->getType();

						if (
							!$reflection_param_type instanceof ReflectionNamedType ||
							$reflection_param_type->allowsNull()
						) {
							throw new Exception(
								"The run method of component '{$component}' must receive an ORequest or a class extending ODTO."
							);
						}

						$param_class = $reflection_param_type->getName();
						$request = new ORequest($url_result);

						if ($param_class === ORequest::class) {
							$body = $this->profiler->measure(
								'request.component.render',
								static fn() => $component_instance->render(
									$request
								)
							);
						} elseif (
							class_exists($param_class) &&
							is_subclass_of(
								$param_class,
								ODTO::class
							)
						) {
							/** @var ODTO $dto */
							$dto = $this->profiler->measure(
								'request.dto',
								static fn() => new $param_class(
									$request
								)
							);

							$body = $this->profiler->measure(
								'request.component.render',
								static fn() => $component_instance->render(
									$dto
								)
							);
						} else {
							throw new Exception(
								"The run method of component '{$component}' must receive an ORequest or a class extending ODTO. Received: '{$param_class}'."
							);
						}
					} else {
						throw new Exception(
							"The run method of component '{$component}' can receive at most one parameter."
						);
					}
				}

				$return_type = $this->normalizeResponseType(
					(string) $component_instance->component_info['template_type']
				);
			} else {
				$this->profiler->start('request.view.render');

				try {
					$view = $url_result['component'];

					if (
						!is_string($view) ||
						$view === ''
					) {
						throw new \RuntimeException(
							'Matched view route does not contain a valid view path.'
						);
					}

					$view_file = $this->config->getDir('app')
						. $view;

					if (
						!is_file($view_file) ||
						!is_readable($view_file)
					) {
						$url_result['message'] = OTools::getMessage(
							'ERROR_VIEW_MESSAGE',
							[
								$view
							]
						);

						$this->setHttpStatus(
							500
						);
						$this->closeDbConnections();

						OTools::showErrorPage(
							$url_result,
							'view'
						);

						return;
					}

					$view_content = file_get_contents(
						$view_file
					);

					if ($view_content === false) {
						throw new \RuntimeException(
							"Unable to read view file '{$view_file}'."
						);
					}

					$body = $view_content;
					$return_type = $this->normalizeResponseType(
						pathinfo(
							$view_file,
							PATHINFO_EXTENSION
						)
					);
				} finally {
					$this->profiler->stop('request.view.render');
				}
			}

			if ($body instanceof OStreamResponse) {
				$this->processStreamResponse(
					$body,
					$middleware_data,
					$return_type
				);

				return;
			}

			OMiddleware::setComponentBody(
				$body
			);

			$middleware_data['response_type'] = $return_type;

			$after_render_result = $this->runProfiledMiddlewarePhase(
				OMiddleware::PHASE_AFTER_RENDER,
				$middleware_data
			);

			if ($after_render_result['stop']) {
				OMiddleware::setFinalBody(
					$this->buildMiddlewareErrorBody(
						$return_type,
						$after_render_result['status_code'],
						$after_render_result['message']
					)
				);

				$this->runAfterResponsePhase(
					$middleware_data,
					$return_type
				);

				$this->emitMiddlewareResponse();
				$this->closeDbConnections();

				return;
			}

			$body = OMiddleware::getComponentBody();

			if ($url_result['layout'] !== null) {
				$this->profiler->start('request.layout');

				try {
					$layout = $url_result['layout'];

					if (
						!is_string($layout) ||
						$layout === '' ||
						!class_exists($layout)
					) {
						throw new \RuntimeException(
							'Matched route does not contain a valid layout class.'
						);
					}

					$layout_instance = new $layout();
					$layout_instance->title = $this->config->getDefaultTitle();
					$layout_instance->body = $body;

					$layout_body = $layout_instance->render();

					if (
						stripos(
							$layout_body,
							'</head>'
						) !== false
					) {
						$layout_body = str_ireplace(
							'</head>',
							$this->renderInline() . '</head>',
							$layout_body
						);
						$layout_body = str_ireplace(
							'</head>',
							$this->renderExternal() . '</head>',
							$layout_body
						);
					}

					$body = $layout_body;
				} finally {
					$this->profiler->stop('request.layout');
				}
			}

			OMiddleware::setFinalBody(
				$body
			);

			$middleware_data['final_body'] = $body;

			$this->runAfterResponsePhase(
				$middleware_data,
				$return_type
			);

			$this->emitMiddlewareResponse();
			$this->closeDbConnections();
		} finally {
			$this->profiler->stop('request.total');
			$this->persistProfilerReport();
		}
	}

	/**
	 * Process a streamed component response through the middleware pipeline.
	 *
	 * Stream response metadata is made available before afterRender executes.
	 * Layout rendering is intentionally skipped because a streamed response has
	 * no materialized body. No stream bytes are emitted until both afterRender
	 * and afterResponse have completed successfully.
	 *
	 * @param OStreamResponse      $stream_response Streamed component response.
	 * @param array<string, mixed> $middleware_data Middleware request data.
	 * @param string               $response_type   Response type used for errors.
	 *
	 * @return void
	 *
	 * @throws \JsonException If a middleware error response cannot be encoded.
	 * @throws \InvalidArgumentException If middleware response data is invalid.
	 * @throws \UnexpectedValueException If a middleware returns an invalid result.
	 * @throws \RuntimeException If the stream cannot be read or an error response
	 *                           cannot be rendered.
	 */
	private function processStreamResponse(
		OStreamResponse $stream_response,
		array $middleware_data,
		string $response_type
	): void {
		$previous_headers = OMiddleware::getHeaders();
		$previous_status_code = OMiddleware::getStatusCode();

		$stream_emission_started = false;

		try {
			OMiddleware::setStreamingResponse(
				true
			);

			OMiddleware::setStatusCode(
				$stream_response->getStatusCode()
			);

			foreach ($stream_response->getHeaders() as $name => $value) {
				OMiddleware::setHeader(
					$name,
					$value
				);
			}

			$middleware_data['response_type'] = $response_type;

			$after_render_result = $this->runProfiledMiddlewarePhase(
				OMiddleware::PHASE_AFTER_RENDER,
				$middleware_data
			);

			if ($after_render_result['stop']) {
				$this->discardStreamResponse(
					$stream_response,
					$previous_headers
				);

				OMiddleware::setFinalBody(
					$this->buildMiddlewareErrorBody(
						$response_type,
						$after_render_result['status_code'],
						$after_render_result['message']
					)
				);

				$this->runAfterResponsePhase(
					$middleware_data,
					$response_type
				);

				$this->emitMiddlewareResponse();
				$this->closeDbConnections();

				return;
			}

			$after_response_result = $this->runProfiledMiddlewarePhase(
				OMiddleware::PHASE_AFTER_RESPONSE,
				$middleware_data
			);

			if ($after_response_result['stop']) {
				$this->discardStreamResponse(
					$stream_response,
					$previous_headers
				);

				OMiddleware::setFinalBody(
					$this->buildMiddlewareErrorBody(
						$response_type,
						$after_response_result['status_code'],
						$after_response_result['message']
					)
				);

				$this->emitMiddlewareResponse();
				$this->closeDbConnections();

				return;
			}

			/*
     * Streaming can take a long time. Database connections are no longer
     * needed once every middleware has completed, so release them before
     * the first response byte is emitted.
     */
			$this->closeDbConnections();

			$stream_emission_started = true;

			$this->emitStreamResponse(
				$stream_response
			);
		} catch (Throwable $exception) {
			/*
     * Before streaming starts the request can still safely return through the
     * framework exception handler. Restore the response state so stream-specific
     * metadata cannot leak into that error response.
     *
     * Once emission has started an HTTP response cannot be replaced safely.
     */
			if (!$stream_emission_started) {
				OMiddleware::replaceHeaders(
					$previous_headers
				);

				OMiddleware::setStatusCode(
					$previous_status_code
				);
			}

			throw $exception;
		} finally {
			OMiddleware::setStreamingResponse(
				false
			);

			if (
				$stream_response->shouldCloseOnFinish() &&
				$stream_response->isOpen()
			) {
				$stream_response->close();
			}
		}
	}

	/**
	 * Discard a streamed response before any body bytes have been emitted.
	 *
	 * The normal response headers that existed before the stream was selected are
	 * restored so a middleware error cannot inherit stream-specific headers such
	 * as Content-Length or Content-Disposition.
	 *
	 * @param OStreamResponse      $stream_response Stream response being discarded.
	 * @param array<string, string> $previous_headers Previous response headers.
	 *
	 * @return void
	 */
	private function discardStreamResponse(
		OStreamResponse $stream_response,
		array $previous_headers
	): void {
		if (
			$stream_response->shouldCloseOnFinish() &&
			$stream_response->isOpen()
		) {
			$stream_response->close();
		}

		OMiddleware::setStreamingResponse(
			false
		);

		OMiddleware::replaceHeaders(
			$previous_headers
		);
	}

	/**
	 * Determine the expected response type for a matched route without
	 * instantiating its component.
	 *
	 * Static views use their file extension. Component routes are inspected by
	 * reflection and their template file is resolved using the same supported
	 * extensions as OComponent. PHP templates are normalized to HTML responses.
	 *
	 * @param array<string, mixed> $url_result Processed route information.
	 *
	 * @return string Normalized response type: html, json or xml.
	 *
	 * @throws \RuntimeException If the component class does not exist or its
	 *                           source file cannot be resolved.
	 */
	private function getExpectedResponseType(array $url_result): string {
		$component = $url_result['component'];

		if (!is_string($component) || $component === '') {
			return 'html';
		}

		if ($url_result['is_view']) {
			return $this->normalizeResponseType(
				pathinfo(
					$component,
					PATHINFO_EXTENSION
				)
			);
		}

		if (!class_exists($component)) {
			throw new \RuntimeException(
				"Route component '{$component}' does not exist."
			);
		}

		$reflection = new ReflectionClass(
			$component
		);
		$component_file = $reflection->getFileName();

		if ($component_file === false) {
			throw new \RuntimeException(
				"Could not resolve component file for '{$component}'."
			);
		}

		$base_name = str_ireplace(
			'Component',
			'',
			pathinfo(
				$component_file,
				PATHINFO_FILENAME
			)
		);

		foreach (
			[
				'html',
				'json',
				'xml',
				'php'
			] as $extension
		) {
			$template_file = dirname(
				$component_file
			)
				. DIRECTORY_SEPARATOR
				. $base_name
				. 'Template.'
				. $extension;

			if (is_file($template_file)) {
				return $this->normalizeResponseType(
					$extension
				);
			}
		}

		return 'html';
	}

	/**
	 * Normalize a template or response type to a supported HTTP response type.
	 *
	 * PHP templates are treated as HTML. Unknown values also fall back to HTML.
	 *
	 * @param string $type Template or response type.
	 *
	 * @return string Normalized response type: html, json or xml.
	 */
	private function normalizeResponseType(string $type): string {
		$type = strtolower(
			trim(
				$type
			)
		);

		if ($type === 'php') {
			return 'html';
		}

		return array_key_exists(
			$type,
			$this->return_types
		)
			? $type
			: 'html';
	}

	/**
	 * Build a middleware stop response using the framework template associated
	 * with the requested response type.
	 *
	 * HTML and XML messages are escaped before template substitution. JSON
	 * messages are encoded as complete JSON string values so quotes, slashes,
	 * Unicode characters and control characters remain valid JSON.
	 *
	 * @param string $type Requested response type.
	 * @param int $status_code HTTP status code returned by the middleware.
	 * @param string $message Public middleware error message.
	 *
	 * @return string Rendered middleware error response body.
	 *
	 * @throws \JsonException If the JSON message cannot be encoded.
	 * @throws \InvalidArgumentException If a template replacement value is invalid.
	 * @throws \RuntimeException If the middleware error template cannot be read.
	 */
	private function buildMiddlewareErrorBody(
		string $type,
		int $status_code,
		string $message
	): string {
		$type = $this->normalizeResponseType(
			$type
		);

		$template_path = $this->config->getDir(
			'ofw_template'
		) . 'error.' . $type;

		$template_message = match ($type) {
			'json' => json_encode(
				$message,
				JSON_UNESCAPED_UNICODE |
					JSON_UNESCAPED_SLASHES |
					JSON_THROW_ON_ERROR
			),

			'xml' => htmlspecialchars(
				$message,
				ENT_QUOTES |
					ENT_XML1 |
					ENT_SUBSTITUTE,
				'UTF-8'
			),

			default => htmlspecialchars(
				$message,
				ENT_QUOTES |
					ENT_SUBSTITUTE |
					ENT_HTML5,
				'UTF-8'
			)
		};

		return OTools::getTemplate(
			$template_path,
			'',
			[
				'status_code' => $status_code,
				'message' => $template_message
			]
		);
	}

	/**
	 * Initialize the response headers exposed to the middleware pipeline.
	 *
	 * Non-HTML responses receive the framework no-cache headers. Middleware
	 * phases may subsequently replace any of these headers through OMiddleware.
	 *
	 * @param string $type Expected response type.
	 *
	 * @return void
	 *
	 * @throws \InvalidArgumentException If a generated response header is invalid.
	 */
	private function prepareMiddlewareResponseHeaders(
		string $type
	): void {
		$type = $this->normalizeResponseType(
			$type
		);

		if ($type !== 'html') {
			OMiddleware::setHeader(
				'Cache-Control',
				'no-cache, must-revalidate'
			);
			OMiddleware::setHeader(
				'Expires',
				'Thu, 02 Jul 1981 03:00:00 GMT'
			);
		}

		OMiddleware::setHeader(
			'Content-Type',
			$this->return_types[$type]
		);
		OMiddleware::setHeader(
			'X-Powered-By',
			'Osumi Framework '
				. OTools::getVersion()
		);
	}

	/**
	 * Execute a middleware phase while recording its elapsed time.
	 *
	 * The same profiling path is used for ordinary and streamed responses.
	 * When profiling is disabled, the middleware pipeline remains unchanged.
	 *
	 * @param string $phase Middleware phase to execute.
	 * @param array<string, mixed> $data Initial middleware data.
	 *
	 * @return array{
	 *     stop: bool,
	 *     status_code?: int,
	 *     message?: string
	 * } Middleware phase result.
	 *
	 * @throws \InvalidArgumentException If the middleware phase or result is invalid.
	 * @throws \UnexpectedValueException If a middleware returns an invalid result.
	 */
	private function runProfiledMiddlewarePhase(
		string $phase,
		array $data
	): array {
		return $this->profiler->measure(
			'request.middleware.' . $phase,
			static fn(): array => OMiddleware::runPhase(
				$phase,
				$data
			)
		);
	}

	/**
	 * Execute the final middleware phase and handle a stop produced there.
	 *
	 * Stops raised during afterResponse cannot trigger another afterResponse pass.
	 * Instead, the remaining middlewares in the phase are skipped and the final
	 * body is replaced immediately with the corresponding middleware error
	 * response.
	 *
	 * @param array<string, mixed> $middleware_data Middleware phase input data.
	 * @param string $response_type Response type used to render a stop response.
	 *
	 * @return void
	 *
	 * @throws \JsonException If a JSON middleware error response cannot be encoded.
	 * @throws \InvalidArgumentException If middleware data contains an invalid value.
	 * @throws \UnexpectedValueException If a middleware returns an invalid result.
	 * @throws \RuntimeException If the middleware error template cannot be read.
	 */
	private function runAfterResponsePhase(
		array $middleware_data,
		string $response_type
	): void {
		$after_response_result = $this->runProfiledMiddlewarePhase(
			OMiddleware::PHASE_AFTER_RESPONSE,
			$middleware_data
		);

		if (!$after_response_result['stop']) {
			return;
		}

		OMiddleware::setFinalBody(
			$this->buildMiddlewareErrorBody(
				$response_type,
				$after_response_result['status_code'],
				$after_response_result['message']
			)
		);
	}

	/**
	 * Emit the HTTP status code and accumulated response headers.
	 *
	 * @return void
	 */
	private function emitResponseHeaders(): void {
		$status_code = OMiddleware::isError()
			? OMiddleware::getErrorStatusCode()
			: OMiddleware::getStatusCode();

		$this->setHttpStatus(
			$status_code
		);

		if (headers_sent()) {
			return;
		}

		http_response_code(
			$status_code
		);

		foreach (OMiddleware::getHeaders() as $name => $value) {
			header(
				$name . ': ' . $value,
				true
			);
		}
	}

	/**
	 * Emit a streamed HTTP response progressively.
	 *
	 * The stream is read using the configured chunk size so its complete contents
	 * are never loaded into PHP memory.
	 *
	 * @param OStreamResponse $stream_response Streamed response to emit.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException When the stream cannot be read completely.
	 */
	private function emitStreamResponse(
		OStreamResponse $stream_response
	): void {
		$this->emitResponseHeaders();

		$stream = $stream_response->getStream();
		$chunk_size = $stream_response->getChunkSize();

		while (!feof($stream)) {
			$chunk = fread(
				$stream,
				$chunk_size
			);

			if ($chunk === false) {
				throw new \RuntimeException(
					'Could not read streamed response.'
				);
			}

			if ($chunk === '') {
				if (feof($stream)) {
					break;
				}

				throw new \RuntimeException(
					'Streamed response returned no data before reaching EOF.'
				);
			}

			echo $chunk;
		}
	}

	/**
	 * Emit the final response accumulated by the middleware pipeline.
	 *
	 * @return void
	 */
	private function emitMiddlewareResponse(): void {
		$this->emitResponseHeaders();

		echo OMiddleware::getFinalBody();
	}

	/**
	 * Persist an optional profiler report without changing the HTTP response.
	 *
	 * Diagnostic output must never replace an application exception or response.
	 * Failures are reported to the PHP error log on a best-effort basis.
	 *
	 * @return void
	 */
	private function persistProfilerReport(): void {
		if (
			!$this->profiler->isEnabled() ||
			$this->config?->getProfilerOutput() !== 'file'
		) {
			return;
		}

		$measurement_count = count(
			$this->profiler->getMeasurements()
		);

		if (
			$measurement_count ===
			$this->profiler_last_persisted_measurement_count
		) {
			return;
		}

		$this->profiler_last_persisted_measurement_count =
			$measurement_count;

		try {
			if (OProfilerFileWriter::append(
				$this->profiler,
				$this->config->getDir('ofw_logs')
			)) {
				return;
			}
		} catch (Throwable) {
			// Diagnostic output must not affect the application response.
		}

		try {
			@error_log(
				'Osumi Framework: could not persist profiler report.'
			);
		} catch (Throwable) {
			// Preserve the original request result.
		}
	}

	/**
	 * Finalize profiler diagnostics during PHP shutdown.
	 *
	 * PHP does not execute pending finally blocks when exit is called.
	 * If only request.total remains active, it can safely be closed.
	 *
	 * Other unfinished spans are deliberately left incomplete rather than
	 * manufacturing a successful measurement.
	 *
	 * @return void
	 */
	private function persistProfilerAtShutdown(): void {
		if (
			!$this->profiler->isEnabled() ||
			$this->config?->getProfilerOutput() !== 'file'
		) {
			return;
		}

		try {
			$report = $this->profiler->getReport();

			if (
				!$report['complete'] &&
				$report['active_count'] === 1
			) {
				try {
					$this->profiler->stop('request.total');
				} catch (\LogicException) {
					// The remaining span is not request.total.
					// Do not close an unrelated measurement.
				}
			}

			if ($this->profiler->getReport()['complete']) {
				$this->persistProfilerReport();
			}
		} catch (Throwable) {
			// Shutdown diagnostics must not alter application termination.
		}
	}

	/**
	 * Close all active framework database connections when a database container
	 * is available.
	 *
	 * @return void
	 */
	private function closeDbConnections(): void {
		if ($this->db_container !== null) {
			$this->db_container->closeAllConnections();
		}
	}

	/**
	 * Configure and start a secure PHP session.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If a session configuration option cannot be changed
	 *                           or the session cannot be started.
	 */
	private function startSession(): void {
		$session_settings = [
			'session.use_cookies'      => '1',
			'session.use_only_cookies' => '1',
			'session.use_strict_mode'  => '1',
			'session.use_trans_sid'    => '0'
		];

		foreach ($session_settings as $key => $value) {
			if (ini_set($key, $value) === false) {
				throw new \RuntimeException(
					"Could not configure PHP session option '{$key}'."
				);
			}
		}

		if (!session_set_cookie_params([
			'lifetime' => 0,
			'path'     => $this->config->getCookiePath(),
			'domain'   => $this->config->getCookieUrl(),
			'secure'   => $this->config->getCookieSecure(),
			'httponly' => $this->config->getCookieHttpOnly(),
			'samesite' => $this->config->getCookieSameSite()
		])) {
			throw new \RuntimeException(
				'Could not configure PHP session cookie parameters.'
			);
		}

		if (!session_start()) {
			throw new \RuntimeException(
				'Could not start PHP session.'
			);
		}

		$this->session = new OSession();
	}

	/**
	 * Returns inline content (CSS and JS)
	 *
	 * @return string Inline content, if any
	 */
	private function renderInline(): string {
		$ret = '';
		// Add global CSS files
		if (count($this->config->getCssList())) {
			foreach ($this->config->getCssList() as $css) {
				$this->includes['inline_css'][] = $this->config->getDir('public') . 'css/' . $css . '.css';
			}
		}
		// Add global JS files
		if (count($this->config->getJsList())) {
			foreach ($this->config->getJsList() as $js) {
				$this->includes['inline_js'][] = $this->config->getDir('public') . 'js/' . $js . '.js';
			}
		}

		// Process inline CSS files
		if (count($this->includes['inline_css']) > 0) {
			foreach ($this->includes['inline_css'] as $css) {
				if (file_exists($css)) {
					$ret .= "<style>\n";
					$ret .= file_get_contents($css);
					$ret .= "</style>\n";
				} else {
					throw new Exception("No valid inline CSS file found: " . $css);
				}
			}
		}
		// Process inline JS files
		if (count($this->includes['inline_js']) > 0) {
			foreach ($this->includes['inline_js'] as $js) {
				if (file_exists($js)) {
					$ret .= "<script>\n";
					$ret .= file_get_contents($js);
					$ret .= "</script>\n";
				} else {
					throw new Exception("No valid inline JS file found for the component: " . $js);
				}
			}
		}

		return $ret;
	}

	/**
	 * Returns external content (CSS and JS)
	 *
	 * @return string External content, if any
	 */
	private function renderExternal(): string {
		$ret = '';
		// Add head elements defined in config
		if (count($this->config->getHeadElements())) {
			$ret .= $this->buildHeadElements($this->config->getHeadElements());
		}
		// Process CSS files
		if (count($this->includes['css']) > 0) {
			foreach ($this->includes['css'] as $css) {
				$ret .= "<link rel=\"stylesheet\" type=\"text/css\" href=\"" . $css . "\">\n";
			}
		}
		// Process JS files
		if (count($this->includes['js']) > 0) {
			foreach ($this->includes['js'] as $js) {
				$ret .= "<script src=\"" . $js . "\"></script>\n";
			}
		}

		return $ret;
	}

	/**
	 * Build HTML elements for the <head> from an array of definitions.
	 *
	 * Each element of the array must be another array with the keys:
	 * - 'item' => tag name (e.g. 'meta', 'link', 'script')
	 * - 'attributes' => associative array of attributes (e.g. ['rel'=>'icon','href'=>'...'])
	 *
	 * For 'script' tags a full opening and closing tag will be generated
	 * (<script ...></script>), while other tags will be self-closed (<meta ... />).
	 *
	 * @param array $items Array of element definitions
	 *
	 * @return string Concatenated elements separated by "\n"
	 */
	public function buildHeadElements(array $items): string {
		$ret = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$tag = isset($item['item']) ? strtolower((string)$item['item']) : '';
			if ($tag === '') {
				continue;
			}
			$attrs = isset($item['attributes']) && is_array($item['attributes']) ? $item['attributes'] : [];
			$parts = [];
			foreach ($attrs as $k => $v) {
				if ($v === true) {
					$parts[] = $k;
				} elseif ($v === false || is_null($v)) {
					continue;
				} else {
					$parts[] = $k . '="' . htmlspecialchars((string)$v, ENT_QUOTES) . '"';
				}
			}
			$attr_str = count($parts) ? ' ' . implode(' ', $parts) : '';
			if ($tag === 'script') {
				$ret[] = "<script" . $attr_str . "></script>";
			} else {
				$ret[] = "<" . $tag . $attr_str . " />";
			}
		}
		return implode("\n", $ret);
	}

	/**
	 * Sets the HTTP status.
	 *
	 * The status is also propagated to the middleware response state so the
	 * historical component API remains authoritative unless a later middleware
	 * explicitly overrides it.
	 *
	 * @param int $http_status HTTP status number.
	 *
	 * @return void
	 */
	public function setHttpStatus(int $http_status): void {
		$this->http_status = $http_status;

		if (
			$http_status >= 100 &&
			$http_status <= 599
		) {
			OMiddleware::setStatusCode(
				$http_status
			);
		}
	}

	/**
	 * Gets full HTTP status
	 *
	 * @return string Fullt HTTP status string
	 */
	public function getHttpStatus(): string {
		switch ($this->http_status) {
			case 200:
				return '200 OK';
				break;
			case 201:
				return '201 Created';
				break;
			case 400:
				return '400 Bad Request';
				break;
			case 401:
				return '401 Unauthorized';
				break;
			case 403:
				return '403 Forbidden';
				break;
			case 404:
				return '404 Not Found';
				break;
			case 405:
				return '405 Method Not Allowed';
				break;
			case 409:
				return '409 Conflict';
				break;
			case 500:
				return '500 Internal Server Error';
				break;
		}
		return '200 OK';
	}

	/**
	 * Handle an uncaught exception.
	 *
	 * Full exception details are logged whenever the framework logging system is
	 * already available. If the framework is only partially initialized, PHP's
	 * native error log is used as a fallback.
	 *
	 * Exception details are never exposed in an HTTP response.
	 *
	 * @param Throwable $ex Exception to handle.
	 *
	 * @return void
	 */
	public function errorHandler(Throwable $ex): void {
		$exception_details = (string) $ex;
		$logged = false;

		if (
			$this->config !== null &&
			$this->config->getLog('name') !== null
		) {
			try {
				$log = new OLog(
					get_class($this)
				);

				$logged = $log->error(
					$exception_details
				);
			} catch (Throwable) {
				// The framework may still be partially initialized.
			}
		}

		if (!$logged) {
			error_log(
				$exception_details
			);
		}

		$this->setHttpStatus(500);

		if (
			$this->config !== null &&
			$this->translate !== null
		) {
			try {
				OTools::showErrorPage(
					[],
					'500'
				);
			} catch (Throwable $handler_error) {
				error_log(
					(string) $handler_error
				);
			}
		}

		if (!headers_sent()) {
			http_response_code(500);

			header(
				'Content-Type: text/plain; charset=UTF-8'
			);
		}

		echo 'Internal Server Error';
	}
}
