<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\InventoryClient;
use TaxEbay\Core\Listing\Listing;
use TaxEbay\Core\Listing\ListingText;
use Taxmod\Core\Http\HttpResponse;

/** INF-074, D-977: an offer prepared unpublished, listed on his click, ended and taken back. */
final class ListingTest extends TestCase
{
    private const POLICIES = ['fulfillment' => 'F1', 'payment' => 'P1', 'return' => 'R1'];

    private static function listing(?float $postage = 2.9): Listing
    {
        return new Listing(4711, 'Voltage Blaster Platine', '<p>Text</p>', 5, 2.0, $postage, ['https://www.fambach.net/a.jpg'], '', 'NEW');
    }

    public function testPrepareWritesTheItemAndCreatesAnUnpublishedOffer(): void
    {
        $http   = new ScriptedTransport([new HttpResponse(204, ''), new HttpResponse(404, ''), new HttpResponse(201, '{"offerId":"9001"}')]);
        $client = new InventoryClient(Environment::Production, $http);

        self::assertSame('9001', $client->prepare('tok', self::listing(), 'taxmod', '1234', self::POLICIES));
        self::assertSame('PUT', $http->sent[0]->method);
        self::assertStringEndsWith('/sell/inventory/v1/inventory_item/taxmod-4711', $http->sent[0]->url);
        $item = json_decode($http->sent[0]->body, true);
        self::assertSame(5, $item['availability']['shipToLocationAvailability']['quantity']);
        self::assertSame(['Markenlos'], $item['product']['aspects']['Marke']);
        self::assertSame('de-DE', $http->sent[0]->headers['Content-Language']);

        $offer = json_decode($http->sent[2]->body, true);
        self::assertSame('POST', $http->sent[2]->method);
        self::assertSame('EBAY_DE', $offer['marketplaceId']);
        self::assertSame('FIXED_PRICE', $offer['format']);
        self::assertSame(['value' => '2.00', 'currency' => 'EUR'], $offer['pricingSummary']['price']);
        self::assertSame('2.90', $offer['listingPolicies']['shippingCostOverrides'][0]['shippingCost']['value']);
        self::assertSame('F1', $offer['listingPolicies']['fulfillmentPolicyId']);
        self::assertStringNotContainsString('publish', implode(' ', array_map(static fn ($r) => $r->url, $http->sent)));
    }

    public function testASystemErrorOnTheItemIsTriedOnceMore(): void
    {
        $error  = '{"errors":[{"errorId":25001,"message":"Ein Systemfehler ist aufgetreten. Interner Core Inventory Service-Fehler"}]}';
        $http   = new ScriptedTransport([new HttpResponse(500, $error), new HttpResponse(204, ''), new HttpResponse(404, ''), new HttpResponse(201, '{"offerId":"9001"}')]);
        $client = new InventoryClient(Environment::Production, $http, static function (): void {
        });

        self::assertSame('9001', $client->prepare('tok', self::listing(), 'taxmod', '1234', self::POLICIES));
        self::assertSame('PUT', $http->sent[1]->method);
        self::assertStringEndsWith('/inventory_item/taxmod-4711', $http->sent[1]->url);
    }

    public function testASecondSystemErrorNamesEbaysDetails(): void
    {
        $error  = '{"errors":[{"errorId":25001,"message":"System error","longMessage":"Internal error","parameters":[{"name":"text","value":"imageUrls"}]}]}';
        $client = new InventoryClient(Environment::Production, new ScriptedTransport([new HttpResponse(500, $error), new HttpResponse(500, $error)]), static function (): void {
        });

        $this->expectException(EbayApiException::class);
        $this->expectExceptionMessage('Writing the item taxmod-4711: HTTP 500 System error (eBay 25001; Internal error; text imageUrls)');
        $client->prepare('tok', self::listing(), 'taxmod', '1234', self::POLICIES);
    }

    public function testASystemErrorOnPublishIsNotRepeated(): void
    {
        $http   = new ScriptedTransport([new HttpResponse(500, '{"errors":[{"errorId":25001,"message":"x"}]}')]);
        $client = new InventoryClient(Environment::Production, $http, static function (): void {
        });

        try {
            $client->publish('tok', '77');
            self::fail('expected a refusal');
        } catch (EbayApiException) {
            self::assertCount(1, $http->sent);
        }
    }

    public function testPrepareUpdatesTheOfferOfTheSameRecord(): void
    {
        $http   = new ScriptedTransport([new HttpResponse(204, ''), new HttpResponse(200, '{"offers":[{"offerId":"77"}]}'), new HttpResponse(204, '')]);
        $client = new InventoryClient(Environment::Production, $http);

        self::assertSame('77', $client->prepare('tok', self::listing(null), 'taxmod', '1234', self::POLICIES));
        self::assertSame('PUT', $http->sent[2]->method);
        self::assertStringEndsWith('/offer/77', $http->sent[2]->url);
        self::assertArrayNotHasKey('shippingCostOverrides', json_decode($http->sent[2]->body, true)['listingPolicies']);
    }

    public function testPublishWithdrawAndDelete(): void
    {
        $http   = new ScriptedTransport([new HttpResponse(200, '{"listingId":"206300000001"}'), new HttpResponse(200, '{}'), new HttpResponse(204, ''), new HttpResponse(404, '')]);
        $client = new InventoryClient(Environment::Production, $http);

        self::assertSame('206300000001', $client->publish('tok', '77'));
        $client->withdraw('tok', '77');
        $client->delete('tok', '77', 'taxmod-4711');
        self::assertStringEndsWith('/offer/77/publish', $http->sent[0]->url);
        self::assertSame('application/json', $http->sent[0]->headers['Content-Type'] ?? null);
        self::assertSame('application/json', $http->sent[1]->headers['Content-Type'] ?? null);
        self::assertArrayNotHasKey('Content-Type', $http->sent[2]->headers);
        self::assertStringEndsWith('/offer/77/withdraw', $http->sent[1]->url);
        self::assertSame('DELETE', $http->sent[2]->method);
        self::assertStringEndsWith('/inventory_item/taxmod-4711', $http->sent[3]->url);
    }

