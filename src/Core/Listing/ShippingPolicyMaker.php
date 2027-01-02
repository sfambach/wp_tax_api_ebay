<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use SimpleXMLElement;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;

/**
 * Stefan 07.12.: a private account sees no business policies at eBay, so the module makes the shipping policy itself — the
 * services eBay offers on ebay.de (Metadata getShippingServices, N13; GeteBayDetails only as the way back until 30.06.2027), the opt-in to business policies and the policy with up to two
 * domestic services in his order (1. Großbrief 1,80 €, 2. with tracking 2,90 €). A policy of the same name is updated, never
 * a second one made. Needs the scope sell.account.
 */
final class ShippingPolicyMaker
{
    private const SITE_GERMANY = '77';
    private const COMPATIBILITY_LEVEL = '1193';
    private const PROGRAM = 'SELLING_POLICY_MANAGEMENT';

    public function __construct(
        private readonly Environment $environment,
        private readonly HttpTransport $http,
    ) {
    }

    /**
     * eBay's domestic services on ebay.de that a listing may use.
     *
     * @return array<string, array{name: string, carrier: string}> code → name shown and carrier
     */
    public function services(string $token): array
    {
        // N13 (Plan 2.0): GeteBayDetails is decommissioned on 30.06.2027; the Metadata API answers the same five fields. Until
        // eBay is seen to answer it for this token, the old call stays as the way back — never an empty choice.
        $metadata = $this->send($token, 'GET', '/sell/metadata/v1/shipping/marketplace/' . InventoryClient::MARKETPLACE . '/get_shipping_services');

        if ($metadata->status === 200 && ($fromMetadata = self::servicesOfMetadata($metadata)) !== []) {
            return $fromMetadata;
        }

        $response = $this->http->send(new HttpRequest('POST', $this->environment->apiHost() . '/ws/api.dll', [
            'Content-Type'                   => 'text/xml',
            'X-EBAY-API-CALL-NAME'           => 'GeteBayDetails',
            'X-EBAY-API-SITEID'              => self::SITE_GERMANY,
            'X-EBAY-API-COMPATIBILITY-LEVEL' => self::COMPATIBILITY_LEVEL,
            'X-EBAY-API-IAF-TOKEN'           => $token,
        ], '<?xml version="1.0" encoding="utf-8"?><GeteBayDetailsRequest xmlns="urn:ebay:apis:eBLBaseComponents"><DetailName>ShippingServiceDetails</DetailName></GeteBayDetailsRequest>'));

        return self::servicesOf($response);
    }

    /** @return array<string, array{name: string, carrier: string}> */
    public static function servicesOf(HttpResponse $response): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($xml === false || ! in_array((string) $xml->Ack, ['Success', 'Warning'], true)) {
            throw new EbayApiException(sprintf('Reading the shipping services: HTTP %d', $response->status));
        }

        $out = [];

        foreach ($xml->ShippingServiceDetails ?? [] as $service) {
            if ((string) $service->ValidForSellingFlow !== 'true' || (string) $service->InternationalService === 'true') {
                continue;
            }

            $code = (string) $service->ShippingService;
            $out[$code] = ['name' => trim((string) $service->Description) ?: $code, 'carrier' => trim((string) $service->ShippingCarrier)];
        }

