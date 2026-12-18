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
        public string $locale,
        public ?string $preferredAudioLang,
        public ?string $preferredSubtitleLang,
        public string $subtitleMode,
        public string $viewMode,
        public bool $autoplayNext,
        /** How the episodes of a show are shown: "list" or "grid". */
        public string $episodeView = 'list',
        /** "desc": newest first, "asc": oldest first. */
        public string $episodeOrder = 'desc',
        /** The player evens out loudness (night mode), in the browser. */
        public bool $nightAudio = false,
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
            $row['locale'],
            $row['preferred_audio_lang'],
            $row['preferred_subtitle_lang'],
            $row['subtitle_mode'],
            $row['view_mode'],
            in_array($row['autoplay_next'], [true, 't', '1', 1], true),
            (string) ($row['episode_view'] ?? 'list'),
            (string) ($row['episode_order'] ?? 'desc'),
            in_array($row['night_audio'] ?? 0, [true, 't', '1', 1], true),
        );
    }

    /**
     * What clients may see.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id'                      => $this->id,
            'name'                    => $this->name,
            'avatar'                  => $this->avatar,
            'locale'                  => $this->locale,
            'preferred_audio_lang'    => $this->preferredAudioLang,
            'preferred_subtitle_lang' => $this->preferredSubtitleLang,
            'subtitle_mode'           => $this->subtitleMode,
            'view_mode'               => $this->viewMode,
            'autoplay_next'           => $this->autoplayNext,
            'night_audio'             => $this->nightAudio,
        ];
    }

    /**
     * The identity as contract revision 2 shows it (docs/mobile-contract-v2.md §4).
     *
     * @return array<string, mixed>
     */
    public function toIdentityArray(): array
    {
        return [
            'display_name'            => $this->name,
            'avatar'                  => $this->avatar,
            'locale'                  => $this->locale,
            'preferred_audio_lang'    => $this->preferredAudioLang,
            'preferred_subtitle_lang' => $this->preferredSubtitleLang,
            'subtitle_mode'           => $this->subtitleMode,
            'view_mode'               => $this->viewMode,
            'autoplay_next'           => $this->autoplayNext,
            'night_audio'             => $this->nightAudio,
        ];
    }
}