    public function testMissingRightsAskToConnectAgain(): void
    {
        $client = new InventoryClient(Environment::Production, new ScriptedTransport([new HttpResponse(403, '{}')]));

        $this->expectException(EbayApiException::class);
        $this->expectExceptionMessage('Connect again');
        $client->publish('tok', '77');
    }

    public function testPoliciesByNameElseDefaultElseFirst(): void
    {
        $http = new ScriptedTransport([
            new HttpResponse(200, '{"fulfillmentPolicies":[{"fulfillmentPolicyId":"F1","name":"Paket"},{"fulfillmentPolicyId":"F2","name":"Brief Platinen"}]}'),
            new HttpResponse(200, '{"paymentPolicies":[{"paymentPolicyId":"P1","name":"a"},{"paymentPolicyId":"P2","name":"b","categoryTypes":[{"name":"ALL_EXCLUDING_MOTORS_VEHICLES","default":true}]}]}'),
            new HttpResponse(200, '{"returnPolicies":[{"returnPolicyId":"R1","name":"keine"}]}'),
        ]);

        self::assertSame(['fulfillment' => 'F2', 'domestic' => 0, 'payment' => 'P2', 'return' => 'R1'], (new InventoryClient(Environment::Production, $http))->policies('tok', ['fulfillment' => 'platinen']));
    }

    private const TWO_SERVICES = '{"fulfillmentPolicies":[{"fulfillmentPolicyId":"F1","name":"Paket","categoryTypes":[{"default":true}]},'
        . '{"fulfillmentPolicyId":"F2","name":"Platine Brief","shippingOptions":[{"optionType":"DOMESTIC","shippingServices":['
        . '{"sortOrder":2,"shippingServiceCode":"DE_DHLPaket"},{"sortOrder":1,"shippingServiceCode":"DE_DeutschePostBrief"}]},'
        . '{"optionType":"INTERNATIONAL","shippingServices":[{"sortOrder":1,"shippingServiceCode":"DE_X"}]}]}]}';

    public function testPoliciesCountTheDomesticServicesOfTheChosenOne(): void
    {
        $http = new ScriptedTransport([
            new HttpResponse(200, self::TWO_SERVICES),
            new HttpResponse(200, '{"paymentPolicies":[{"paymentPolicyId":"P1","name":"a"}]}'),
            new HttpResponse(200, '{"returnPolicies":[{"returnPolicyId":"R1","name":"keine"}]}'),
        ]);

        self::assertSame(2, (new InventoryClient(Environment::Production, $http))->policies('tok', ['fulfillment' => 'platine'])['domestic']);
        self::assertArrayNotHasKey('shippingCostOverrides', self::listing()->withoutPostage()->offer('EBAY_DE', 'taxmod', '1', self::POLICIES)['listingPolicies']);
    }

    public function testLocationReusesHisFirstOrCreatesOne(): void
    {
        $found = new ScriptedTransport([new HttpResponse(200, '{"locations":[{"merchantLocationKey":"home","merchantLocationStatus":"ENABLED"}]}')]);
        self::assertSame('home', (new InventoryClient(Environment::Production, $found))->location('tok', '', ''));

        $none = new ScriptedTransport([new HttpResponse(200, '{"locations":[]}'), new HttpResponse(204, '')]);
        self::assertSame(InventoryClient::LOCATION, (new InventoryClient(Environment::Production, $none))->location('tok', '12345', 'Ort'));
        self::assertSame('12345', json_decode($none->sent[1]->body, true)['location']['address']['postalCode']);
    }

    public function testTextRefusesAddressesButNotAProjectName(): void
    {
        self::assertSame([], ListingText::offending("Auf GitHub heißt es «necroware/voltage-blaster». Suche nach «Stefan's WebBlog»."));
        self::assertSame(['https://', 'www.', 'fambach.net'], ListingText::offending('Siehe https://www.fambach.net'));
        self::assertNotSame([], ListingText::offending('github.com/necroware'));
    }

    public function testALinkToEbayItselfIsAllowedAndClickable(): void
    {
        $text = 'Schau in [meine anderen Angebote](https://www.ebay.de/sch/i.html?_ssn=sfa_1&x=2).';

        self::assertSame([], ListingText::offending($text));
        self::assertSame('<p>Schau in <a href="https://www.ebay.de/sch/i.html?_ssn=sfa_1&amp;x=2">meine anderen Angebote</a>.</p>', ListingText::html($text));
        self::assertNotSame([], ListingText::offending('[hier](https://www.fambach.net/x)'));
        self::assertNotSame([], ListingText::offending('[hier](http://www.ebay.de/x)'));
        self::assertNotSame([], ListingText::offending('[hier](https://ebay.de.evil.com/x)'));
        self::assertSame('<p>[a](https://www.fambach.net/x)</p>', ListingText::html('[a](https://www.fambach.net/x)'));
        self::assertSame('https://www.ebay.de/sch/i.html?_ssn=a%20b', ListingText::sellerItems(' a b '));
        self::assertSame('', ListingText::sellerItems(''));
    }

    public function testTextBecomesSmallEscapedHtml(): void
    {
        self::assertSame('<p><strong>Kopf</strong><br>Zeile &lt;b&gt;</p><ul><li>a</li><li>b</li></ul>', ListingText::html("**Kopf**\nZeile <b>\n\n- a\n- b"));
    }
}
