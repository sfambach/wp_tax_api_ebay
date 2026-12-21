<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Shipping\Notes;

/** Stefan 2026-12-21 «notiz hinzufügen»: his own note on a parcel, kept per order, taken off when emptied. */
final class NotesTest extends TestCase
{
    public function testANoteGoesOnEveryOrderOfTheParcelAndIsFoundFromAny(): void
    {
        $stored = Notes::set([], ['18-1', '18-2'], '  asked the buyer on 21.12.  ', 'Stefan', 1000);

        self::assertSame(['text' => 'asked the buyer on 21.12.', 'at' => 1000, 'who' => 'Stefan'], $stored['18-1']);
        self::assertSame($stored['18-1'], $stored['18-2']);
        self::assertSame('asked the buyer on 21.12.', Notes::of($stored, ['18-2'])['text'] ?? null);
        self::assertNull(Notes::of($stored, ['18-3']));
    }

    public function testTheNewestNoteWinsAndAnEmptyTextTakesItOff(): void
    {
        $stored = Notes::set(Notes::set([], ['18-1'], 'old', 'Stefan', 1000), ['18-2'], 'new', 'Stefan', 2000);

        self::assertSame('new', Notes::of($stored, ['18-1', '18-2'])['text'] ?? null);
        self::assertSame([], Notes::set($stored, ['18-1', '18-2'], '   ', 'Stefan', 3000));
    }

    public function testAVeryLongNoteIsCut(): void
    {
        $stored = Notes::set([], ['18-1'], str_repeat('ä', Notes::MAX_LENGTH + 20), 'Stefan', 1000);

        self::assertSame(Notes::MAX_LENGTH, mb_strlen($stored['18-1']['text']));
    }

    public function testOnlyWellFormedNotesYoungerThanTheKeepingTimeStay(): void
    {
        $now = 200 * 86400;
        $kept = Notes::kept([
            '18-1' => ['text' => 'fresh', 'at' => $now - 86400, 'who' => 'Stefan'],
            '18-2' => ['text' => 'old', 'at' => $now - (Notes::KEEP_DAYS + 1) * 86400, 'who' => 'Stefan'],
            '18-3' => 'broken',
            '18-4' => ['text' => '', 'at' => $now],
            7      => ['text' => 'numeric id', 'at' => $now],
        ], $now);

        self::assertSame(['18-1', '7'], array_map('strval', array_keys($kept)));
        self::assertSame('', $kept['7']['who']);
    }
}
