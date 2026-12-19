<?php

declare(strict_types=1);

namespace Modules\Subtitles\Services;

use Modules\Library\Support\Languages;

/**
 * The language codes of a profile ("ro", "pt-BR") against those of the files
 * (ISO 639-2 and names) and of the providers.
 */
final class LanguageCodes
{
    /** SubDL writes languages as the upper-case ISO 639-1 code; only this one differs (validate against its language list). */
    private const SUBDL = ['pt-BR' => 'BR_PT'];

    /**
     * Subs.ro's search languages (docs/ARCHITECTURE.md ADR-17). Its API page does not say what each code
     * means; the ones below are read as ISO 639-2 for the languages it lists (validate with a real key).
     */
    private const SUBSRO = ['ro' => 'ro', 'en' => 'en', 'it' => 'ita', 'fr' => 'fra', 'de' => 'ger', 'hu' => 'ung', 'el' => 'gre', 'pt' => 'por', 'es' => 'spa'];

    /** Base language: "pt-BR" is "pt". */
    public static function base(string $code): string
    {
        return strtolower(explode('-', $code, 2)[0]);
    }

    /** Whether a subtitle of a file (as stored, in any spelling) is in the wanted language. */
    public static function matches(?string $stored, string $wanted): bool
    {
        if ($stored === null || $stored === '') {
            return false;
        }

        return (Languages::normalize($stored) ?? strtolower($stored)) === self::base($wanted);
    }

    public static function subdl(string $code): string
    {
        return self::SUBDL[$code] ?? strtoupper($code);
    }

    /** Back from SubDL's code to the profile's. */
    public static function fromSubdl(string $code): string
    {
        $code = strtoupper(trim($code));

        return (string) (array_search($code, self::SUBDL, true) ?: strtolower($code));
    }

    /** Subs.ro's code for a profile language, or null when it does not list it. */
    public static function subsro(string $code): ?string
    {
        return self::SUBSRO[self::base($code)] ?? null;
    }
}
