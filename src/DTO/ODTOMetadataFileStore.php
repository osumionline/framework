<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\DTO;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Publish and read immutable, content-addressed DTO metadata PHP files.
 *
 * Files must be stored in a trusted, non-public directory. Loading PHP code
 * executes it, so neither the path nor the directory may come from HTTP input.
 * This class does not activate compiled metadata in ODTO; deployment code will
 * select the currently active version in a later step.
 *
 * A new content hash produces a new filename, avoiding replacement of PHP
 * source already cached by OPcache. Old versions are intentionally retained:
 * deleting them is a separate deployment/cleanup responsibility.
 *
 * @internal
 */
final class ODTOMetadataFileStore {
    private const string FILE_PREFIX = 'dto-metadata-v1-';
    private const string FILE_SUFFIX = '.php';

    /**
     * Compile DTO classes and atomically publish their source in a directory.
     *
     * The directory must already exist and be outside the web document root.
     * Concurrent publishers of identical content may safely use the same path.
     * A failed compilation never creates a published file.
     *
     * @param string $directory Trusted, pre-existing cache directory.
     * @param list<class-string<ODTO>> $dto_classes DTO classes to compile.
     *
     * @return string Absolute path of the immutable compiled PHP file.
     *
     * @throws InvalidArgumentException If the target directory is invalid or
     *                                  DTO definitions cannot be compiled.
     * @throws RuntimeException If the generated file cannot be published.
     * @throws \ReflectionException If a DTO class cannot be reflected.
     */
    public static function publish(string $directory, array $dto_classes): string {
        $source = ODTOMetadataCompiler::compile($dto_classes);
        $target_directory = realpath($directory);

        if (
            $target_directory === false ||
            !is_dir($target_directory) ||
            !is_writable($target_directory)
        ) {
            throw new InvalidArgumentException(
                "DTO metadata cache directory '{$directory}' must exist and be writable."
            );
        }

        $digest = hash('sha256', $source);
        $target = $target_directory . DIRECTORY_SEPARATOR
            . self::FILE_PREFIX . $digest . self::FILE_SUFFIX;

        if (file_exists($target) || is_link($target)) {
            self::verifyExistingFile($target, $digest);
            return $target;
        }

        $temporary = tempnam($target_directory, '.dto-metadata-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to allocate a temporary DTO metadata file.');
        }

