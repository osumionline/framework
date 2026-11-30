<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\DTO;

use Osumi\OsumiFramework\Web\ORequest;

class ODTO {
  /**
   * @var list<string>
   */
  private array $validation_errors = [];

  /**
   * Create a DTO and load its values from the request.
   *
   * All field definitions are validated before request data is read. A field
   * backed by middleware context or an HTTP header never falls back to client
   * parameters when its explicit source has no value.
   *
   * @param ORequest $req Request containing the values to load.
   *
   * @return void
   *
   * @throws \InvalidArgumentException If a DTO field definition is invalid.
   */
  public function __construct(ORequest $req) {
    $fields = ODTOMetadataReader::read(static::class);

    /** @var array<string, mixed> $field_values */
    $field_values = [];

    // Populate all fields before evaluating requiredIf dependencies.
    foreach ($fields as $field) {
      $name = $field['name'];
      $type = $field['type'];

      if ($field['middleware'] !== null) {
        $middleware_property = $field['middlewareProperty'];

        if ($middleware_property === null) {
          throw new \LogicException(
            "DTO property '{$name}' has an incomplete validated middleware source."
          );
        }

        $value = $this->normalizeFieldValue(
          $req->getMiddlewareValue(
            $field['middleware'],
            $middleware_property
          ),
          $type
        );
      } elseif ($field['header'] !== null) {
        $value = $this->normalizeFieldValue(
          $req->getHeader($field['header']),
          $type
        );
      } else {
        $value = match ($type) {
          'int' => $req->getParamInt($name),
          'float' => $req->getParamFloat($name),
          'bool' => $req->getParamBool($name),
          'string' => $req->getParamString($name),
          'array' => $this->getArrayParam($req, $name)
        };
      }

      $this->$name = $value;
      $field_values[$name] = $value;
    }

    // Preserve the original field order and required-before-requiredIf rules.
    foreach ($fields as $field) {
      $name = $field['name'];
      $value = $field_values[$name] ?? null;

      if ($field['required'] && $value === null) {
        $this->validation_errors[] =
          "The property '{$name}' is required.";
        continue;
      }

      $dependency = $field['requiredIf'];
      if ($dependency === null) {
        continue;
      }

      if (($field_values[$dependency] ?? null) !== null && $value === null) {
        $this->validation_errors[] =
          "The property '{$name}' is required when '{$dependency}' has a value.";
      }
    }
  }

  /**
   * Normalize a raw value according to a supported DTO field type.
   *
   * Invalid values are converted to null so DTO validation can handle them
   * consistently with request parameter getters.
   *
   * @param mixed $value Raw value.
   * @param string $type DTO field type.
   *
   * @return string|int|float|bool|array|null Normalized value.
   */
  private function normalizeFieldValue(
    mixed $value,
    string $type
  ): string|int|float|bool|array|null {
    if ($value === null) {
      return null;
    }

    switch ($type) {
      case 'int':
        if (is_int($value)) {
          return $value;
        }

        if (
          !is_string($value) ||
          preg_match(
            '/^[+-]?\d+$/D',
            $value
          ) !== 1
        ) {
          return null;
        }

        $normalized = filter_var(
          $value,
          FILTER_VALIDATE_INT
        );

        return $normalized === false
          ? null
          : $normalized;

      case 'float':
        if (is_float($value)) {
          return $value;
        }

        if (is_int($value)) {
          return (float) $value;
        }

        if (!is_string($value)) {
          return null;
        }

        $normalized = filter_var(
          $value,
          FILTER_VALIDATE_FLOAT
        );

        return $normalized === false
          ? null
          : (float) $normalized;

      case 'bool':
        if (!is_scalar($value)) {
          return null;
        }

        return filter_var(
          $value,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
        );

      case 'string':
        return is_scalar($value)
          ? (string) $value
          : null;

      case 'array':
        return is_array($value)
          ? $value
          : null;
    }

    return null;
  }

  /**
   * Get an array request parameter.
   *
   * @param ORequest $req Request containing the parameter.
   * @param string $key Parameter key.
   *
   * @return array|null Parameter value or null if it is not an array.
   */
  private function getArrayParam(
    ORequest $req,
    string $key
  ): ?array {
    $value = $req->getParam($key);

    return is_array($value)
      ? $value
      : null;
  }

  /**
   * Check whether the DTO is valid.
   *
   * @return bool True when the DTO has no validation errors.
   */
  public function isValid(): bool {
    return empty($this->validation_errors);
  }

  /**
   * Get DTO validation errors.
   *
   * @return list<string> Validation error messages.
   */
  public function getValidationErrors(): array {
    return $this->validation_errors;
  }
}
