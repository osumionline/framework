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
 * Validate deterministic CLI model resolution and generated namespaces.
 */
final class OBuildModelResolutionTest extends TestCase {
    private TemporaryProject $project;
    private Closure $loader;
    private bool $had_core;
    private mixed $original_core;

    /**
     * Install an isolated project and application-model autoloader.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->project = new TemporaryProject();
        $this->had_core = array_key_exists('core', $GLOBALS);
        $this->original_core = $GLOBALS['core'] ?? null;

        $config = new OConfig($this->project->getBasePath());
        $config->setDir(
            'ofw_template',
            dirname(__DIR__, 2) . '/src/Assets/template/'
        );

        $GLOBALS['core'] = (object) ['config' => $config];

        $root = $this->project->getPath('src/Model');

        if (!mkdir($root, 0755, true) && !is_dir($root)) {
            throw new RuntimeException(
                'Could not create temporary model directory.'
            );
        }

        $this->loader = static function (string $class) use ($root): void {
            $prefix = 'Osumi\\OsumiFramework\\App\\Model\\';

            if (!str_starts_with($class, $prefix)) {
                return;
            }

            $path = $root . '/' . str_replace(
                '\\',
                '/',
                substr($class, strlen($prefix))
            ) . '.php';

            if (is_file($path)) {
                require_once $path;
            }
        };

        spl_autoload_register($this->loader);
    }

    /**
     * Restore the original globals and delete the temporary project.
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
     * Preserve unqualified references for uniquely named legacy models.
     *
     * @return void
     */
    public function testUniqueShortNameResolves(): void {
        $this->writeModel(
            'ResolverUnique.php',
            'resolver_unique'
        );

        $model = OBuild::resolveModel('ResolverUnique');

        self::assertInstanceOf(OModel::class, $model);
        self::assertSame(
            'resolver_unique',
            $model->getModel()['table_name']
        );
    }

    /**
     * Resolve nested models using slashes, backslashes, or an FQCN.
     *
     * @return void
     */
    public function testQualifiedReferencesResolve(): void {
        $this->writeModel(
            'ResolverNested/NestedEntry.php',
            'nested_entries'
        );

        foreach (
            [
                'ResolverNested/NestedEntry',
                'ResolverNested\\NestedEntry',
                '\\Osumi\\OsumiFramework\\App\\Model\\ResolverNested\\NestedEntry'
            ] as $reference
        ) {
            $model = OBuild::resolveModel($reference);

            self::assertInstanceOf(OModel::class, $model);
            self::assertSame(
                'nested_entries',
                $model->getModel()['table_name']
            );
        }
    }

    /**
     * Refuse to guess when two models share the same short class name.
     *
     * @return void
     */
    public function testAmbiguousShortNameIsRejected(): void {
        $this->writeModel(
            'ResolverFirst/SharedRecord.php',
            'first_records'
        );

        $this->writeModel(
            'ResolverSecond/SharedRecord.php',
            'second_records'
        );

        self::assertSame(
            'first_records',
            OBuild::resolveModel(
                'ResolverFirst/SharedRecord'
            )?->getModel()['table_name']
        );

        self::assertSame(
            'second_records',
            OBuild::resolveModel(
                'ResolverSecond/SharedRecord'
            )?->getModel()['table_name']
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'ResolverFirst/SharedRecord, ResolverSecond/SharedRecord'
        );

        OBuild::resolveModel('SharedRecord');
    }

    /**
     * Return null for a model that is not present.
     *
     * @return void
     */
    public function testMissingModelReturnsNull(): void {
        self::assertNull(
            OBuild::resolveModel('UnknownModel')
        );
    }

    /**
     * Reject unsafe or malformed model references.
     *
     * @return void
     */
    public function testInvalidModelReferencesAreRejected(): void {
        foreach (
            [
                '',
                '../Model',
                'A//B',
                'Bad-Name',
                'Model.php'
            ] as $name
        ) {
            try {
                OBuild::resolveModel($name);
                self::fail(
                    "Expected invalid model reference '{$name}'."
                );
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString(
                    'Invalid model reference',
                    $exception->getMessage()
                );
            }
        }
    }

