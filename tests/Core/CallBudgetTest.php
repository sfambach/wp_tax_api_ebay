<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\CallBudget;
use TaxEbay\Core\Api\CallLedger;
use TaxEbay\Core\Api\EbayApiException;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;

final class CallBudgetTest extends TestCase
{
    private function ledger(): CallLedger
    {
        return new class implements CallLedger {
            /** @var array<string, array<string, int>> */
            public array $days = [];

            public function counts(string $day): array
            {
                return $this->days[$day] ?? [];
            }

            public function store(string $day, array $counts): void
            {
                $this->days[$day] = $counts;
            }
        };
    }

    public function testCountsEachCallByApi(): void
    {
        $ledger = $this->ledger();
        $budget = new CallBudget(new ScriptedTransport([new HttpResponse(200, ''), new HttpResponse(200, '')]), $ledger, '2026-10-21');

        $budget->send(new HttpRequest('POST', 'https://api.ebay.com/ws/api.dll'));
        $budget->send(new HttpRequest('POST', 'https://api.ebay.com/identity/v1/oauth2/token'));

        self::assertSame(['trading' => 1, 'oauth' => 1], $ledger->counts('2026-10-21'));
    }

    public function testRefusesBeforeTheCapWithoutCallingEbay(): void
    {
        $ledger = $this->ledger();
        $ledger->store('2026-10-21', ['trading' => CallBudget::CAPS['trading']]);
        $http = new ScriptedTransport([]);

        try {
            (new CallBudget($http, $ledger, '2026-10-21'))->send(new HttpRequest('POST', 'https://api.ebay.com/ws/api.dll'));
            self::fail('no refusal');
        } catch (EbayApiException $refusal) {
            self::assertStringContainsString('Daily cap for the trading API', $refusal->getMessage());
        }

        self::assertSame([], $http->sent);
    }

    public function testANewDayStartsFromZero(): void
    {
        $ledger = $this->ledger();
        $ledger->store('2026-10-20', ['trading' => CallBudget::CAPS['trading']]);

        (new CallBudget(new ScriptedTransport([new HttpResponse(200, '')]), $ledger, '2026-10-21'))->send(new HttpRequest('POST', 'https://api.ebay.com/ws/api.dll'));

        self::assertSame(['trading' => 1], $ledger->counts('2026-10-21'));
    }

    public function testRateLimitAnswerIsAFailure(): void
    {
        $this->expectExceptionMessage('HTTP 429');
        (new CallBudget(new ScriptedTransport([new HttpResponse(429, '')]), $this->ledger(), 'd'))->send(new HttpRequest('GET', 'https://apiz.ebay.com/commerce/identity/v1/user/'));
    }

    public function testEveryHostTheModuleCallsHasABudget(): void
    {
        foreach ([
            'https://api.ebay.com/identity/v1/oauth2/token'                => 'oauth',
            'https://apiz.ebay.com/commerce/identity/v1/user/'             => 'identity',
            'https://api.sandbox.ebay.com/ws/api.dll'                      => 'trading',
            'https://api.ebay.com/sell/fulfillment/v1/order?limit=200'     => 'fulfillment',
            'https://api.ebay.com/post-order/v2/inquiry/search?order_id=1' => 'postorder',
            'https://api.ebay.com/sell/inventory/v1/offer?sku=taxmod-1'    => 'inventory',
            'https://api.ebay.com/sell/account/v1/payment_policy'          => 'account',
            'https://api.ebay.com/commerce/taxonomy/v1/category_tree/77'   => 'taxonomy',
            'https://api.ebay.com/buy/browse/v1/item/get_item_by_legacy_id?legacy_item_id=123456789012' => 'browse',
            'https://api.ebay.com/sell/metadata/v1/shipping/marketplace/EBAY_DE/get_shipping_services' => 'metadata',
        ] as $url => $family) {
            self::assertSame($family, CallBudget::family($url));
        }
    }
}