        uasort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * N13: the answer of Metadata `getShippingServices` — `shippingServices[]` with the fields GeteBayDetails had (eBay's
     * migration guide: ShippingService, Description, ValidForSellingFlow, InternationalService, ShippingCarrier); the codes are
     * the same, so policies already written stay valid.
     *
     * @return array<string, array{name: string, carrier: string}>
     */
    public static function servicesOfMetadata(HttpResponse $response): array
    {
        $data = json_decode($response->body, true);
        $out  = [];

        foreach (is_array($data) && is_array($data['shippingServices'] ?? null) ? $data['shippingServices'] : [] as $service) {
            if (! is_array($service) || ($service['validForSellingFlow'] ?? false) !== true || ($service['internationalService'] ?? false) === true) {
                continue;
            }

            $code = trim((string) ($service['shippingService'] ?? ''));

            if ($code !== '') {
                $out[$code] = ['name' => trim((string) ($service['description'] ?? '')) ?: $code, 'carrier' => trim((string) ($service['shippingCarrier'] ?? ''))];
            }
        }

        uasort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Opts in to business policies where needed, then writes the policy.
     *
     * @param list<array{code: string, carrier: string, cost: float}> $services in the order the buyer sees them
     * @return array{id: string, done: string} the policy's id and what was done, fit to show
     */
    public function apply(string $token, string $name, array $services, int $handlingDays = 3): array
    {
        $services = array_values(array_filter($services, static fn (array $s): bool => $s['code'] !== ''));

        if ($name === '' || $services === []) {
            throw new EbayApiException('A shipping policy needs a name and at least one service.');
        }

        $this->optIn($token);
        $body     = self::body($name, $services, $handlingDays);
        $found    = $this->found($token, $name);
        $existing = $found === null ? null : ((string) ($found['fulfillmentPolicyId'] ?? '') ?: null);

        // eBay refuses a PUT that changes nothing (20403 «… identisch mit den im System hinterlegten»).
        if ($existing !== null && self::sameTerms($found, $body)) {
            return ['id' => $existing, 'done' => sprintf('«%s» unchanged', $name)];
        }

        if ($existing !== null) {
            $this->expect($this->send($token, 'PUT', '/sell/account/v1/fulfillment_policy/' . rawurlencode($existing), $body), [200], 'Updating the shipping policy');

            return ['id' => $existing, 'done' => sprintf('«%s» updated', $name)];
        }

        $answer = $this->expect($this->send($token, 'POST', '/sell/account/v1/fulfillment_policy', $body), [200, 201], 'Creating the shipping policy');
        $id     = (string) ($answer['fulfillmentPolicyId'] ?? '');

        return $id !== '' ? ['id' => $id, 'done' => sprintf('«%s» created', $name)] : throw new EbayApiException('Creating the shipping policy: eBay named no id');
    }

    /**
     * The policy's name for a set of methods, the same set always the same name (eBay: at most 64 characters).
     *
     * @param list<string> $names
     */
    public static function nameFor(array $names): string
    {
        $name = 'Taxmod: ' . implode(' + ', $names);

        return mb_strlen($name) <= 64 ? $name : mb_substr($name, 0, 55) . ' #' . substr(md5($name), 0, 6);
    }

    /**
     * @param list<array{code: string, carrier: string, cost: float}> $services
     * @return array<string, mixed>
     */
    public static function body(string $name, array $services, int $handlingDays): array
    {
        $out = [];

        foreach (array_values($services) as $i => $service) {
            $out[] = array_filter([
                'sortOrder'           => $i + 1,
                'shippingCarrierCode' => $service['carrier'],
                'shippingServiceCode' => $service['code'],
                'shippingCost'        => Listing::money(max(0.0, $service['cost'])),
                'freeShipping'        => false,
            ], static fn (mixed $v): bool => $v !== '');
        }

        return [
            'name'            => mb_substr($name, 0, 64),
            'marketplaceId'   => InventoryClient::MARKETPLACE,
            'categoryTypes'   => [['name' => 'ALL_EXCLUDING_MOTORS_VEHICLES']],
            'handlingTime'    => ['value' => max(0, $handlingDays), 'unit' => 'DAY'],
            'shippingOptions' => [['optionType' => 'DOMESTIC', 'costType' => 'FLAT_RATE', 'shippingServices' => $out]],
            // A PUT replaces the whole policy: eBay refuses it when these are missing (20403 «Global shipping field is null»).
            'globalShipping'  => false,
            'localPickup'     => false,
            'pickupDropOff'   => false,
            'freightShipping' => false,
        ];
    }

    /** Whether the account is in the program, read once per maker (Prüftor 22.12.: the call budget). */
    private ?bool $optedIn = null;

    /** Opted in during this run: eBay may refuse the policy API for a while after it. */
    private bool $freshOptIn = false;

    /** Whether the account takes part in business policies (SELLING_POLICY_MANAGEMENT); a read only. */
    public function isOptedIn(string $token): bool
    {
        if ($this->optedIn !== null) {
            return $this->optedIn;
        }

        $answer = $this->expect($this->send($token, 'GET', '/sell/account/v1/program/get_opted_in_programs'), [200], 'Reading the programs');

        foreach ((array) ($answer['programs'] ?? []) as $program) {
            if (($program['programType'] ?? '') === self::PROGRAM) {
                return $this->optedIn = true;
            }
        }

        return $this->optedIn = false;
    }

    /** Business policies need the program SELLING_POLICY_MANAGEMENT; a private account is opted in once. */
    public function optIn(string $token): void
    {
        if ($this->isOptedIn($token)) {
            return;
        }

        $this->expect($this->send($token, 'POST', '/sell/account/v1/program/opt_in', ['programType' => self::PROGRAM]), [200, 204], 'Opting in to business policies');
        $this->optedIn    = true;
        $this->freshOptIn = true;
    }

    private function existing(string $token, string $name, string $kind = 'fulfillment'): ?string
    {
        $policy = $this->found($token, $name, $kind);

        return $policy === null ? null : ((string) ($policy[$kind . 'PolicyId'] ?? '') ?: null);
    }

    /** @return array<string, mixed>|null the policy of that name as eBay keeps it */
    private function found(string $token, string $name, string $kind = 'fulfillment'): ?array
    {
        $answer = $this->expect($this->send($token, 'GET', '/sell/account/v1/' . $kind . '_policy?marketplace_id=' . InventoryClient::MARKETPLACE), [200], 'Reading the ' . $kind . ' policies');

        foreach ((array) ($answer[$kind . 'Policies'] ?? []) as $policy) {
            if (is_array($policy) && mb_strtolower(trim((string) ($policy['name'] ?? ''))) === mb_strtolower(trim($name))) {
                return $policy;
            }
        }

        return null;
    }

    /**
     * Whether eBay's policy already holds what the body would write: handling time and the domestic services with their costs.
     *
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $body
     */
    public static function sameTerms(array $policy, array $body): bool
    {
        return self::terms($policy) === self::terms($body);
    }

    /** @return array{0: int, 1: list<string>} */
    private static function terms(array $policy): array
    {
        $services = [];

        foreach ((array) ($policy['shippingOptions'] ?? []) as $option) {
            if (! is_array($option) || ($option['optionType'] ?? '') !== 'DOMESTIC') {
                continue;
            }

            foreach ((array) ($option['shippingServices'] ?? []) as $service) {
                $services[(int) ($service['sortOrder'] ?? 0)] = (string) ($service['shippingServiceCode'] ?? '') . '|' . number_format((float) ($service['shippingCost']['value'] ?? 0), 2, '.', '');
            }
        }

        ksort($services);

        return [(int) ($policy['handlingTime']['value'] ?? 0), array_values($services)];
    }

    public const PAYMENT_NAME = 'Taxmod: Zahlung über eBay';
    public const RETURN_NAME = 'Taxmod: Privatverkauf, keine Rücknahme';

    /**
     * Stefan 22.12.: a private account has no payment or return policy of its own — the module makes one of each, as it makes the
     * shipping policy: payment through eBay, immediate; a private sale without returns (the offer text says so). Made once, then
     * found by name.
     *
     * @param 'payment'|'return' $kind
     * @return string the policy's id
     */
    public function standing(string $token, string $kind): string
    {
        [$name, $body] = $kind === 'payment' ? [self::PAYMENT_NAME, self::paymentBody()] : [self::RETURN_NAME, self::returnBody()];
        $this->optIn($token);
        $existing = $this->existing($token, $name, $kind);

        if ($existing !== null) {
            return $existing;
        }

        $answer = $this->expect($this->send($token, 'POST', '/sell/account/v1/' . $kind . '_policy', $body), [200, 201], 'Creating the ' . $kind . ' policy');
        $id     = (string) ($answer[$kind . 'PolicyId'] ?? '');

        return $id !== '' ? $id : throw new EbayApiException('Creating the ' . $kind . ' policy: eBay named no id');
    }

    /** @return array<string, mixed> */
    public static function paymentBody(): array
    {
        return [
            'name'          => self::PAYMENT_NAME,
            'marketplaceId' => InventoryClient::MARKETPLACE,
            'categoryTypes' => [['name' => 'ALL_EXCLUDING_MOTORS_VEHICLES']],
            'immediatePay'  => true,
        ];
    }

    /** @return array<string, mixed> */
    public static function returnBody(): array
    {
        return [
            'name'            => self::RETURN_NAME,
            'marketplaceId'   => InventoryClient::MARKETPLACE,
            'categoryTypes'   => [['name' => 'ALL_EXCLUDING_MOTORS_VEHICLES']],
            'returnsAccepted' => false,
        ];
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $token, string $method, string $path, ?array $body = null): HttpResponse
    {
        $headers = [
            'Authorization'           => 'Bearer ' . $token,
            'Accept'                  => 'application/json',
            'Content-Language'        => 'de-DE',
            'X-EBAY-C-MARKETPLACE-ID' => InventoryClient::MARKETPLACE,
        ];

        // eBay refuses a POST without a media type even when it has no body (2005, e.g. publish, withdraw, opt_in).
        if ($body !== null || $method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }

        return $this->http->send(new HttpRequest($method, $this->environment->apiHost() . $path, $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    /**
     * @param list<int> $ok
     * @return array<string, mixed>
     */
    private function expect(HttpResponse $response, array $ok, string $what): array
    {
        if (! in_array($response->status, $ok, true) && $this->freshOptIn) {
            throw new OptInPending($what . ': HTTP ' . $response->status . ' right after the opt-in to business policies.');
        }

        if (! in_array($response->status, $ok, true)) {
            if ($response->status === 403 || $response->status === 401) {
                throw new EbayApiException($what . ': eBay refused (HTTP ' . $response->status . '). Press «Connect again» in the eBay settings.');
            }

            throw EbayApiException::fromResponse($what, $response);
        }

        return $response->body === '' ? [] : $response->json();
    }
}
