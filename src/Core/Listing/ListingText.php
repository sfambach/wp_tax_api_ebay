<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

/**
 * The text of an offer, checked and turned into eBay's description (verkauf.md §5, D-1690): eBay removes listings that
 * name other sites, even as plain text, so an address or a domain is refused. A project's name (e.g. «necroware/voltage-blaster»)
 * and the word GitHub are allowed — his word 2026-12-04: name the project, give no link.
 */
final class ListingText
{
    private const FORBIDDEN = [
        '~https?://~i',
        '~\bwww\.~i',
        '~\b[a-z0-9][a-z0-9-]*\.(?:com|net|org|de|io|eu|info|biz|me|co|dev)\b~i',
        '~[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}~i',
    ];

    /** @return list<string> the parts of the text eBay would not accept, empty when it may be listed */
    public static function offending(string $text): array
    {
        $found = [];

        foreach (self::FORBIDDEN as $pattern) {
            if (preg_match_all($pattern, $text, $matches) > 0) {
                foreach ($matches[0] as $match) {
                    $found[] = $match;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Plain text with blank lines between paragraphs, «**bold**» and «- » lists, as the offer's field holds it, into the small
     * HTML eBay shows. Everything else is escaped.
     */
    public static function html(string $text): string
    {
        $blocks = preg_split('~\R{2,}~', trim(str_replace("\r\n", "\n", $text))) ?: [];
        $out    = '';

        foreach ($blocks as $block) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), static fn (string $l): bool => $l !== ''));

            if ($lines === []) {
                continue;
            }

            if (array_filter($lines, static fn (string $l): bool => ! str_starts_with($l, '- ')) === []) {
                $out .= '<ul>' . implode('', array_map(static fn (string $l): string => '<li>' . self::inline(substr($l, 2)) . '</li>', $lines)) . '</ul>';

                continue;
            }

            $out .= '<p>' . implode('<br>', array_map(self::inline(...), $lines)) . '</p>';
        }

        return $out;
    }

    private static function inline(string $line): string
    {
        $escaped = htmlspecialchars($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (string) preg_replace('~\*\*(.+?)\*\*~u', '<strong>$1</strong>', $escaped);
    }
}
