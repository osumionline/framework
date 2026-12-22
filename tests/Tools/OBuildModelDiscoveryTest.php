<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\Tests\Tools;

use Closure;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\Tests\Support\TemporaryProject;
use Osumi\OsumiFramework\Tools\OBuild;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Check model discovery without reading or changing application databases.
 */
final class OBuildModelDiscoveryTest extends TestCase {
    private TemporaryProject $project;
    private Closure $loader;
    private bool $had_core;
    private mixed $original_core;

    /**
     * Create an isolated model directory and a temporary application autoloader.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->original_core = $GLOBALS['core'] ?? null;

        $GLOBALS['core'] = (object) [
            'config' => new OConfig($this->project->getBasePath())
        ];

        $directory = $this->project->getPath('src/Model');

        if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException(
                'Could not create temporary model directory.'
            );
        }

        $this->loader = static function (string $class) use ($directory): void {
            $prefix = 'Osumi\\OsumiFramework\\App\\Model\\';

            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $relative = substr($class, strlen($prefix));

            $file = $directory
                . '/'
                . str_replace('\\', '/', $relative)
                . '.php';

            if (is_file($file)) {
                require_once $file;
            }
        };

        spl_autoload_register($this->loader);
    }

    /**
     * Restore the global core and remove all temporary files.
     *
     * @return void
     */
    protected function tearDown(): void {
        spl_autoload_unregister($this->loader);

        if ($this->had_core) {
            $GLOBALS['core'] = $this->original_core;
        } else {
            unset($GLOBALS['core']);
        }

        $this->project->remove();

        parent::tearDown();
    }

    /**
     * Find flat and namespaced models, including same short names.
     *
     * @return void
     */
    public function testDiscoversNestedAndFlatModelsInStableOrder(): void {
        $this->writeModel('LegacyModel.php', null);
        $this->writeModel('Beta/Record.php', 'beta_records');
        $this->writeModel('Alpha/Record.php', 'alpha_records');

        $models = OBuild::getModelList();

        self::assertSame([
            'Osumi\\OsumiFramework\\App\\Model\\Alpha\\Record',
            'Osumi\\OsumiFramework\\App\\Model\\Beta\\Record',
            'Osumi\\OsumiFramework\\App\\Model\\LegacyModel'
        ], array_map(
            static fn(OModel $model): string => $model::class,
            $models
        ));

        self::assertSame([
            'alpha_records',
            'beta_records',
            'legacy_model'
        ], array_map(
            static fn(OModel $model): string => $model->getModel()['table_name'],
            $models
        ));
    }

    /**
     * Ignore documentation files, unsafe file names and unrelated PHP classes.
     *
     * @return void
     */
    public function testIgnoresNonModelAndNonPhpFiles(): void {
        $this->writeModel('SampleModel.php', 'sample_models');

        $this->writeFile('README.txt', 'not PHP');

        $this->writeFile(
            'bad-name.php',
            "<?php throw new \\RuntimeException('Do not load');"
        );

        $this->writeFile('Support/Helper.php', <<<'PHP_HELPER'
<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Model\Support;

final class Helper {}
PHP_HELPER);

        $models = OBuild::getModelList();

        self::assertCount(1, $models);

        self::assertSame(
            'sample_models',
            $models[0]->getModel()['table_name']
        );
    }

    /**
     * Do not silently omit a PHP file whose conventional class is missing.
     *
     * @return void
     */
    public function testMissingExpectedModelClassIsAnError(): void {
        $this->writeFile('Broken.php', <<<'PHP_BROKEN'
<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Model;

final class DifferentClass {}
PHP_BROKEN);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage(
            "does not declare expected class 'Osumi\\OsumiFramework\\App\\Model\\Broken'"
        );

        OBuild::getModelList();
    }

    /**
     * Ignore abstract base model classes, which cannot be instantiated.
     *
     * @return void
     */
    public function testIgnoresAbstractModels(): void {
        $this->writeFile('AbstractRecord.php', <<<'PHP_ABSTRACT'
<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Model;

use Osumi\OsumiFramework\ORM\OModel;

abstract class AbstractRecord extends OModel {}
PHP_ABSTRACT);

        self::assertSame([], OBuild::getModelList());
    }

    /**
     * Preserve the historical empty-list result when no model directory exists.
     *
     * @return void
     */
    public function testMissingDirectoryReturnsEmptyModelList(): void {
        $directory = $this->project->getPath('src/Model');

        self::assertTrue(rmdir($directory));
        self::assertSame([], OBuild::getModelList());
    }

    /**
     * Write a standalone ORM model with optional explicit table mapping.
     *
     * @param string $relative_path PHP path relative to src/Model.
     * @param string|null $table Explicit table name, or null for the legacy default.
     *
     * @return void
     */
    private function writeModel(
        string $relative_path,
        ?string $table
    ): void {
        $relative_dir = dirname($relative_path);
        $namespace = 'Osumi\\OsumiFramework\\App\\Model';

        if ($relative_dir !== '.') {
            $namespace .= '\\' . str_replace('/', '\\', $relative_dir);
        }

        $class = substr(basename($relative_path), 0, -4);

        $override = $table === null ? '' : sprintf(<<<'PHP_OVERRIDE'
    /**
     * Resolve the table name.
     *
     * @return string Effective table name.
     */
    protected static function getTableName(): string {
        return %s;
    }
PHP_OVERRIDE, var_export($table, true));

        $code = strtr(<<<'PHP_MODEL'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;

final class {{CLASS}} extends OModel {
    #[OPK]
    public ?int $id = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

{{OVERRIDE}}
}
PHP_MODEL, [
            '{{NAMESPACE}}' => $namespace,
            '{{CLASS}}' => $class,
            '{{OVERRIDE}}' => $override
        ]);

        $this->writeFile($relative_path, $code);
    }

    /**
     * Write a file within the isolated model directory.
     *
     * @param string $relative_path Relative file path.
     * @param string $content File contents.
     *
     * @return void
     */
    private function writeFile(
        string $relative_path,
        string $content
    ): void {
        $path = $this->project->getPath(
            'src/Model/' . $relative_path
        );

        $directory = dirname($path);

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0755, true)
        ) {
            throw new RuntimeException(
                "Could not create directory '{$directory}'."
            );
        }

        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException(
                "Could not write model fixture '{$path}'."
            );
        }
    }
}