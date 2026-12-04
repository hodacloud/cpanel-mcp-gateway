<?php

declare(strict_types=1);

namespace App\MCP;

/**
 * Validates tool arguments against the subset of JSON Schema the tools use:
 * type, properties, required, additionalProperties, enum, minimum, maximum,
 * minLength, maxLength, items, maxItems.
 */
final class SchemaValidator
{
    /**
     * @param array<string,mixed> $schema
     * @return list<string> errors (empty = valid)
     */
    public static function validate(mixed $value, array $schema, string $path = 'arguments'): array
    {
        $errors = [];
        $type = $schema['type'] ?? null;
        if ($type !== null && !self::typeMatches($value, (string) $type)) {
            return [$path . ' must be of type ' . $type];
        }
        if (isset($schema['enum']) && !in_array($value, (array) $schema['enum'], true)) {
            $errors[] = $path . ' must be one of: ' . implode(', ', array_map('strval', (array) $schema['enum']));
        }
        if (is_string($value)) {
            $len = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
            if (isset($schema['minLength']) && $len < $schema['minLength']) {
                $errors[] = $path . ' must be at least ' . $schema['minLength'] . ' characters';
            }
            if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
                $errors[] = $path . ' must be at most ' . $schema['maxLength'] . ' characters';
            }
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = $path . ' must be >= ' . $schema['minimum'];
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = $path . ' must be <= ' . $schema['maximum'];
            }
        }
        if ($type === 'array' && is_array($value)) {
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = $path . ' must have at most ' . $schema['maxItems'] . ' items';
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $item) {
                    $errors = array_merge($errors, self::validate($item, $schema['items'], $path . '[' . $i . ']'));
                }
            }
        }
        if ($type === 'object' && is_array($value)) {
            foreach ((array) ($schema['required'] ?? []) as $req) {
                if (!array_key_exists($req, $value)) {
                    $errors[] = $path . '.' . $req . ' is required';
                }
            }
            $props = (array) ($schema['properties'] ?? []);
            foreach ($value as $key => $v) {
                if (isset($props[$key])) {
                    $errors = array_merge($errors, self::validate($v, $props[$key], $path . '.' . $key));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = $path . '.' . $key . ' is not a recognised argument';
                }
            }
        }
        return $errors;
    }

    private static function typeMatches(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => true,
        };
    }
}
