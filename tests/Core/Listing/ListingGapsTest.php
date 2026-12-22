<?php declare(strict_types=1);

namespace TaxEbay\Tests\Core\Listing;

use PHPUnit\Framework\TestCase;
use TaxEbay\Core\Api\Environment;
use TaxEbay\Core\Listing\InventoryClient;
use TaxEbay\Core\Listing\ListingGaps;
use TaxEbay\Core\Listing\ShippingPolicyMaker;
use TaxEbay\Tests\Core\ScriptedTransport;
use Taxmod\Core\Http\HttpResponse;

/** Stefan 22.12.: every gap of a listing named at once; a private account gets its payment and return policy from the module. */
final class ListingGapsTest extends TestCase
{
    public function testAllGapsAtOnce(): void
    {
        self::assertSame([ListingGaps::POSTAL_CODE, ListingGaps::SHIPPING, ListingGaps::CATEGORY], ListingGaps::of(false, ' ', false, false));
        self::assertSame([], ListingGaps::of(false, '12345', true, true), 'a postal code makes the location');
        self::assertSame([], ListingGaps::of(true, '', true, true), 'an item location at eBay needs no postal code');
        self::assertSame([ListingGaps::SHIPPING], ListingGaps::of(true, '', false, true));
    }

    public function testMissingPoliciesAreNullNotARefusal(): void
    {
        $http = new ScriptedTransport([
            new HttpResponse(200, '{"paymentPolicies":[]}'),
            new HttpResponse(200, '{"returnPolicies":[]}'),
        ]);

        self::assertSame(['payment' => null, 'return' => null], (new InventoryClient(Environment::Production, $http))->findPolicies('tok', [], ['payment', 'return']));
        self::assertCount(2, $http->sent, 'the shipping policies are not read when the offer brings its methods');
    }

    public function testNoLocationIsNull(): void
    {
        $http = new ScriptedTransport([new HttpResponse(200, '{"locations":[]}')]);

        self::assertNull((new InventoryClient(Environment::Production, $http))->existingLocation('tok'));
    }

    public function testStandingReturnPolicyIsMadeOnceThenFound(): void
    {
        $made = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[{"programType":"SELLING_POLICY_MANAGEMENT"}]}'),
            new HttpResponse(200, '{"returnPolicies":[]}'),
            new HttpResponse(201, '{"returnPolicyId":"R9"}'),
        ]);

        self::assertSame('R9', (new ShippingPolicyMaker(Environment::Production, $made))->standing('tok', 'return'));
        $body = json_decode($made->sent[2]->body, true);
        self::assertSame([false, ShippingPolicyMaker::RETURN_NAME, 'EBAY_DE'], [$body['returnsAccepted'], $body['name'], $body['marketplaceId']]);
        self::assertStringEndsWith('/sell/account/v1/return_policy', $made->sent[2]->url);

        $found = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[{"programType":"SELLING_POLICY_MANAGEMENT"}]}'),
            new HttpResponse(200, '{"paymentPolicies":[{"paymentPolicyId":"P7","name":"' . ShippingPolicyMaker::PAYMENT_NAME . '"}]}'),
        ]);

        self::assertSame('P7', (new ShippingPolicyMaker(Environment::Production, $found))->standing('tok', 'payment'));
        self::assertCount(2, $found->sent, 'found by name, nothing made');
    }

    /** Prüftor 22.12.: the programs are read once per listing, however many policies follow. */
    public function testProgramsAreReadOnce(): void
    {
        $http  = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[{"programType":"SELLING_POLICY_MANAGEMENT"}]}'),
            new HttpResponse(200, '{"paymentPolicies":[{"paymentPolicyId":"P7","name":"' . ShippingPolicyMaker::PAYMENT_NAME . '"}]}'),
            new HttpResponse(200, '{"returnPolicies":[{"returnPolicyId":"R7","name":"' . ShippingPolicyMaker::RETURN_NAME . '"}]}'),
        ]);
        $maker = new ShippingPolicyMaker(Environment::Production, $http);

        self::assertTrue($maker->isOptedIn('tok'));
        $maker->optIn('tok');
        self::assertSame(['P7', 'R7'], [$maker->standing('tok', 'payment'), $maker->standing('tok', 'return')]);
        self::assertCount(3, $http->sent);
    }

    /** Prüftor 22.12.: right after a fresh opt-in a refused policy call is «try again later», not eBay's raw answer. */
    public function testRefusalRightAfterTheOptInIsPending(): void
    {
        $http  = new ScriptedTransport([
            new HttpResponse(200, '{"programs":[]}'),
            new HttpResponse(200, ''),
            new HttpResponse(400, '{"errors":[{"message":"User is not eligible for Business Policy."}]}'),
        ]);
        $maker = new ShippingPolicyMaker(Environment::Production, $http);

        self::assertFalse($maker->isOptedIn('tok'));
        $this->expectException(\TaxEbay\Core\Listing\OptInPending::class);
        $maker->standing('tok', 'payment');
    }
}
