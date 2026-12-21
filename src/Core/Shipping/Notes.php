<?php declare(strict_types=1);

namespace TaxEbay\Core\Shipping;

/**
 * His own note on a parcel, e.g. «asked the buyer on 21.12.» (Stefan 2026-12-21: «notiz hinzufügen»). It lives with the
 * shipping page like the stage and resend notes (D-985, D-1168); eBay knows nothing of it and the model gets no field.
 * One note per parcel, kept on each of its orders; an empty text takes it off again.
 */
final class Notes
{
    /** As long as a resend note: the shipping page reads its orders from eBay that far back (D-1168). */
    public const KEEP_DAYS = Resends::KEEP_DAYS;

    /** Longer than a line or two belongs in the eBay messages, not in the row. */
    public const MAX_LENGTH = 500;

    /**
     * @param array<string, array{text: string, at: int, who: string}> $stored order id → its note
     * @param list<string> $orders
     * @return array<string, array{text: string, at: int, who: string}>
     */
    public static function set(array $stored, array $orders, string $text, string $who, int $now): array
    {
        $text = mb_substr(trim($text), 0, self::MAX_LENGTH);

        foreach ($orders as $order) {
            if ($text === '') {
                unset($stored[$order]);
            } else {
                $stored[$order] = ['text' => $text, 'at' => $now, 'who' => $who];
            }
        }

        return $stored;
    }

    /**
     * The parcel's note — the one of its orders that has any, the newest when they differ.
     *
     * @param array<string, array{text: string, at: int, who: string}> $stored
     * @param list<string> $orders
     * @return array{text: string, at: int, who: string}|null
     */
    public static function of(array $stored, array $orders): ?array
    {
        $found = null;

        foreach ($orders as $order) {
            if (isset($stored[$order]) && ($found === null || $stored[$order]['at'] > $found['at'])) {
                $found = $stored[$order];
            }
        }

        return $found;
    }

    /**
     * Well-formed notes younger than KEEP_DAYS.
     *
     * @param array<mixed> $stored whatever the option holds; `mixed`: it is read back from the database
     * @return array<string, array{text: string, at: int, who: string}>
     */
    public static function kept(array $stored, int $now): array
    {
        $kept = [];

        foreach ($stored as $order => $note) {
            if (is_array($note) && is_string($note['text'] ?? null) && $note['text'] !== '' && (int) ($note['at'] ?? 0) > $now - self::KEEP_DAYS * 86400) {
                $kept[(string) $order] = ['text' => $note['text'], 'at' => (int) $note['at'], 'who' => (string) ($note['who'] ?? '')];
            }
        }

        return $kept;
    }
}
