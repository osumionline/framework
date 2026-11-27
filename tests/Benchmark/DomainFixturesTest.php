<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Benchmark;

use Osumi\OsumiFramework\Benchmarks\Fixtures\BenchmarkDTO;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Tests\Fixtures\Component\BasicComponent;
use Osumi\OsumiFramework\Tests\Fixtures\ORM\ExampleModel;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Web\ORequest;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/benchmarks/Fixtures/BenchmarkDTO.php';

final class DomainFixturesTest extends TestCase {
    private TemporaryProject $project;
    private bool $previous_core_exists;
    private mixed $previous_core;

    /**
     * Provide a disposable component logging configuration.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->previous_core_exists = array_key_exists('core', $GLOBALS);
        $this->previous_core = $GLOBALS['core'] ?? null;
        $this->project = new TemporaryProject();

        $config = new OConfig($this->project->getBasePath());
        $config->setLog('name', 'domain-test');
        $GLOBALS['core'] = (object) ['config' => $config];
    }

    /**
     * Restore the global core and delete temporary files.
     *
     * @return void
     */
    protected function tearDown(): void {
        if ($this->previous_core_exists) {
            $GLOBALS['core'] = $this->previous_core;
        } else {
            unset($GLOBALS['core']);
        }

        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Verify typed DTO fields, validation, and header-based values.
     *
     * @return void
     */
    public function testDtoFixtureProcessesValues(): void {
        $dto = new BenchmarkDTO(new ORequest([
            'method' => 'POST',
            'headers' => ['X-Request-ID' => 'benchmark-001'],
            'params' => [
                'id' => '42',
                'name' => 'Benchmark',
                'active' => 'true',
                'price' => '12.5',
                'note' => 'present'
            ]
        ]));

        self::assertTrue($dto->isValid());
        self::assertSame(42, $dto->id);
        self::assertSame('Benchmark', $dto->name);
        self::assertTrue($dto->active);
        self::assertSame(12.5, $dto->price);
        self::assertSame('benchmark-001', $dto->request_id);
    }

    /**
     * Verify model creation and hydration do not require a database.
     *
     * @return void
     */
    public function testOrmFixtureHydratesWithoutDatabase(): void {
        $values = [
            'id' => '42',
            'name' => 'Benchmark',
            'active' => 'true',
            'price' => '12.5',
            'category_id' => '5'
        ];

        $created = ExampleModel::create($values);
        $hydrated = ExampleModel::from($values);

        self::assertSame(42, $created->id);
        self::assertTrue($created->isNewRecordForTest());
        self::assertFalse($hydrated->isNewRecordForTest());
        self::assertSame(5, $hydrated->category_id);
    }

    /**
     * Verify component construction and rendering work with the test template.
     *
     * @return void
     */
    public function testComponentFixtureRenders(): void {
        $component = new BasicComponent([
            'name' => 'Benchmark',
            'text' => 'hello world',
            'json_text' => 'A "quote"',
            'enabled' => true,
            'item' => (object) ['title' => 'Book']
        ]);

        $rendered = $component->render();

        self::assertIsString($rendered);
        self::assertStringContainsString('Benchmark', $rendered);
        self::assertStringContainsString('Book', $rendered);
        self::assertStringContainsString('|true|', $rendered);
    }
}
