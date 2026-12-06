<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\CombinedShipping;
use TaxEbay\Tests\Core\ScriptedTransport;
use Taxmod\Core\Http\HttpResponse;

/** Shop S2: his postage scale (+0,30 € each further article, at most 5,90 €) as eBay's combined shipping. */
final class CombinedShippingTest extends TestCase
{
    public function testCreatesBothRulesWhenNoneExists(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '{}'), new HttpResponse(204, ''), new HttpResponse(204, '')]);
        $done = (new CombinedShipping(Environment::Production, $http))->apply('t', 0.30, 5.90);

        self::assertCount(3, $http->sent);
        self::assertSame('GET', $http->sent[0]->method);
        self::assertStringEndsWith('/sell/account/v2/combined_shipping_rules/create_flat_shipping_rules', $http->sent[1]->url);
        self::assertSame(CombinedShipping::flatBody(0.30), json_decode($http->sent[1]->body, true));
        self::assertSame('0.30', json_decode($http->sent[1]->body, true)['flatShippingRule']['combinedShippingRules'][0]['eachAdditionalAmount']['value']);
        self::assertStringEndsWith('/create_promotional_shipping_rule', $http->sent[2]->url);
        self::assertSame(['value' => '5.90', 'currency' => 'EUR'], json_decode($http->sent[2]->body, true)['promotionalShippingRule']['shippingCost']);
        self::assertSame(['each additional 0.30 EUR (created)', 'at most 5.90 EUR per order (created)'], $done);
    }

    public function testUpdatesHisOwnRule(): void
    {
        $rules = ['flatShippingRule' => ['combinedShippingRuleType' => 'EACH_ADDITIONAL_AMOUNT', 'combinedShippingRules' => [
            ['combinedShippingRuleId' => '77', 'combinedShippingRuleName' => 'Anderes'],
            ['combinedShippingRuleId' => '88', 'combinedShippingRuleName' => CombinedShipping::RULE_NAME],
        ]], 'promotionalShippingRule' => ['combinedShippingRuleType' => 'MAXIMUM_SHIPPING_COST_PER_ORDER']];
        $http  = new ScriptedTransport([new HttpResponse(200, (string) json_encode($rules)), new HttpResponse(204, ''), new HttpResponse(204, '')]);
        (new CombinedShipping(Environment::Production, $http))->apply('t', 0.30, 5.90);

        self::assertStringEndsWith('/update_flat_shipping_rules', $http->sent[1]->url);
        self::assertSame('88', json_decode($http->sent[1]->body, true)['flatShippingRule']['combinedShippingRules'][0]['combinedShippingRuleId']);
        self::assertStringEndsWith('/update_promotional_shipping_rule', $http->sent[2]->url);
    }

    public function testNoCapNoMaximumRule(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '{}'), new HttpResponse(204, '')]);
        (new CombinedShipping(Environment::Production, $http))->apply('t', 0.30, 0.0);

        self::assertCount(2, $http->sent);
    }
}
