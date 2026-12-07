<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use InvalidArgumentException;

/**
 * The only thing a rule set may say (EXTERNAL-SOURCES §5, EXT-03): where the items
 * are, which field is read from which element, with which built-in parser, and
 * how to find the next page. Anything else, such as code, templates, regular
 * expressions, addresses to fetch or unknown keys, makes the rule set invalid.
 */
final class RuleSchema
{
    public const VERSION = 1;

    /** Page type and the kind of item it lists. */
    public const PAGE_TYPES = [
        'movie_list'   => 'movie',
        'show_list'    => 'show',
        'season_list'  => 'season',
        'episode_list' => 'episode',
    ];

    /** Field and the parsers allowed for it; the first is the default. */
    public const FIELDS = [
        'name'           => ['text'],
        'show_title'     => ['text'],
        'season_number'  => ['season_number'],
        'episode_number' => ['episode_number'],
        'year'           => ['year'],
        'published_at'   => ['date_iso', 'date_format'],
        'canonical_url'  => ['url'],
        'enclosure_url'  => ['url'],
    ];

    public const ATTRIBUTES = ['href', 'datetime', 'content', 'src', 'title', 'alt', 'data-season', 'data-episode', 'data-date', 'data-year'];

    public const MAX_BYTES = 16_384;

    public const MAX_PAGES = 10;

    private const DATE_FORMAT = '/^[YmdHisjnyMDlFNaAgGhHeOPTUc ,.:\/-]{1,40}$/';

    public function __construct(private readonly CssToXPath $css = new CssToXPath())
    {
    }

