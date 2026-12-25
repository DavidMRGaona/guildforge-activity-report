<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Domain\Text;

use App\Domain\Text\LinkedPlainText;

/**
 * What people write in a report: plain text, never HTML, without anything that is not seen. A blank is
 * nothing written.
 */
final class PlainText
{
    /**
     * On one line
     */
    public static function line(?string $text): ?string
    {
        return self::written((string) preg_replace('/\s+/u', ' ', (string) self::paragraphs($text)));
    }

    /**
     * With its line breaks, without control characters, direction marks nor anything else that is not seen;
     * a blank line between paragraphs at most
     */
    public static function paragraphs(?string $text): ?string
    {
        $text = (string) preg_replace('/[\x{00AD}\x{200B}\x{2060}-\x{2064}\x{FEFF}]/u', '', LinkedPlainText::withoutInvisible((string) $text));
        $text = (string) preg_replace(['/[\x{2028}\x{2029}]/u', '/[ \t]+$/mu', '/\n{3,}/u'], ["\n", '', "\n\n"], $text);

        return self::written($text);
    }

    private static function written(string $text): ?string
    {
        // Joiners alone show nothing either, but between emoji they are part of them
        return preg_match('/[^\s\p{Cf}\p{Z}]/u', $text) === 1 ? mb_trim($text) : null;
    }
}
