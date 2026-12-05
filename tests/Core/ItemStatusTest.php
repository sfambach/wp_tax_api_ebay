<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\CachedItemStatus;
use TaxEbay\Core\Listing\ItemStatusClient;
use Taxmod\Core\Http\HttpResponse;

final class ItemStatusTest extends TestCase
{
    private function ask(HttpResponse $answer, ?ScriptedTransport &$http = null): string
    {
        $http = new ScriptedTransport([$answer]);

        return (new ItemStatusClient(Environment::Production, $http))->status('t', '123456789012', 1_000_000);
    }

    public function testInStockIsActive(): void
    {
        self::assertSame('active', $this->ask(new HttpResponse(200, '{"estimatedAvailabilities":[{"estimatedAvailabilityStatus":"IN_STOCK"}]}'), $http));
        self::assertSame('https://api.ebay.com/buy/browse/v1/item/get_item_by_legacy_id?legacy_item_id=123456789012', $http->sent[0]->url);
        self::assertSame('EBAY_DE', $http->sent[0]->headers['X-EBAY-C-MARKETPLACE-ID']);
    }

    public function testSoldOutIsEnded(): void
    {
        self::assertSame('ended', $this->ask(new HttpResponse(200, '{"estimatedAvailabilities":[{"estimatedAvailabilityStatus":"OUT_OF_STOCK"}]}')));
    }

    public function testPastEndDateIsEnded(): void
    {
        self::assertSame('ended', $this->ask(new HttpResponse(200, '{"itemEndDate":"1970-01-01T00:00:00.000Z"}')));
    }

    public function testNotFoundIsEnded(): void
    {
        self::assertSame('ended', $this->ask(new HttpResponse(404, '')));
        self::assertSame('ended', $this->ask(new HttpResponse(400, '{"errors":[{"errorId":11001}]}')));
    }

    public function testOtherFailureThrows(): void
    {
        $this->expectException(EbayApiException::class);
        $this->ask(new HttpResponse(500, '{"errors":[{"errorId":12000}]}'));
    }

    public function testRefusesNonNumbers(): void
    {
        $this->expectException(EbayApiException::class);
        (new ItemStatusClient(Environment::Production, new ScriptedTransport([])))->status('t', '../x', 0);
    }

    public function testFailureIsCachedTenMinutesAsUnknown(): void
    {
        $store = [];
        $asked = 0;
        $cache = new CachedItemStatus(
            static fn (string $id): mixed => $store[$id][0] ?? false,
            static function (string $id, string $status, int $ttl) use (&$store): void {
                $store[$id] = [$status, $ttl];
            },
            static function () use (&$asked): string {
                $asked++;

                throw new EbayApiException('down');
            },
        );

        try {
            $cache->of('123456789012');
            self::fail('expected the failure');
        } catch (EbayApiException) {
        }

        self::assertSame(['unknown', 600], $store['123456789012']);
        $again = new CachedItemStatus(static fn (string $id): mixed => $store[$id][0] ?? false, static function (): void {
        }, static function () use (&$asked): string {
            $asked++;

            return 'active';
        });
        self::assertNull($again->of('123456789012'));
        self::assertSame(1, $asked);
    }

    public function testEndedIsCachedOneDay(): void
    {
        $store = [];
        $cache = new CachedItemStatus(static fn (): mixed => false, static function (string $id, string $status, int $ttl) use (&$store): void {
            $store[$id] = [$status, $ttl];
        }, static fn (): string => 'ended');

        self::assertSame('ended', $cache->of('123456789012'));
        self::assertSame(['ended', 86400], $store['123456789012']);
    }
}
