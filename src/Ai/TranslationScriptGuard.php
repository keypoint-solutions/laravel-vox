<?php

namespace KeypointSolutions\LaravelVox\Ai;

/**
 * Spots a translation written in the wrong writing system, such as German text returned for Arabic. It cannot tell
 * two languages of the same script apart.
 */
class TranslationScriptGuard
{
    /**
     * Unicode script properties by language, for languages that are not written in Latin script.
     *
     * @var array<string, array<int, string>>
     */
    private const LANGUAGE_SCRIPTS = [
        'am' => ['Ethiopic'], 'ar' => ['Arabic'], 'be' => ['Cyrillic'], 'bg' => ['Cyrillic'], 'bn' => ['Bengali'],
        'ckb' => ['Arabic'], 'el' => ['Greek'], 'fa' => ['Arabic'], 'gu' => ['Gujarati'], 'he' => ['Hebrew'],
        'hi' => ['Devanagari'], 'hy' => ['Armenian'], 'ja' => ['Han', 'Hiragana', 'Katakana'], 'ka' => ['Georgian'],
        'kk' => ['Cyrillic'], 'km' => ['Khmer'], 'kn' => ['Kannada'], 'ko' => ['Hangul', 'Han'], 'ky' => ['Cyrillic'],
        'lo' => ['Lao'], 'mk' => ['Cyrillic'], 'ml' => ['Malayalam'], 'mn' => ['Cyrillic'], 'mr' => ['Devanagari'],
        'my' => ['Myanmar'], 'ne' => ['Devanagari'], 'pa' => ['Gurmukhi'], 'ps' => ['Arabic'], 'ru' => ['Cyrillic'],
        'si' => ['Sinhala'], 'ta' => ['Tamil'], 'te' => ['Telugu'], 'tg' => ['Cyrillic'], 'th' => ['Thai'],
        'ti' => ['Ethiopic'], 'uk' => ['Cyrillic'], 'ur' => ['Arabic'], 'yi' => ['Hebrew'], 'zh' => ['Han'],
    ];

    /**
     * Unicode script properties by the script subtag of a locale such as sr_Cyrl; Latin needs no check.
     *
     * @var array<string, array<int, string>>
     */
    private const SUBTAG_SCRIPTS = [
        'arab' => ['Arabic'], 'cyrl' => ['Cyrillic'], 'deva' => ['Devanagari'], 'grek' => ['Greek'],
        'hans' => ['Han'], 'hant' => ['Han'], 'hebr' => ['Hebrew'], 'latn' => [],
    ];

    /**
     * Whether the translation has letters but none in the script of the target locale. Text returned unchanged,
     * such as a product name, is accepted.
     */
    public function isWrongScript(string $targetLocale, string $source, string $translation): bool
    {
        $scripts = $this->scriptsFor($targetLocale);

        if ($scripts === [] || trim($translation) === trim($source) || preg_match('/\p{L}/u', $translation) !== 1) {
            return false;
        }

        $expected = implode('', array_map(fn (string $script): string => '\p{'.$script.'}', $scripts));

        return preg_match('/['.$expected.']/u', $translation) !== 1;
    }

    /**
     * @return array<int, string>
     */
    private function scriptsFor(string $locale): array
    {
        $segments = explode('_', strtolower(str_replace('-', '_', trim($locale))));

        foreach (array_slice($segments, 1) as $segment) {
            if (isset(self::SUBTAG_SCRIPTS[$segment])) {
                return self::SUBTAG_SCRIPTS[$segment];
            }
        }

        return self::LANGUAGE_SCRIPTS[$segments[0]] ?? [];
    }
}
