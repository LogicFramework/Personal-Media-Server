<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * A viewer persona. Other modules use the id to scope viewing data.
 */
final readonly class Profile
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $name,
        public string $avatar,
        public ?string $pinHash,
        public string $locale,
        public ?string $preferredAudioLang,
        public ?string $preferredSubtitleLang,
        public string $subtitleMode,
        public string $viewMode,
        public bool $autoplayNext,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['user_id'],
            $row['name'],
            $row['avatar'],
            $row['pin_hash'],
            $row['locale'],
            $row['preferred_audio_lang'],
            $row['preferred_subtitle_lang'],
            $row['subtitle_mode'],
            $row['view_mode'],
            in_array($row['autoplay_next'], [true, 't', '1', 1], true),
        );
    }

    public function hasPin(): bool
    {
        return $this->pinHash !== null;
    }

    /**
     * What clients may see. The PIN hash never leaves the server.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id'                      => $this->id,
            'name'                    => $this->name,
            'avatar'                  => $this->avatar,
            'has_pin'                 => $this->hasPin(),
            'locale'                  => $this->locale,
            'preferred_audio_lang'    => $this->preferredAudioLang,
            'preferred_subtitle_lang' => $this->preferredSubtitleLang,
            'subtitle_mode'           => $this->subtitleMode,
            'view_mode'               => $this->viewMode,
            'autoplay_next'           => $this->autoplayNext,
        ];
    }
}
