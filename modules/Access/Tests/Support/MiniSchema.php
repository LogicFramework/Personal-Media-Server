<?php

declare(strict_types=1);

namespace Modules\Access\Tests\Support;

/**
 * The part of JSON Schema the contract files use: type, const, enum, required, properties,
 * items, pattern, minimum and $ref into common.json. It returns the list of violations.
 */
final class MiniSchema
{
    public function __construct(private readonly string $dir)
    {
    }

    /** @return list<string> */
    public function check(string $schemaFile, mixed $value): array
    {
        $schema = $this->load($schemaFile);
        $errors = [];
        $this->walk($schema, $schemaFile, $schema, $value, '$', $errors);

        return $errors;
    }

    private function load(string $file): array
    {
        $json = json_decode((string) file_get_contents($this->dir . '/schemas/' . $file), true, 512, JSON_THROW_ON_ERROR);

        return is_array($json) ? $json : [];
    }

    /** @param list<string> $errors */
    private function walk(array $schema, string $file, array $root, mixed $value, string $at, array &$errors): void
    {
        if (isset($schema['$ref'])) {
            [$ref, $pointer] = array_pad(explode('#', (string) $schema['$ref'], 2), 2, '');
            $targetFile      = $ref === '' ? $file : $ref;
            $target          = $ref === '' ? $root : $this->load($ref);
            $node            = $target;

            foreach (array_filter(explode('/', $pointer)) as $part) {
                $node = $node[$part] ?? [];
            }

            $this->walk($node, $targetFile, $target, $value, $at, $errors);

            return;
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$at}: expected constant " . json_encode($schema['const']);
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$at}: not one of " . json_encode($schema['enum']);
        }

        if (isset($schema['type']) && ! $this->isType($value, (array) $schema['type'])) {
            $errors[] = "{$at}: expected " . json_encode($schema['type']) . ', got ' . get_debug_type($value);

            return;
        }

        if (isset($schema['pattern']) && is_string($value) && preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/', $value) !== 1) {
            $errors[] = "{$at}: does not match {$schema['pattern']}";
        }

        if (isset($schema['minimum']) && is_numeric($value) && $value < $schema['minimum']) {
            $errors[] = "{$at}: below {$schema['minimum']}";
        }

        if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                $this->walk($schema['items'], $file, $root, $item, "{$at}[{$i}]", $errors);
            }
        }

        if (is_array($value) && ! array_is_list($value)) {
            foreach ($schema['required'] ?? [] as $name) {
                if (! array_key_exists($name, $value)) {
                    $errors[] = "{$at}: missing {$name}";
                }
            }

            foreach ($schema['properties'] ?? [] as $name => $sub) {
                if (array_key_exists($name, $value)) {
                    $this->walk($sub, $file, $root, $value[$name], "{$at}.{$name}", $errors);
                }
            }
        }
    }

    /** @param list<string> $types */
    private function isType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'string'  => is_string($value),
                'integer' => is_int($value),
                'number'  => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null'    => $value === null,
                'array'   => is_array($value) && ($value === [] || array_is_list($value)),
                'object'  => is_array($value) && ($value === [] || ! array_is_list($value)),
                default   => false,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