    /**
     * The same rules as a JSON schema, for models that take one. It does not replace
     * `errors()`, which is what decides: a model may ignore the schema.
     *
     * @return array<string, mixed>
     */
    public static function jsonSchema(): array
    {
        $selector = ['type' => 'object', 'additionalProperties' => false, 'required' => ['css'], 'properties' => ['css' => ['type' => 'string', 'maxLength' => CssToXPath::MAX_LENGTH]]];
        $take     = ['type' => 'string', 'enum' => ['text', ...array_map(static fn (string $a): string => 'attr:' . $a, self::ATTRIBUTES)]];
        $fields   = [];

        foreach (self::FIELDS as $name => $parsers) {
            $fields[$name] = ['type' => 'object', 'additionalProperties' => false, 'required' => ['css'], 'properties' => [
                'css'    => ['type' => 'string', 'maxLength' => CssToXPath::MAX_LENGTH],
                'take'   => $take,
                'parse'  => ['type' => 'string', 'enum' => $parsers],
                'format' => ['type' => 'string', 'maxLength' => 40],
            ]];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['schema_version', 'page_type', 'item', 'fields'],
            'properties'           => [
                'schema_version' => ['type' => 'integer', 'enum' => [self::VERSION]],
                'page_type'      => ['type' => 'string', 'enum' => array_keys(self::PAGE_TYPES)],
                'item'           => $selector,
                'fields'         => ['type' => 'object', 'additionalProperties' => false, 'properties' => $fields],
                'pagination'     => ['type' => 'object', 'additionalProperties' => false, 'required' => ['next'], 'properties' => [
                    'next'      => ['type' => 'object', 'additionalProperties' => false, 'required' => ['css'], 'properties' => ['css' => ['type' => 'string', 'maxLength' => CssToXPath::MAX_LENGTH], 'take' => ['type' => 'string', 'enum' => ['attr:href']]]],
                    'max_pages' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGES],
                ]],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return list<string> the reasons the rules are not valid, empty when they are
     */
    public function errors(array $rules): array
    {
        $errors = [];

        if (strlen(json_encode($rules, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '') > self::MAX_BYTES) {
            return ['The rules are too large.'];
        }

        $this->keys($rules, ['schema_version', 'page_type', 'item', 'fields', 'pagination'], ['schema_version', 'page_type', 'item', 'fields'], 'rules', $errors);

        if (($rules['schema_version'] ?? null) !== self::VERSION) {
            $errors[] = 'schema_version must be ' . self::VERSION . '.';
        }

        $type = $rules['page_type'] ?? null;

        if (! is_string($type) || ! isset(self::PAGE_TYPES[$type])) {
            $errors[] = 'page_type must be one of ' . implode(', ', array_keys(self::PAGE_TYPES)) . '.';
        }

        $this->selector($rules['item'] ?? null, 'item', false, $errors);
        $this->fields($rules['fields'] ?? null, is_string($type) ? $type : '', $errors);
        $this->pagination($rules['pagination'] ?? null, $errors);

        return $errors;
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @throws InvalidRules
     */
    public function assertValid(array $rules): void
    {
        $errors = $this->errors($rules);

        if ($errors !== []) {
            throw new InvalidRules($errors);
        }
    }

    /**
     * @param array<mixed>  $data
     * @param list<string>  $allowed
     * @param list<string>  $required
     * @param list<string>  $errors
     */
    private function keys(array $data, array $allowed, array $required, string $where, array &$errors): void
    {
        foreach (array_diff(array_keys($data), $allowed) as $key) {
            $errors[] = "{$where}: the key '" . (is_string($key) ? substr($key, 0, 40) : (string) $key) . "' is not allowed.";
        }

        foreach (array_diff($required, array_keys($data)) as $key) {
            $errors[] = "{$where}: '{$key}' is missing.";
        }
    }

    /**
     * @param list<string> $errors
     */
    private function selector(mixed $selector, string $where, bool $relative, array &$errors): void
    {
        if (! is_array($selector) || ! is_string($selector['css'] ?? null)) {
            $errors[] = "{$where}: a 'css' selector is required.";

            return;
        }

        try {
            $this->css->translate($selector['css'], $relative);
        } catch (InvalidArgumentException $e) {
            $errors[] = "{$where}: " . $e->getMessage();
        }
    }

    /**
     * @param list<string> $errors
     */
    private function fields(mixed $fields, string $type, array &$errors): void
    {
        if (! is_array($fields) || $fields === [] || array_is_list($fields)) {
            $errors[] = 'fields: an object of fields is required.';

            return;
        }

        foreach ($fields as $name => $field) {
            $where = "fields.{$name}";

            if (! is_string($name) || ! isset(self::FIELDS[$name])) {
                $errors[] = "{$where}: unknown field.";

                continue;
            }

            if (! is_array($field)) {
                $errors[] = "{$where}: must be an object.";

                continue;
            }

            $this->keys($field, ['css', 'take', 'parse', 'format'], ['css'], $where, $errors);
            $this->selector($field, $where, true, $errors);
            $this->take($field['take'] ?? 'text', $where, $errors);

            $parse = $field['parse'] ?? self::FIELDS[$name][0];

            if (! is_string($parse) || ! in_array($parse, self::FIELDS[$name], true)) {
                $errors[] = "{$where}: parse must be one of " . implode(', ', self::FIELDS[$name]) . '.';
            }

            if ($parse === 'date_format' && (! is_string($field['format'] ?? null) || preg_match(self::DATE_FORMAT, $field['format']) !== 1)) {
                $errors[] = "{$where}: date_format needs a plain 'format'.";
            } elseif ($parse !== 'date_format' && isset($field['format'])) {
                $errors[] = "{$where}: 'format' is only for date_format.";
            }
        }

        if (! isset($fields['name']) && ! isset($fields['show_title'])) {
            $errors[] = "fields: 'name' (or 'show_title') is required.";
        }

        if (! isset($fields['canonical_url'])) {
            $errors[] = "fields: 'canonical_url' is required.";
        }

        if ($type === 'episode_list' && (! isset($fields['season_number']) || ! isset($fields['episode_number']))) {
            $errors[] = 'fields: an episode list needs season_number and episode_number.';
        }

        if ($type === 'season_list' && ! isset($fields['season_number'])) {
            $errors[] = 'fields: a season list needs season_number.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function take(mixed $take, string $where, array &$errors): void
    {
        $allowed = $take === 'text' || (is_string($take) && str_starts_with($take, 'attr:') && in_array(substr($take, 5), self::ATTRIBUTES, true));

        if (! $allowed) {
            $errors[] = "{$where}: take must be 'text' or 'attr:' with one of " . implode(', ', self::ATTRIBUTES) . '.';
        }
    }

    /**
     * @param list<string> $errors
     */
    private function pagination(mixed $pagination, array &$errors): void
    {
        if ($pagination === null) {
            return;
        }

        if (! is_array($pagination)) {
            $errors[] = 'pagination: must be an object.';

            return;
        }

        $this->keys($pagination, ['next', 'max_pages'], ['next'], 'pagination', $errors);
        $this->selector($pagination['next'] ?? null, 'pagination.next', false, $errors);

        if (is_array($pagination['next'] ?? null)) {
            $this->keys($pagination['next'], ['css', 'take'], ['css'], 'pagination.next', $errors);
            $take = $pagination['next']['take'] ?? 'attr:href';

            if ($take !== 'attr:href') {
                $errors[] = 'pagination.next: take must be attr:href.';
            }
        }

        $max = $pagination['max_pages'] ?? 1;

        if (! is_int($max) || $max < 1 || $max > self::MAX_PAGES) {
            $errors[] = 'pagination: max_pages must be a number from 1 to ' . self::MAX_PAGES . '.';
        }
    }
}
