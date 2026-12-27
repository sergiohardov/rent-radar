<?php

namespace App\Services\Sources\DimRia;

use App\Enums\SourceName;
use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\SourceHttp;
use Dom\HTMLDocument;

/**
 * The residential complexes of a city from the catalogue of DIM.RIA. A listing of the site
 * names its complex in the same words. The map of OpenStreetMap knows only half of them.
 */
final class DimRiaComplexes
{
    private const URL = 'https://dom.ria.com/uk/novostroyki/';

    public function __construct(
        private readonly SourceHttp $http,
    ) {}

    /**
     * @param  string  $city  as in the address of the catalogue, e.g. odessa
     * @return array<string, string|null> the name => its street, null when the site does not say
     */
    public function all(string $city): array
    {
        $complexes = [];
        for ($page = 1; ; $page++) {
            $found = $this->page($city, $page);

            // After the last page the site shows the first one again
            if (array_diff_key($found, $complexes) === []) {
                return $complexes;
            }

            $complexes += $found;
        }
    }

    /**
     * @return non-empty-array<string, string|null>
     */
    private function page(string $city, int $page): array
    {
        $response = $this->http->request()->accept('text/html')->get(self::URL."{$city}/", ['page' => $page])->throw();

        $complexes = [];
        foreach (HTMLDocument::createFromString($response->body(), LIBXML_NOERROR)->querySelectorAll('[data-tm="catalog-name"]') as $name) {
            // "Одеса, вул. Генуезька" is under the name and the price, a suburb is in place of the city for some
            $address = explode(', ', (string) $name->parentElement?->nextElementSibling?->textContent, 2);

            $complexes[trim((string) $name->textContent)] = trim($address[1] ?? '') ?: null;
        }

        return $complexes ?: throw UnexpectedResponse::from(SourceName::DimRia, $response);
    }
}
