<?php

declare(strict_types=1);

namespace Modules\Subtitles\Tests\Support;

/**
 * Small ZIP files for tests, with room for lies: a declared size that differs
 * from the real one, the encryption flag, a method that is not supported.
 */
final class ZipBuilder
{
    /** @var list<array{name: string, content: string, method: int, flags: int, size: int|null, crc: int|null}> */
    private array $entries = [];

    public function add(string $name, string $content, int $method = 8, int $flags = 0, ?int $declaredSize = null, ?int $declaredCrc = null): self
    {
        $this->entries[] = ['name' => $name, 'content' => $content, 'method' => $method, 'flags' => $flags, 'size' => $declaredSize, 'crc' => $declaredCrc];

        return $this;
    }

    public function build(): string
    {
        $data    = '';
        $central = '';

        foreach ($this->entries as $entry) {
            $packed = $entry['method'] === 8 ? (string) gzdeflate($entry['content']) : $entry['content'];
            $size   = $entry['size'] ?? strlen($entry['content']);
            $crc    = $entry['crc'] ?? crc32($entry['content']);
            $offset = strlen($data);
            $name   = $entry['name'];

            $data .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, $entry['flags'], $entry['method'], 0, 0x21, $crc, strlen($packed), $size, strlen($name), 0) . $name . $packed;
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, $entry['flags'], $entry['method'], 0, 0x21, $crc, strlen($packed), $size, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }

        $count = count($this->entries);

        return $data . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, strlen($central), strlen($data), 0);
    }
}
