<?php declare(strict_types=1);

namespace TaxEbay\Core\Listing;

use SimpleXMLElement;
use TaxEbay\Core\Api\EbayApiException;
use TaxEbay\Core\Api\Environment;
use Taxmod\Core\Http\HttpRequest;
use Taxmod\Core\Http\HttpTransport;

/**
 * Stefan 02.01.2027 (card «Übernehmen per eBay-Migration»): a listing he made by hand carries no SKU, and eBay migrates only
 * listings with one. The Trading API's `ReviseFixedPriceItem` gives it the SKU the module uses for the offer (`taxmod-<record>`).
 */
final class SkuReviser
{
    private const SITE_GERMANY = '77';
    private const COMPATIBILITY_LEVEL = '1193';

    public function __construct(
        private readonly Environment $environment,
        private readonly HttpTransport $http,
    ) {
    }

    public function setSku(string $token, string $itemId, string $sku): void
    {
        if (preg_match('~^\d{9,15}$~', $itemId) !== 1) {
            throw new EbayApiException('eBay: «' . $itemId . '» ist keine eBay-Artikelnummer.');
        }

        $body = '<?xml version="1.0" encoding="utf-8"?>'
            . '<ReviseFixedPriceItemRequest xmlns="urn:ebay:apis:eBLBaseComponents">'
            . '<Item><ItemID>' . $itemId . '</ItemID><SKU>' . htmlspecialchars($sku, ENT_XML1) . '</SKU></Item>'
            . '</ReviseFixedPriceItemRequest>';

        $response = $this->http->send(new HttpRequest('POST', $this->environment->apiHost() . '/ws/api.dll', [
            'Content-Type'                   => 'text/xml',
            'X-EBAY-API-CALL-NAME'           => 'ReviseFixedPriceItem',
            'X-EBAY-API-SITEID'              => self::SITE_GERMANY,
            'X-EBAY-API-COMPATIBILITY-LEVEL' => self::COMPATIBILITY_LEVEL,
            'X-EBAY-API-IAF-TOKEN'           => $token,
        ], $body));

        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_string($response->body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new EbayApiException(sprintf('Setting the SKU of %s: HTTP %d, no XML answer', $itemId, $response->status));
        }

        if (! in_array((string) $xml->Ack, ['Success', 'Warning'], true)) {
            $errors = [];

            foreach ($xml->Errors ?? [] as $error) {
                if ((string) $error->SeverityCode === 'Error') {
                    $errors[] = trim((string) ($error->LongMessage ?: $error->ShortMessage));
                }
            }

            throw new EbayApiException('Setting the SKU of ' . $itemId . ': ' . ($errors === [] ? 'eBay said ' . $xml->Ack : implode(' | ', $errors)));
        }
    }
}