        try {
            if (dirname($temporary) !== $target_directory) {
                throw new RuntimeException('Temporary DTO metadata file must be in the cache directory.');
            }

            $bytes = file_put_contents($temporary, $source, LOCK_EX);
            if ($bytes === false || $bytes !== strlen($source)) {
                throw new RuntimeException('Unable to write the complete DTO metadata source.');
            }

            // Metadata contains no request values or secrets; allow separate PHP-FPM users to read it.
            if (!chmod($temporary, 0644)) {
                throw new RuntimeException('Unable to set DTO metadata file permissions.');
            }

            // Same-directory rename publishes a complete file in one operation.
            // Some platforms reject replacement of an existing destination.
            if (!@rename($temporary, $target)) {
                if (is_file($target) && !is_link($target)) {
                    self::verifyExistingFile($target, $digest);
                    return $target;
                }

                throw new RuntimeException("Unable to publish DTO metadata file '{$target}'.");
            }

            return $target;
        } finally {
            if (is_file($temporary) || is_link($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Load a trusted compiled metadata file and validate its complete catalog.
     *
     * The filename and SHA-256 checksum must agree before the PHP file is
     * executed. This is an integrity check, NOT an authenticity or sandbox
     * guarantee; only load files from a trusted deployment-controlled directory.
     *
     * @param string $path Absolute path returned by publish().
     *
     * @return array{
     *     format_version: int,
     *     definitions: array<string, list<array{
     *         name: string,
     *         type: string,
     *         required: bool,
     *         requiredIf: string|null,
     *         middleware: string|null,
     *         middlewareProperty: string|null,
     *         header: string|null
     *     }>>
     * } Compiled catalog.
     *
     * @throws InvalidArgumentException If the filename is not a compiled DTO file.
     * @throws RuntimeException If the file cannot be verified or read.
     * @throws UnexpectedValueException If the returned metadata format is invalid.
     */
    public static function load(string $path): array {
        $filename = basename($path);
        $match = [];

        if (
            preg_match(
                '/^dto-metadata-v1-([a-f0-9]{64})\.php$/D',
                $filename,
                $match
            ) !== 1
        ) {
            throw new InvalidArgumentException('Invalid compiled DTO metadata filename.');
        }

        self::verifyExistingFile($path, $match[1]);

        /** @var mixed $catalog */
        $catalog = require $path;
        self::validateCatalog($catalog);

        return $catalog;
    }

    /**
     * Check that a file is regular, has not been replaced by a symbolic link,
     * and still has the bytes named by its SHA-256 digest.
     *
     * @param string $path Compiled file path.
     * @param string $digest Expected source digest.
     *
     * @return void
     *
     * @throws RuntimeException If the content cannot be verified.
     */
    private static function verifyExistingFile(string $path, string $digest): void {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException("Compiled DTO metadata file '{$path}' is not a regular file.");
        }

        $actual_digest = hash_file('sha256', $path);
        if ($actual_digest === false || !hash_equals($digest, $actual_digest)) {
            throw new RuntimeException("Compiled DTO metadata file '{$path}' failed integrity verification.");
        }
    }

    /**
     * Reject malformed or incompatible compiled catalogs before exposing them.
     *
     * @param mixed $catalog Raw return value of the PHP metadata file.
     *
     * @return void
     *
     * @throws UnexpectedValueException If the catalog is not valid.
     */
    private static function validateCatalog(mixed $catalog): void {
        if (
            !is_array($catalog) ||
            array_keys($catalog) !== ['format_version', 'definitions'] ||
            $catalog['format_version'] !== ODTOMetadataCompiler::FORMAT_VERSION ||
            !is_array($catalog['definitions'])
        ) {
            throw new UnexpectedValueException('Invalid compiled DTO metadata catalog format.');
        }

        foreach ($catalog['definitions'] as $class => $fields) {
            if (
                !is_string($class) ||
                $class === '' ||
                !is_array($fields) ||
                !array_is_list($fields)
            ) {
                throw new UnexpectedValueException('Invalid compiled DTO metadata class entry.');
            }

            /** @var array<string, true> $field_names */
            $field_names = [];

            foreach ($fields as $field) {
                if (
                    !is_array($field) ||
                    array_keys($field) !== [
                        'name', 'type', 'required', 'requiredIf',
                        'middleware', 'middlewareProperty', 'header'
                    ] ||
                    !is_string($field['name']) ||
                    $field['name'] === '' ||
                    !is_string($field['type']) ||
                    !in_array($field['type'], ['int', 'float', 'bool', 'string', 'array'], true) ||
                    !is_bool($field['required']) ||
                    !self::optionalString($field['requiredIf']) ||
                    !self::optionalString($field['middleware']) ||
                    !self::optionalString($field['middlewareProperty']) ||
                    !self::optionalString($field['header'])
                ) {
                    throw new UnexpectedValueException("Invalid compiled DTO metadata field in '{$class}'.");
                }

                $name = $field['name'];
                if (isset($field_names[$name])) {
                    throw new UnexpectedValueException("Duplicate compiled DTO field '{$name}'.");
                }

                $field_names[$name] = true;
            }

            foreach ($fields as $field) {
                $name = $field['name'];
                $dependency = $field['requiredIf'];
                $middleware = $field['middleware'];
                $middleware_property = $field['middlewareProperty'];
                $header = $field['header'];

                if (
                    ($dependency !== null && ($dependency === $name || !isset($field_names[$dependency]))) ||
                    (($middleware === null) !== ($middleware_property === null)) ||
                    ($middleware !== null && trim($middleware) === '') ||
                    ($middleware_property !== null && trim($middleware_property) === '') ||
                    ($header !== null && trim($header) === '') ||
                    ($middleware !== null && $header !== null)
                ) {
                    throw new UnexpectedValueException("Invalid compiled DTO metadata dependencies or sources in '{$class}'.");
                }
            }
        }
    }

    /**
     * Check an optional scalar text field without coercing its value.
     *
     * @param mixed $value Value to inspect.
     *
     * @return bool Whether the value is null or a string.
     */
    private static function optionalString(mixed $value): bool {
        return $value === null || is_string($value);
    }
}
