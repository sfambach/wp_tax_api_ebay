<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpResponse;
use Taxmod\Core\Http\HttpTransport;

/**
 * His postage scale as eBay's combined shipping (Shop S2, Shop-Konzept «Versandstaffel»: 2,90 € for the first article, +0,30 €
 * for each further one, at most 5,90 €) through the Sell Account API v2 (`combined_shipping_rules`, since 2026-02): a flat rule
 * «each additional amount» and a promotional rule «maximum shipping cost per order». An existing rule of the same kind is
 * updated, never a second one made. Needs the scope sell.account. The first article's postage stays at the offer.
 *
 * ⚠️ Field names follow eBay's specification (account_api_v2.json); not measured against a live account yet.
 */
final class CombinedShipping
{
    public const RULE_NAME = 'Taxmod Versandstaffel';
    public const EACH_ADDITIONAL = 'EACH_ADDITIONAL_AMOUNT';
    public const MAXIMUM = 'MAXIMUM_SHIPPING_COST_PER_ORDER';
    private const BASE = '/sell/account/v2/combined_shipping_rules';

    public function __construct(
        private readonly Environment $environment,
        private readonly HttpTransport $http,
    ) {
    }

    /** @return array<string, mixed> eBay's rules as they stand */
    public function rules(string $token): array
    {
        return $this->expect($this->send($token, 'GET', self::BASE), [200], 'Reading the combined shipping rules');
    }

    /**
     * Sets the scale: each further article costs $step, the order at most $cap (0 = no cap). Answers what was done, one line per
     * rule.
     *
     * @return list<string>
     */
    public function apply(string $token, float $step, float $cap): array
    {
        $current = $this->rules($token);
        $done    = [];
        $flatId  = self::ruleId($current['flatShippingRule'] ?? null, self::EACH_ADDITIONAL);
        $flat    = self::flatBody($step, $flatId);

        $this->expect($this->send($token, 'POST', self::BASE . ($flatId === null ? '/create_flat_shipping_rules' : '/update_flat_shipping_rules'), $flat), [200, 201, 204], 'Writing the flat rule');
        $done[] = sprintf('each additional %s EUR (%s)', Listing::money(max(0.0, $step))['value'], $flatId === null ? 'created' : 'updated');

        if ($cap > 0) {
            $existing = self::hasPromotional($current['promotionalShippingRule'] ?? null);
            $this->expect($this->send($token, 'POST', self::BASE . ($existing ? '/update_promotional_shipping_rule' : '/create_promotional_shipping_rule'), self::capBody($cap)), [200, 201, 204], 'Writing the maximum per order');
            $done[] = sprintf('at most %s EUR per order (%s)', Listing::money($cap)['value'], $existing ? 'updated' : 'created');
        }

        return $done;
    }

    /** @return array<string, mixed> */
    public static function flatBody(float $step, ?string $ruleId = null): array
    {
        $rule = array_filter([
            'combinedShippingRuleId'   => $ruleId,
            'combinedShippingRuleName' => self::RULE_NAME,
            'eachAdditionalAmount'     => Listing::money(max(0.0, $step)),
        ], static fn ($v): bool => $v !== null);

        return ['flatShippingRule' => ['combinedShippingRuleType' => self::EACH_ADDITIONAL, 'combinedShippingRules' => [$rule]]];
    }

    /** @return array<string, mixed> */
    public static function capBody(float $cap): array
    {
        return ['promotionalShippingRule' => ['combinedShippingRuleType' => self::MAXIMUM, 'shippingCost' => Listing::money(max(0.0, $cap))]];
    }

    /** The id of his rule of this kind and name; null when there is none yet. */
    public static function ruleId(mixed $flat, string $type): ?string
    {
        if (! is_array($flat) || ($flat['combinedShippingRuleType'] ?? '') !== $type) {
            return null;
        }

        foreach ((array) ($flat['combinedShippingRules'] ?? []) as $rule) {
            if (is_array($rule) && ($rule['combinedShippingRuleName'] ?? '') === self::RULE_NAME && ($rule['combinedShippingRuleId'] ?? '') !== '') {
                return (string) $rule['combinedShippingRuleId'];
            }
        }

        return null;
    }

    private static function hasPromotional(mixed $promotional): bool
    {
        return is_array($promotional) && ($promotional['combinedShippingRuleType'] ?? '') !== '';
    }

    /** @param array<string, mixed>|null $body */
    private function send(string $token, string $method, string $path, ?array $body = null): HttpResponse
    {
        $headers = [
            'Authorization'           => 'Bearer ' . $token,
            'Accept'                  => 'application/json',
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
        if (! in_array($response->status, $ok, true)) {
            if ($response->status === 403 || $response->status === 401) {
                throw new EbayApiException($what . ': eBay refused (HTTP ' . $response->status . '). Connect again in the eBay settings.');
            }

            throw EbayApiException::fromResponse($what, $response);
        }

        return $response->status === 204 || $response->body === '' ? [] : $response->json();
    }
}
