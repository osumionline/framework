<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\DTO;

/**
 * Cache validated scalar DTO metadata for the lifetime of the PHP request.
 *
 * This cache stores only immutable field definitions, never request values,
 * middleware context or reflection objects. PHP-FPM resets this static state
 * between HTTP requests. The FIFO limit also bounds memory in long-running
 * CLI and worker processes.
 *
 * @internal
 */
final class ODTOMetadataCache {
    private const int MAX_CLASSES = 256;

    /**
     * @var array<class-string<ODTO>, list<array{
     *     name: string,
     *     type: string,
     *     required: bool,
     *     requiredIf: string|null,
     *     middleware: string|null,
     *     middlewareProperty: string|null,
     *     header: string|null
     * }>>
     */
    private static array $definitions = [];

    /**
     * Return validated DTO fields, reflecting them only on a cache miss.
     *
     * Invalid definitions are never cached. Returned arrays use PHP's
     * copy-on-write semantics, so callers cannot mutate the stored entries.
     *
     * @param class-string<ODTO> $dto_class DTO class to describe.
     *
     * @return list<array{
     *     name: string,
     *     type: string,
     *     required: bool,
     *     requiredIf: string|null,
     *     middleware: string|null,
     *     middlewareProperty: string|null,
     *     header: string|null
     * }> Validated DTO field definitions.
     *
     * @throws \InvalidArgumentException If a DTO field definition is invalid.
     * @throws \ReflectionException If reflection cannot inspect the class.
     */
    public static function get(string $dto_class): array {
        if (array_key_exists($dto_class, self::$definitions)) {
            return self::$definitions[$dto_class];
        }

        $fields = ODTOMetadataReader::read($dto_class);

        if (count(self::$definitions) >= self::MAX_CLASSES) {
            array_shift(self::$definitions);
        }

        self::$definitions[$dto_class] = $fields;

        return $fields;
    }

    /**
     * Discard cached definitions, useful for test isolation and CLI workers.
     *
     * @return void
     */
    public static function clear(): void {
        self::$definitions = [];
    }
}
