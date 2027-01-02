<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\InventoryClient;
use TaxEbay\Core\Listing\SkuReviser;
use TaxEbay\Tests\Core\ScriptedTransport;
use Taxmod\Core\Http\HttpResponse;

/** Stefan 02.01.2027: a listing made by hand gets the module's SKU and is taken over; it keeps running. */
final class MigrateTest extends TestCase
{
    public function testTheListingBecomesAnOffer(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '{"responses":[{"statusCode":200,"listingId":"205896394161","inventoryItems":[{"sku":"taxmod-5","offerId":"77"}]}]}')]);

        self::assertSame(['sku' => 'taxmod-5', 'offer_id' => '77'], (new InventoryClient(Environment::Production, $http))->migrate('tok', '205896394161'));
        self::assertStringEndsWith('/sell/inventory/v1/bulk_migrate_listing', $http->sent[0]->url);
        self::assertSame(['requests' => [['listingId' => '205896394161']]], json_decode($http->sent[0]->body, true));
    }

    public function testARefusalNamesEbaysWords(): void
    {
        $http = new ScriptedTransport([new HttpResponse(207, '{"responses":[{"statusCode":400,"listingId":"1","errors":[{"errorId":25002,"longMessage":"This listing does not have a valid business policy."}]}]}')]);

        $this->expectException(EbayApiException::class);
        $this->expectExceptionMessage('does not have a valid business policy. (25002)');
        (new InventoryClient(Environment::Production, $http))->migrate('tok', '1');
    }

    public function testTheSkuGoesOverTheTradingApi(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '<?xml version="1.0"?><ReviseFixedPriceItemResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Success</Ack></ReviseFixedPriceItemResponse>')]);

        (new SkuReviser(Environment::Production, $http))->setSku('tok', '205896394161', 'taxmod-5');
        self::assertSame('ReviseFixedPriceItem', $http->sent[0]->headers['X-EBAY-API-CALL-NAME']);
        self::assertStringContainsString('<ItemID>205896394161</ItemID><SKU>taxmod-5</SKU>', $http->sent[0]->body);
    }

    public function testARefusedSkuIsNamed(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '<?xml version="1.0"?><ReviseFixedPriceItemResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Failure</Ack><Errors><SeverityCode>Error</SeverityCode><LongMessage>Item not found.</LongMessage></Errors></ReviseFixedPriceItemResponse>')]);

        $this->expectExceptionMessage('Item not found.');
        (new SkuReviser(Environment::Production, $http))->setSku('tok', '205896394161', 'taxmod-5');
    }

    public function testNoOfferIsSaidInGerman(): void
    {
        $http = new ScriptedTransport([new HttpResponse(207, '{"responses":[{"statusCode":200,"listingId":"1","inventoryItems":[{"sku":"taxmod-5"}]}]}')]);

        $this->expectExceptionMessage('Übernahme des Angebots 1: eBay hat kein Angebot genannt');
        (new InventoryClient(Environment::Production, $http))->migrate('tok', '1');
    }

    public function testAnHttpRefusalOfTheTakeoverIsSaidInGerman(): void
    {
        $http = new ScriptedTransport([new HttpResponse(400, '{"errors":[{"errorId":25001,"message":"System error"}]}')]);

        $this->expectExceptionMessage('Übernahme des Angebots 1');
        (new InventoryClient(Environment::Production, $http))->migrate('tok', '1');
    }

    public function testAWrongItemNumberIsSaidInGerman(): void
    {
        $this->expectExceptionMessage('«12ab» ist keine eBay-Artikelnummer.');
        (new SkuReviser(Environment::Production, new ScriptedTransport([])))->setSku('tok', '12ab', 'taxmod-5');
    }
}
