<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\DTO;

use InvalidArgumentException;
use Osumi\OsumiFramework\DTO\ODTO;
use Osumi\OsumiFramework\DTO\ODTOField;
use Osumi\OsumiFramework\DTO\ODTOMetadataCompiler;
use Osumi\OsumiFramework\DTO\ODTOMetadataFileStore;
use Osumi\OsumiFramework\DTO\ODTOMetadataReader;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class FileStoreUserDTO extends ODTO {
    #[ODTOField(required: true)]
    public ?int $id = null;

    #[ODTOField(header: 'X-Token')]
    public ?string $token = null;
}

final class FileStoreOtherDTO extends ODTO {
    #[ODTOField]
    public ?bool $active = null;
}

final class FileStoreInvalidDTO extends ODTO {
    #[ODTOField]
    public int $id = 0;
}

final class ODTOMetadataFileStoreTest extends TestCase {
    private TemporaryProject $project;
    private string $cache_dir;

    /**
     * Create an isolated directory outside any publicly served tree.
     *
     * @return void
     *
     * @throws RuntimeException If the directory cannot be created.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->project = new TemporaryProject();
        $this->cache_dir = $this->project->getPath('ofw/cache');

        if (!mkdir($this->cache_dir, 0755, true) && !is_dir($this->cache_dir)) {
            throw new RuntimeException('Unable to create the test DTO metadata directory.');
        }
    }

    /**
     * Remove files created by the tests.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->project->remove();
        parent::tearDown();
    }

    /**
     * Create a correctly named file returning the requested test payload.
     *
     * @param array<string, mixed> $catalog Deliberately valid or invalid payload.
     *
     * @return string Absolute path of the test compiled file.
     *
     * @throws RuntimeException If the fixture cannot be written.
     */
    private function writeTestCatalog(array $catalog): string {
        $source = "<?php\n\ndeclare(strict_types=1);\n\nreturn "
            . var_export($catalog, true) . ";\n";
        $filename = 'dto-metadata-v1-' . hash('sha256', $source) . '.php';
        $path = $this->cache_dir . '/' . $filename;

        if (file_put_contents($path, $source) !== strlen($source)) {
            throw new RuntimeException('Unable to write the test compiled DTO metadata file.');
        }

        return $path;
    }

    /**
     * Publish and reload definitions without changing their field values.
     *
     * @return void
     */
    public function testPublishAndLoadValidMetadata(): void {
        $path = ODTOMetadataFileStore::publish(
            $this->cache_dir,
            [FileStoreUserDTO::class]
        );

        self::assertMatchesRegularExpression(
            '/dto-metadata-v1-[a-f0-9]{64}\.php$/D',
            $path
        );
        self::assertSame(
            ODTOMetadataCompiler::compile([FileStoreUserDTO::class]),
            file_get_contents($path)
        );

        $catalog = ODTOMetadataFileStore::load($path);
        self::assertSame(ODTOMetadataCompiler::FORMAT_VERSION, $catalog['format_version']);
        self::assertSame(
            ODTOMetadataReader::read(FileStoreUserDTO::class),
            $catalog['definitions'][FileStoreUserDTO::class]
        );
    }

    /**
     * The same definitions must produce one stable name and identical bytes.
     *
     * @return void
     */
    public function testPublishIsDeterministicAndIdempotent(): void {
        $a = ODTOMetadataFileStore::publish(
            $this->cache_dir,
            [FileStoreOtherDTO::class, FileStoreUserDTO::class]
        );
        $b = ODTOMetadataFileStore::publish(
            $this->cache_dir,
            [FileStoreUserDTO::class, FileStoreOtherDTO::class, FileStoreUserDTO::class]
        );

        self::assertSame($a, $b);
        self::assertCount(1, glob($this->cache_dir . '/dto-metadata-v1-*.php'));
        self::assertCount(2, ODTOMetadataFileStore::load($a)['definitions']);
    }

    /**
     * Keep an old immutable release when a different catalog is published.
     *
     * @return void
     */
    public function testDifferentDefinitionsPublishDistinctFiles(): void {
        $old = ODTOMetadataFileStore::publish($this->cache_dir, [FileStoreUserDTO::class]);
        $new = ODTOMetadataFileStore::publish(
            $this->cache_dir,
            [FileStoreUserDTO::class, FileStoreOtherDTO::class]
        );

        self::assertNotSame($old, $new);
        self::assertFileExists($old);
        self::assertFileExists($new);
        self::assertCount(1, ODTOMetadataFileStore::load($old)['definitions']);
        self::assertCount(2, ODTOMetadataFileStore::load($new)['definitions']);
    }

    /**
     * Reject a modified file before executing its PHP code.
     *
     * @return void
     */
    public function testRejectsTamperedSourceByHash(): void {
        $path = ODTOMetadataFileStore::publish($this->cache_dir, [FileStoreUserDTO::class]);
        self::assertNotFalse(file_put_contents($path, '<?php return [];'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integrity verification');
        ODTOMetadataFileStore::load($path);
    }

    /**
     * Reject a generated payload whose schema version is not supported.
     *
     * @return void
     */
    public function testRejectsIncompatibleCatalogVersion(): void {
        $path = $this->writeTestCatalog([
            'format_version' => 999,
            'definitions' => []
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('catalog format');
        ODTOMetadataFileStore::load($path);
    }

    /**
     * Reject incorrect field types despite a valid file digest.
     *
     * @return void
     */
    public function testRejectsInvalidCompiledField(): void {
        $definitions = ODTOMetadataReader::read(FileStoreUserDTO::class);
        $definitions[0]['type'] = 'object';
        $path = $this->writeTestCatalog([
            'format_version' => ODTOMetadataCompiler::FORMAT_VERSION,
            'definitions' => [FileStoreUserDTO::class => $definitions]
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('metadata field');
        ODTOMetadataFileStore::load($path);
    }

    /**
     * Fail compilation before publishing any invalid DTO definition.
     *
     * @return void
     */
    public function testInvalidDtoNeverPublishesAFile(): void {
        try {
            ODTOMetadataFileStore::publish($this->cache_dir, [FileStoreInvalidDTO::class]);
            self::fail('An invalid DTO definition should fail compilation.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('must be nullable', $exception->getMessage());
        }

        self::assertSame([], glob($this->cache_dir . '/*.php'));
    }

    /**
     * Avoid silently creating a cache directory in an unexpected location.
     *
     * @return void
     */
    public function testPublishRequiresExistingDirectory(): void {
        $directory = $this->project->getPath('missing/cache');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must exist and be writable');
        ODTOMetadataFileStore::publish($directory, [FileStoreUserDTO::class]);
    }

    /**
     * Accept only filenames in the content-addressed compiled format.
     *
     * @return void
     */
    public function testLoadRejectsUnknownFileNames(): void {
        $path = $this->cache_dir . '/dtos.php';
        self::assertNotFalse(file_put_contents($path, '<?php return [];'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('filename');
        ODTOMetadataFileStore::load($path);
    }
}
