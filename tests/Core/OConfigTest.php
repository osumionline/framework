<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Core;

use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OConfigTest extends TestCase {
	private TemporaryProject $project;

	/**
	 * Create a temporary project before every test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->project = new TemporaryProject();
	}

	/**
	 * Remove the temporary project after every test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->project->remove();

		parent::tearDown();
	}

	/**
	 * Test framework configuration defaults.
	 *
	 * @return void
	 */
	public function testDefaultsAreLoaded(): void {
		$config = new OConfig($this->project->getBasePath());

		self::assertSame('Europe/Madrid', $config->getTimezone());

		self::assertSame('', $config->getMailingFrom());

		self::assertSame('DEBUG', $config->getLog('level'));

		self::assertSame(50, $config->getLog('max_file_size'));

		self::assertSame(3, $config->getLog('max_num_files'));
	}

	/**
	 * Test that environment configuration overrides base configuration.
	 *
	 * @return void
	 */
	public function testEnvironmentOverridesBaseConfiguration(): void {
		$this->project->writeConfig([
			'name' => 'Base',
			'environment' => 'test',
			'timezone' => 'Europe/Madrid',
			'mailing_from' => 'Base Sender <base@example.test>',
			'base_url' => 'https://base.example.test',
			'log_level' => 'DEBUG',
			'log' => [
				'name' => 'base-log',
				'max_file_size' => 5,
				'max_num_files' => 3
			],
			'error_pages' => [
				'404' => '/base-404'
			]
		]);

		$this->project->writeConfig(
			[
				'timezone' => 'UTC',
				'mailing_from' => 'Environment Sender <environment@example.test>',
				'base_url' => 'https://environment.example.test',
				'log_level' => 'ERROR',
				'log' => [
					'name' => 'environment-log',
					'max_file_size' => 2,
					'max_num_files' => 1
				],
				'error_pages' => [
					'500' => '/environment-500'
				]
			],
			'test'
		);

		$config = new OConfig($this->project->getBasePath());

		self::assertSame('UTC', $config->getTimezone());

		self::assertSame('Environment Sender <environment@example.test>', $config->getMailingFrom());

		self::assertSame('https://environment.example.test', $config->getUrl('base'));

		self::assertSame('ERROR', $config->getLog('level'));

		self::assertSame('environment-log', $config->getLog('name'));

		self::assertSame(2, $config->getLog('max_file_size'));

		self::assertSame(1, $config->getLog('max_num_files'));

		self::assertSame('/base-404', $config->getErrorPage('404'));

		self::assertSame('/environment-500', $config->getErrorPage('500'));
	}

	/**
	 * Test that invalid timezone identifiers are rejected.
	 *
	 * @return void
	 */
	public function testInvalidTimezoneIsRejected(): void {
		$config = new OConfig($this->project->getBasePath());

		$this->expectException(\InvalidArgumentException::class);

		$config->setTimezone('Invalid/Timezone');
	}

	/**
	 * Test invalid logging configuration values.
	 *
	 * @param string $key Logging configuration key.
	 * @param string|int $value Invalid value.
	 *
	 * @return void
	 */
	#[DataProvider('invalidLogConfigurationProvider')]
	public function testInvalidLogConfigurationIsRejected(string $key, string|int $value): void {
		$config = new OConfig($this->project->getBasePath());

		$this->expectException(\InvalidArgumentException::class);

		$config->setLog($key, $value);
	}

	/**
	 * Provide invalid logging configuration values.
	 *
	 * @return array<string, array{string, string|int}> Invalid values.
	 */
	public static function invalidLogConfigurationProvider(): array {
		return [
			'invalid level' => ['level', 'WARN'],
			'empty name' => ['name', ''],
			'unsafe name' => ['name', '../application'],
			'zero file size' => ['max_file_size', 0],
			'negative file count' => ['max_num_files', -1]
		];
	}

	/**
	 * Verify that ORM result caching remains enabled by default.
	 *
	 * @return void
	 */
	public function testOrmResultsCacheIsEnabledByDefault(): void {
		$config = new OConfig($this->project->getBasePath());

		self::assertTrue($config->getOrmResultsCacheEnabled());
	}

	/**
	 * Verify that ORM result caching can be disabled through
	 * application configuration.
	 *
	 * @return void
	 */
	public function testOrmResultsCacheCanBeDisabled(): void {
		$this->project->writeConfig([
			'orm' => [
				'timestamp_precision' => 3,
				'results_cache_enabled' => false
			]
		]);

		$config = new OConfig($this->project->getBasePath());

		self::assertFalse($config->getOrmResultsCacheEnabled());

		self::assertSame(3, $config->getOrmTimestampPrecision());
	}

	/**
	 * Verify environment-specific result cache configuration without
	 * overwriting unrelated ORM settings.
	 *
	 * @return void
	 */
	public function testOrmResultsCacheEnvironmentOverride(): void {
		$this->project->writeConfig([
			'environment' => 'test',
			'orm' => [
				'timestamp_precision' => 6,
				'results_cache_enabled' => true
			]
		]);

		$this->project->writeConfig(
			[
				'orm' => [
					'results_cache_enabled' => false
				]
			],
			'test'
		);

		$config = new OConfig($this->project->getBasePath());

		self::assertFalse($config->getOrmResultsCacheEnabled());

		self::assertSame(6, $config->getOrmTimestampPrecision());
	}

	/**
	 * Verify that result cache configuration rejects
	 * non-boolean values.
	 *
	 * @param mixed $value Invalid configuration value.
	 *
	 * @return void
	 */
	#[DataProvider('invalidOrmResultsCacheProvider')]
	public function testInvalidOrmResultsCacheConfigurationIsRejected(mixed $value): void {
		$this->project->writeConfig([
			'orm' => [
				'results_cache_enabled' => $value
			]
		]);

		$this->expectException(\InvalidArgumentException::class);

		new OConfig($this->project->getBasePath());
	}

	/**
	 * Provide invalid result cache configuration values.
	 *
	 * @return array<string, array{mixed}> Invalid values.
	 */
	public static function invalidOrmResultsCacheProvider(): array {
		return [
			'zero' => [0],
			'one' => [1],
			'decimal' => [1.5],
			'string true' => ['true'],
			'string false' => ['false'],
			'empty string' => [''],
			'null' => [null],
			'array' => [[]]
		];
	}

	/**
	 * Verify the default result cache budgets.
	 *
	 * @return void
	 */
	public function testOrmResultsCacheDefaultLimits(): void {
		$config = new OConfig($this->project->getBasePath());

		self::assertSame(128, $config->getOrmResultsCacheMaxEntries());

		self::assertSame(65536, $config->getOrmResultsCacheMaxEntryBytes());
	}

	/**
	 * Verify that environment configuration can override
	 * cache limits without replacing unrelated ORM settings.
	 *
	 * @return void
	 */
	public function testOrmResultsCacheLimitEnvironmentOverrides(): void {
		$this->project->writeConfig([
			'environment' => 'test',
			'orm' => [
				'timestamp_precision' => 3,
				'results_cache_enabled' => false,
				'results_cache_max_entries' => 256,
				'results_cache_max_entry_bytes' => 32768
			]
		]);

		$this->project->writeConfig(
			[
				'orm' => [
					'results_cache_max_entries' => 32
				]
			],
			'test'
		);

		$config = new OConfig($this->project->getBasePath());

		self::assertSame(32, $config->getOrmResultsCacheMaxEntries());

		self::assertSame(32768, $config->getOrmResultsCacheMaxEntryBytes());

		self::assertFalse($config->getOrmResultsCacheEnabled());

		self::assertSame(3, $config->getOrmTimestampPrecision());
	}

	/**
	 * Verify that invalid result cache budgets are rejected.
	 *
	 * @param string $key ORM configuration key.
	 * @param mixed $value Invalid value.
	 *
	 * @return void
	 */
	#[DataProvider('invalidOrmCacheLimitProvider')]
	public function testInvalidOrmCacheLimitsAreRejected(string $key, mixed $value): void {
		$this->project->writeConfig([
			'orm' => [
				$key => $value
			]
		]);

		$this->expectException(\InvalidArgumentException::class);

		new OConfig($this->project->getBasePath());
	}

	/**
	 * Provide invalid result cache budget values.
	 *
	 * @return array<string, array{string, mixed}> Invalid values.
	 */
	public static function invalidOrmCacheLimitProvider(): array {
		$cases = [];

		foreach (['results_cache_max_entries', 'results_cache_max_entry_bytes'] as $key) {
			foreach (
				[
					'zero' => 0,
					'negative' => -1,
					'string' => '128',
					'decimal' => 1.5,
					'boolean' => true,
					'null' => null
				]
				as $name => $value
			) {
				$cases[$key . ' ' . $name] = [$key, $value];
			}
		}

		return $cases;
	}

	/**
	 * Verify that automatic database reconnection is enabled
	 * by default for existing applications.
	 */
	public function testDBAutoReconnectIsEnabledByDefault(): void {
		$config = new OConfig($this->project->getBasePath());

		self::assertTrue($config->getDBAutoReconnect());

		$this->project->writeConfig([
			'db' => [
				'host' => 'localhost',
				'name' => 'example-database'
			]
		]);

		$config = new OConfig($this->project->getBasePath());

		self::assertTrue($config->getDBAutoReconnect());

		self::assertSame('localhost', $config->getDB('host'));

		self::assertSame('example-database', $config->getDB('name'));
	}

	/**
	 * Provide supported automatic reconnection policies.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function dbAutoReconnectPolicyProvider(): array {
		return [
			'enabled' => [true],
			'disabled' => [false]
		];
	}

	/**
	 * Verify that automatic reconnection can be explicitly
	 * enabled or disabled through application configuration.
	 */
	#[DataProvider('dbAutoReconnectPolicyProvider')]
	public function testDBAutoReconnectCanBeConfigured(bool $enabled): void {
		$this->project->writeConfig([
			'db' => [
				'driver' => 'mysql',
				'host' => 'localhost',
				'name' => 'example-database',
				'charset' => 'utf8mb4',
				'auto_reconnect' => $enabled
			]
		]);

		$config = new OConfig($this->project->getBasePath());

		self::assertSame($enabled, $config->getDBAutoReconnect());

		self::assertSame('mysql', $config->getDB('driver'));
		self::assertSame('localhost', $config->getDB('host'));
		self::assertSame('example-database', $config->getDB('name'));
		self::assertSame('utf8mb4', $config->getDB('charset'));
	}

	/**
	 * Verify that the automatic reconnection policy can be
	 * changed programmatically.
	 */
	public function testDBAutoReconnectCanBeChangedProgrammatically(): void {
		$config = new OConfig($this->project->getBasePath());

		$config->setDBAutoReconnect(false);

		self::assertFalse($config->getDBAutoReconnect());

		$config->setDBAutoReconnect(true);

		self::assertTrue($config->getDBAutoReconnect());
	}

	/**
	 * Provide base and environment automatic reconnection policies.
	 *
	 * A null environment value represents an omitted setting.
	 *
	 * @return array<string, array{bool, bool|null, bool}>
	 */
	public static function dbAutoReconnectEnvironmentProvider(): array {
		return [
			'environment enables reconnection' => [false, true, true],
			'environment disables reconnection' => [true, false, false],
			'environment inherits enabled policy' => [true, null, true],
			'environment inherits disabled policy' => [false, null, false]
		];
	}

	/**
	 * Verify that environment configuration overrides or
	 * inherits the automatic reconnection policy.
	 */
	#[DataProvider('dbAutoReconnectEnvironmentProvider')]
	public function testDBAutoReconnectEnvironmentConfiguration(
		bool $base_policy,
		?bool $environment_policy,
		bool $expected_policy
	): void {
		$this->project->writeConfig([
			'environment' => 'test',
			'db' => [
				'driver' => 'mysql',
				'host' => 'localhost',
				'name' => 'base-database',
				'auto_reconnect' => $base_policy
			]
		]);

		$environment_db = [
			'name' => 'test-database'
		];

		if ($environment_policy !== null) {
			$environment_db['auto_reconnect'] = $environment_policy;
		}

		$this->project->writeConfig(['db' => $environment_db], 'test');

		$config = new OConfig($this->project->getBasePath());

		self::assertSame($expected_policy, $config->getDBAutoReconnect());

		self::assertSame('mysql', $config->getDB('driver'));
		self::assertSame('localhost', $config->getDB('host'));
		self::assertSame('test-database', $config->getDB('name'));
	}

	/**
	 * Provide invalid automatic reconnection configuration values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function invalidDBAutoReconnectProvider(): array {
		return [
			'zero' => [0],
			'one' => [1],
			'decimal' => [1.5],
			'string true' => ['true'],
			'string false' => ['false'],
			'empty string' => [''],
			'null' => [null],
			'array' => [[]],
			'object' => [new \stdClass()]
		];
	}

	/**
	 * Verify that automatic reconnection configuration
	 * accepts boolean values only.
	 */
	#[DataProvider('invalidDBAutoReconnectProvider')]
	public function testInvalidDBAutoReconnectConfigurationIsRejected(mixed $value): void {
		$this->project->writeConfig([
			'db' => [
				'auto_reconnect' => $value
			]
		]);

		$this->expectException(\InvalidArgumentException::class);

		$this->expectExceptionMessage("Configuration field 'db.auto_reconnect' must be a boolean.");

		new OConfig($this->project->getBasePath());
	}

	/**
	 * Verify that invalid environment reconnection settings
	 * are rejected instead of falling back to the base policy.
	 */
	#[DataProvider('invalidDBAutoReconnectProvider')]
	public function testInvalidDBAutoReconnectEnvironmentIsRejected(mixed $value): void {
		$this->project->writeConfig([
			'environment' => 'test',
			'db' => [
				'auto_reconnect' => true
			]
		]);

		$this->project->writeConfig(
			[
				'db' => [
					'auto_reconnect' => $value
				]
			],
			'test'
		);

		$this->expectException(\InvalidArgumentException::class);

		$this->expectExceptionMessage("Configuration field 'db.auto_reconnect' must be a boolean.");

		new OConfig($this->project->getBasePath());
	}
}
