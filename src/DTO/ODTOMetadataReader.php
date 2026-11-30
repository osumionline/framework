<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\DTO;

use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * Extract and validate immutable DTO field definitions using reflection.
 *
 * The returned data contains scalar values only, making it suitable for a
 * future compiled PHP metadata cache. This reader deliberately does not cache
 * results or modify ODTO construction behavior.
 *
 * @internal
 */
final class ODTOMetadataReader {
    /**
     * Read all declared DTO field definitions in reflection order.
     *
     * Type validation happens before attribute validation, matching the
     * existing ODTO constructor's ordering of definition checks.
     *
     * @param class-string<ODTO> $dto_class DTO class to inspect.
     *
     * @return list<array{
     *     name: string,
     *     type: string,
     *     required: bool,
     *     requiredIf: string|null,
     *     middleware: string|null,
     *     middlewareProperty: string|null,
     *     header: string|null
     * }> Validated scalar field definitions.
     *
     * @throws InvalidArgumentException If the class or a field definition is invalid.
     * @throws \ReflectionException If the DTO cannot be reflected.
     */
    public static function read(string $dto_class): array {
        if (!is_a($dto_class, ODTO::class, true)) {
            throw new InvalidArgumentException(
                "Class '{$dto_class}' must extend ODTO."
            );
        }

        $reflection = new ReflectionClass($dto_class);
        $properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);

        /** @var array<string, string> $types */
        $types = [];

        /** @var array<string, true> $field_names */
        $field_names = [];

        /**
         * @var list<array{
         *     property: ReflectionProperty,
         *     attribute: ReflectionAttribute<ODTOField>
         * }> $entries
         */
        $entries = [];

        foreach ($properties as $property) {
            $attributes = $property->getAttributes(ODTOField::class);
            if ($attributes === []) {
                continue;
            }

            $name = $property->getName();
            $types[$name] = self::getFieldType($property);
            $field_names[$name] = true;

            foreach ($attributes as $attribute) {
                $entries[] = [
                    'property' => $property,
                    'attribute' => $attribute
                ];
            }
        }

        $fields = [];
        foreach ($entries as $entry) {
            $name = $entry['property']->getName();
            $definition = $entry['attribute']->newInstance();
            self::validateDefinition($name, $definition, $field_names);

            $fields[] = [
                'name' => $name,
                'type' => $types[$name],
                'required' => $definition->required,
                'requiredIf' => $definition->requiredIf,
                'middleware' => $definition->middleware,
                'middlewareProperty' => $definition->middlewareProperty,
                'header' => $definition->header
            ];
        }

        return $fields;
    }

    /**
     * Validate the declared type of one DTO field.
     *
     * @param ReflectionProperty $property Public DTO property.
     *
     * @return string Supported nullable built-in type.
     *
     * @throws InvalidArgumentException If the declaration is unsupported.
     */
    private static function getFieldType(ReflectionProperty $property): string {
        $type = $property->getType();
        $name = $property->getName();

        if (!$type instanceof ReflectionNamedType || !$type->isBuiltin()) {
            throw new InvalidArgumentException(
                "DTO property '{$name}' must have a supported built-in type."
            );
        }

        $type_name = $type->getName();
        if (!in_array($type_name, ['int', 'float', 'bool', 'string', 'array'], true)) {
            throw new InvalidArgumentException(
                "DTO property '{$name}' has unsupported type '{$type_name}'."
            );
        }

        if (!$type->allowsNull()) {
            throw new InvalidArgumentException(
                "DTO property '{$name}' must be nullable."
            );
        }

        return $type_name;
    }

    /**
     * Validate conditional dependencies and explicit field sources.
     *
     * @param string $name Name of the field being validated.
     * @param ODTOField $definition Field attribute instance.
     * @param array<string, true> $field_names Names of all annotated DTO fields.
     *
     * @return void
     *
     * @throws InvalidArgumentException If the definition references an invalid field or source.
     */
    private static function validateDefinition(
        string $name,
        ODTOField $definition,
        array $field_names
    ): void {
        if ($definition->requiredIf !== null) {
            if ($definition->requiredIf === $name) {
                throw new InvalidArgumentException(
                    "DTO property '{$name}' cannot use itself as requiredIf dependency."
                );
            }

            if (!array_key_exists($definition->requiredIf, $field_names)) {
                throw new InvalidArgumentException(
                    "DTO property '{$name}' references unknown requiredIf field '{$definition->requiredIf}'."
                );
            }
        }

        $has_middleware = $definition->middleware !== null;
        $has_middleware_property = $definition->middlewareProperty !== null;

        if ($has_middleware !== $has_middleware_property) {
            throw new InvalidArgumentException(
                "DTO property '{$name}' must define middleware and middlewareProperty together."
            );
        }

        if ($definition->middleware !== null && trim($definition->middleware) === '') {
            throw new InvalidArgumentException(
                "DTO property '{$name}' contains an empty middleware name."
            );
        }

        if ($definition->middlewareProperty !== null && trim($definition->middlewareProperty) === '') {
            throw new InvalidArgumentException(
                "DTO property '{$name}' contains an empty middlewareProperty."
            );
        }

        if ($definition->header !== null && trim($definition->header) === '') {
            throw new InvalidArgumentException(
                "DTO property '{$name}' contains an empty header name."
            );
        }

        if ($definition->middleware !== null && $definition->header !== null) {
            throw new InvalidArgumentException(
                "DTO property '{$name}' cannot define both middleware and header sources."
            );
        }
    }
}
