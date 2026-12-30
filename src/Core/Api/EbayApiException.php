<?php declare(strict_types=1);

namespace TaxEbay\Core\Api;

use Taxmod\Core\Http\HttpResponse;

use RuntimeException;

/**
 * eBay refused or could not be reached; the message is fit to show him.
 */
class EbayApiException extends RuntimeException
{
    public static function fromResponse(string $what, HttpResponse $response): self
    {
        $json   = $response->json();
        $first  = is_array($json['errors'][0] ?? null) ? $json['errors'][0] : [];
        $detail = (string) ($json['error_description'] ?? $first['message'] ?? $json['error'] ?? '');
        $long   = trim((string) ($first['longMessage'] ?? ''));
        $params = [];

        // eBay names the field it stumbled over in «parameters»; without it a 25001 says nothing.
        foreach ((array) ($first['parameters'] ?? []) as $parameter) {
            if (is_array($parameter) && ($parameter['value'] ?? '') !== '') {
                $params[] = trim((string) ($parameter['name'] ?? '') . ' ' . (string) $parameter['value']);
            }
        }

        $extra = array_filter([
            isset($first['errorId']) ? 'eBay ' . (int) $first['errorId'] : '',
            $long !== '' && $long !== $detail ? $long : '',
            $params !== [] ? implode(', ', $params) : '',
        ]);

        return new self(trim(sprintf('%s: HTTP %d %s', $what, $response->status, $detail) . ($extra === [] ? '' : ' (' . implode('; ', $extra) . ')')));
    }
}