    /**
     * Check generated namespaced components and template imports.
     *
     * @return void
     */
    public function testComponentTemplatesRespectModelNamespace(): void {
        $this->writeModel(
            'ResolverInventory/Product.php',
            'resolver_products'
        );

        $model = OBuild::resolveModel(
            'ResolverInventory/Product'
        );

        self::assertInstanceOf(OModel::class, $model);

        $components = $this->project->getPath(
            'src/Component/Model/ResolverInventory'
        );

        $values = [
            'model_name' => 'Product',
            'model_name_lower' => 'product',
            'model_path_namespace' => 'ResolverInventory\\Product',
            'model_class' => $model::class,
            'model' => $model->getModel(),
            'list_name' => 'ProductListComponent',
            'list_folder' => $components . '/ProductList/',
            'list_file' => 'ProductListComponent.php',
            'list_template_file' => 'ProductListTemplate.php',
            'component_folder' => $components . '/Product/',
            'component_file' => 'ProductComponent.php',
            'component_template_file' => 'ProductTemplate.php'
        ];

        self::assertSame(
            'ok',
            OBuild::addModelComponent($values)
        );

        $source = file_get_contents(
            $values['component_folder']
                . $values['component_file']
        );

        self::assertIsString($source);
        self::assertStringContainsString(
            'namespace Osumi\\OsumiFramework\\App\\Component\\Model\\ResolverInventory\\Product;',
            $source
        );
        self::assertStringContainsString(
            'use Osumi\\OsumiFramework\\App\\Model\\ResolverInventory\\Product;',
            $source
        );

        $list_source = file_get_contents(
            $values['list_folder'] . $values['list_file']
        );

        self::assertIsString($list_source);
        self::assertStringContainsString(
            'namespace Osumi\\OsumiFramework\\App\\Component\\Model\\ResolverInventory\\ProductList;',
            $list_source
        );

        $template = file_get_contents(
            $values['list_folder']
                . $values['list_template_file']
        );

        self::assertIsString($template);
        self::assertStringContainsString(
            'use Osumi\\OsumiFramework\\App\\Component\\Model\\ResolverInventory\\Product\\ProductComponent;',
            $template
        );

        $component_template = file_get_contents(
            $values['component_folder']
                . $values['component_template_file']
        );

        self::assertIsString($component_template);

        self::assertStringContainsString(
            '{{ product.name | string }}',
            $component_template
        );

        self::assertStringContainsString(
            '{{ product.quantity | number }}',
            $component_template
        );

        self::assertStringContainsString(
            '{{ product.id | plain }}',
            $component_template
        );

        self::assertStringContainsString(
            '{{ product.large_value | plain }}',
            $component_template
        );

        self::assertStringContainsString(
            '{{ product.double_value | number }}',
            $component_template
        );

        self::assertStringContainsString(
            '{{ product.balance | plain }}',
            $component_template
        );

        self::assertStringContainsString(
            '"doubleValue": {{ product.double_value | number }},',
            $component_template
        );

        self::assertStringContainsString(
            '"balance": {{ product.balance | plain }},',
            $component_template
        );

        self::assertStringNotContainsString(
            '"updatedAt": {{ product.updated_at | date }},',
            $component_template
        );
    }

    /**
     * Write a unique model fixture into the temporary project.
     *
     * @param string $relative_path Relative model PHP file path.
     * @param string $table_name Explicit physical table name.
     * @return void
     */
    private function writeModel(
        string $relative_path,
        string $table_name
    ): void {
        $parts = explode(
            '/',
            substr($relative_path, 0, -4)
        );

        $class = array_pop($parts);
        $namespace = 'Osumi\\OsumiFramework\\App\\Model';

        if ($parts !== []) {
            $namespace .= '\\' . implode('\\', $parts);
        }

        $php = strtr(<<<'PHP_MODEL'
<?php

declare(strict_types=1);

namespace {{NAMESPACE}};

use Osumi\OsumiFramework\ORM\OCreatedAt;
use Osumi\OsumiFramework\ORM\OModel;
use Osumi\OsumiFramework\ORM\OPK;
use Osumi\OsumiFramework\ORM\OUpdatedAt;
use Osumi\OsumiFramework\ORM\OField;

final class {{CLASS}} extends OModel {
    #[OPK(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?string $id = null;

    #[OField(max: 100)]
    public ?string $name = null;

    #[OField]
    public ?int $quantity = null;

    #[OField(
        type: OField::BIGINT,
        unsigned: true
    )]
    public ?string $large_value = null;

    #[OField(
        type: OField::DOUBLE,
        unsigned: true
    )]
    public ?float $double_value = null;

    #[OField(
        type: OField::DECIMAL,
        precision: 24,
        scale: 4,
        unsigned: true
    )]
    public ?string $balance = null;

    #[OCreatedAt]
    public ?string $created_at = null;

    #[OUpdatedAt]
    public ?string $updated_at = null;

    /**
     * Resolve the table for this test model.
     *
     * @return string Effective table name.
     */
    protected static function getTableName(): string {
        return {{TABLE}};
    }
}
PHP_MODEL, [
            '{{NAMESPACE}}' => $namespace,
            '{{CLASS}}' => $class,
            '{{TABLE}}' => var_export($table_name, true)
        ]);

        $path = $this->project->getPath(
            'src/Model/' . $relative_path
        );

        $directory = dirname($path);

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0755, true)
        ) {
            throw new RuntimeException(
                "Could not create '{$directory}'."
            );
        }

        if (file_put_contents($path, $php) === false) {
            throw new RuntimeException(
                "Could not create model fixture '{$path}'."
            );
        }
    }
}
