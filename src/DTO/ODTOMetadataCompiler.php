<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\DTO;

use InvalidArgumentException;
use ReflectionClass;

/**
 * Compile validated DTO metadata into a deterministic PHP array source file.
 *
 * This class only generates source text. It never writes files, enables a
 * compiled cache, or changes the dynamic behavior of ODTO. A future optimize
 * task can manage atomic writes, deployments and OPcache invalidation.
 *
 * @internal
 */
final class ODTOMetadataCompiler {
    public const int FORMAT_VERSION = 1;

    /**
     * Render a PHP source file containing validated DTO field definitions.
     *
     * Class names are normalized and sorted so identical inputs generate
     * identical bytes regardless of their input order. The output contains
     * no request values or reflection objects and can be loaded using require.
     *
     * @param list<class-string<ODTO>> $dto_classes DTO classes to compile.
     *
     * @return string Deterministic PHP source returning the metadata catalog.
     *
     * @throws InvalidArgumentException If a class does not extend ODTO or its
     *                                  field definitions are invalid.
     * @throws \ReflectionException If a DTO class cannot be reflected.
     */
    public static function compile(array $dto_classes): string {
        /** @var array<class-string<ODTO>, true> $class_names */
        $class_names = [];

        foreach ($dto_classes as $dto_class) {
            if (!is_string($dto_class) || !is_a($dto_class, ODTO::class, true)) {
                $name = is_string($dto_class) ? $dto_class : get_debug_type($dto_class);
                throw new InvalidArgumentException(
                    "Class '{$name}' must extend ODTO."
                );
            }

            /** @var class-string<ODTO> $canonical_name */
            $canonical_name = (new ReflectionClass($dto_class))->getName();
            $class_names[$canonical_name] = true;
        }

        $sorted_classes = array_keys($class_names);
        sort($sorted_classes, SORT_STRING);

        /** @var array<class-string<ODTO>, list<array<string, string|bool|null>>> $definitions */
        $definitions = [];

        foreach ($sorted_classes as $dto_class) {
            $definitions[$dto_class] = ODTOMetadataReader::read($dto_class);
        }

        $payload = [
            'format_version' => self::FORMAT_VERSION,
            'definitions' => $definitions
        ];

        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . "/**\n * Generated DTO metadata. Do not edit manually.\n"
            . " * Regenerate after changing DTO classes or their attributes.\n */\n"
            . 'return ' . var_export($payload, true) . ";\n";
    }
}
