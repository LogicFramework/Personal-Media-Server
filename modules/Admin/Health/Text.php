<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

/**
 * A line of a health result: a language key with its values, or text that is
 * the same in every language (a path, a version). Kept apart so that a result
 * recorded by the worker can be shown in the reader's language.
 */
final readonly class Text
{
    private const MAX_LENGTH = 300;

    /**
     * @param list<string> $arguments
     */
    private function __construct(
        public ?string $key,
        public array $arguments,
        public string $literal,
    ) {
    }

    /**
     * @param list<string> $arguments
     */
    public static function of(string $key, array $arguments = []): self
    {
        return new self($key, $arguments, '');
    }

    public static function raw(string $literal): self
    {
        return new self(null, [], $literal);
    }

    /** One printable line: values can come from other programs. */
    public function render(?string $locale = null): string
    {
        $text = $this->key === null ? $this->literal : (string) lang($this->key, $this->arguments, $locale);
        $text = trim((string) preg_replace('/[\x00-\x20\x7F]+/', ' ', mb_scrub($text, 'UTF-8')));

        return mb_strimwidth($text, 0, self::MAX_LENGTH, '…', 'UTF-8');
    }

    /**
     * The same line with every value passed through a function, for example to
     * take secrets out.
     *
     * @param callable(string): string $change
     */
    public function map(callable $change): self
    {
        return new self($this->key, array_map($change, $this->arguments), $change($this->literal));
    }

    /**
     * @return array{key: string|null, arguments: list<string>, literal: string}
     */
    public function toArray(): array
    {
        return ['key' => $this->key, 'arguments' => $this->arguments, 'literal' => $this->literal];
    }

    /**
     * @param array<array-key, mixed> $data as made by toArray()
     */
    public static function fromArray(array $data): self
    {
        return new self(
            is_string($data['key'] ?? null) ? $data['key'] : null,
            array_values(array_map(strval(...), (array) ($data['arguments'] ?? []))),
            (string) ($data['literal'] ?? ''),
        );
    }
}
