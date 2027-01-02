<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\ShippingPolicyMaker;
use TaxEbay\Tests\Core\ScriptedTransport;
use Taxmod\Core\Http\HttpResponse;

/** Stefan 07.12.: a private account sees no business policies; the module makes them from the methods chosen at the offer. */
final class ShippingPolicyMakerTest extends TestCase
{
    private const SERVICES = [
        ['code' => 'DE_DeutschePostBrief', 'carrier' => 'DeutschePost', 'cost' => 1.8],
        ['code' => 'DE_DHLPaket', 'carrier' => 'DHL', 'cost' => 2.9],
    ];

    public function testServicesAreTheDomesticOnesValidForSelling(): void
    {
        $xml = '<?xml version="1.0"?><GeteBayDetailsResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Success</Ack>'
            . '<ShippingServiceDetails><ShippingService>DE_DHLPaket</ShippingService><Description>DHL Paket</Description><ShippingCarrier>DHL</ShippingCarrier><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails>'
            . '<ShippingServiceDetails><ShippingService>DE_DeutschePostBrief</ShippingService><Description>Deutsche Post Brief</Description><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails>'
            . '<ShippingServiceDetails><ShippingService>DE_Old</ShippingService><Description>Alt</Description><ValidForSellingFlow>false</ValidForSellingFlow></ShippingServiceDetails>'
            . '<ShippingServiceDetails><ShippingService>DE_Intl</ShippingService><Description>Welt</Description><InternationalService>true</InternationalService><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails>'
            . '</GeteBayDetailsResponse>';

        self::assertSame([
            'DE_DeutschePostBrief' => ['name' => 'Deutsche Post Brief', 'carrier' => ''],
            'DE_DHLPaket'          => ['name' => 'DHL Paket', 'carrier' => 'DHL'],
        ], ShippingPolicyMaker::servicesOf(new HttpResponse(200, $xml)));
    }

    public function testMetadataServicesAreTheDomesticOnesValidForSelling(): void
    {
        $json = '{"shippingServices":[{"shippingService":"DE_DHLPaket","description":"DHL Paket","shippingCarrier":"DHL","validForSellingFlow":true},'
            . '{"shippingService":"DE_DeutschePostBrief","description":"Deutsche Post Brief","validForSellingFlow":true},'
            . '{"shippingService":"DE_Old","description":"Alt","validForSellingFlow":false},'
            . '{"shippingService":"DE_Intl","description":"Welt","internationalService":true,"validForSellingFlow":true}]}';

        self::assertSame([
            'DE_DeutschePostBrief' => ['name' => 'Deutsche Post Brief', 'carrier' => ''],
            'DE_DHLPaket'          => ['name' => 'DHL Paket', 'carrier' => 'DHL'],
        ], ShippingPolicyMaker::servicesOfMetadata(new HttpResponse(200, $json)));
    }

    public function testServicesAskTheMetadataApiFirstAndFallBack(): void
    {
        $xml  = '<?xml version="1.0"?><GeteBayDetailsResponse xmlns="urn:ebay:apis:eBLBaseComponents"><Ack>Success</Ack>'
            . '<ShippingServiceDetails><ShippingService>DE_DHLPaket</ShippingService><Description>DHL Paket</Description><ValidForSellingFlow>true</ValidForSellingFlow></ShippingServiceDetails></GeteBayDetailsResponse>';
        $http = new ScriptedTransport([new HttpResponse(200, '{"shippingServices":[{"shippingService":"DE_DHLPaket","description":"DHL Paket","validForSellingFlow":true}]}')]);

        self::assertSame(['DE_DHLPaket'], array_keys((new ShippingPolicyMaker(Environment::Production, $http))->services('tok')));
        self::assertStringEndsWith('/sell/metadata/v1/shipping/marketplace/EBAY_DE/get_shipping_services', $http->sent[0]->url);
        self::assertCount(1, $http->sent);

        $http = new ScriptedTransport([new HttpResponse(403, '{}'), new HttpResponse(200, $xml)]);

        self::assertSame(['DE_DHLPaket'], array_keys((new ShippingPolicyMaker(Environment::Production, $http))->services('tok')));
        self::assertCount(2, $http->sent);
    }

    public function testOptsInThenCreatesThePolicyInHisOrder(): void
    {
        $http = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[]}'),
            new HttpResponse(200, '{}'),
            new HttpResponse(200, '{"fulfillmentPolicies":[]}'),
            new HttpResponse(201, '{"fulfillmentPolicyId":"F9"}'),
        ]);
        $name = ShippingPolicyMaker::nameFor(['Großbrief', 'DHL Paket']);

        self::assertSame('F9', (new ShippingPolicyMaker(Environment::Production, $http))->apply('tok', $name, self::SERVICES)['id']);
        self::assertStringEndsWith('/program/opt_in', $http->sent[1]->url);
        $body = json_decode($http->sent[3]->body, true);
        self::assertSame('Taxmod: Großbrief + DHL Paket', $body['name']);
        $services = $body['shippingOptions'][0]['shippingServices'];
        self::assertSame([[1, 'DE_DeutschePostBrief', '1.80'], [2, 'DE_DHLPaket', '2.90']], array_map(static fn (array $s): array => [$s['sortOrder'], $s['shippingServiceCode'], $s['shippingCost']['value']], $services));
    }

    public function testThePolicyOfTheSameNameIsUpdatedNotDoubled(): void
    {
        $http = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[{"programType":"SELLING_POLICY_MANAGEMENT"}]}'),
            new HttpResponse(200, '{"fulfillmentPolicies":[{"fulfillmentPolicyId":"F3","name":"taxmod: großbrief"}]}'),
            new HttpResponse(200, '{}'),
        ]);

        self::assertSame('F3', (new ShippingPolicyMaker(Environment::Production, $http))->apply('tok', 'Taxmod: Großbrief', [self::SERVICES[0]])['id']);
        self::assertSame('PUT', $http->sent[2]->method);
        $body = json_decode($http->sent[2]->body, true);
        self::assertFalse($body['globalShipping']);
        self::assertFalse($body['localPickup']);
        self::assertFalse($body['pickupDropOff']);
        self::assertFalse($body['freightShipping']);
    }

    public function testAnUnchangedPolicyIsNotWrittenAgain(): void
    {
        $body   = ShippingPolicyMaker::body('Taxmod: Großbrief', [self::SERVICES[0]], 3);
        $policy = ['fulfillmentPolicyId' => 'F3', 'name' => 'Taxmod: Großbrief'] + $body;
        $http   = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[{"programType":"SELLING_POLICY_MANAGEMENT"}]}'),
            new HttpResponse(200, (string) json_encode(['fulfillmentPolicies' => [$policy]])),
        ]);

        $answer = (new ShippingPolicyMaker(Environment::Production, $http))->apply('tok', 'Taxmod: Großbrief', [self::SERVICES[0]]);
        self::assertSame('F3', $answer['id']);
        self::assertCount(2, $http->sent);
        self::assertFalse(ShippingPolicyMaker::sameTerms($policy, ShippingPolicyMaker::body('Taxmod: Großbrief', [['code' => self::SERVICES[0]['code'], 'carrier' => '', 'cost' => 9.99]], 3)));
    }

    public function testALongNameStaysUniqueWithin64(): void
    {
        $name = ShippingPolicyMaker::nameFor(array_fill(0, 6, 'Deutsche Post Großbrief'));
        self::assertLessThanOrEqual(64, mb_strlen($name));
        self::assertNotSame($name, ShippingPolicyMaker::nameFor(array_fill(0, 7, 'Deutsche Post Großbrief')));
    }
}
