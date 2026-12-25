<?php

/**
 * SearchQueryConfig represents a configuration for a search query.  It handles both the pagination and the search field order
 * for a given search query request.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Search;

use OpenEMR\Common\Database\QueryPagination;

class SearchQueryConfig
{
    private array $searchFieldOrders;
    private QueryPagination $pagination;

    public function __construct()
    {
        $this->searchFieldOrders = [];
        $this->pagination = new QueryPagination();
    }

    public function getPagination(): QueryPagination
    {
        return $this->pagination;
    }

    public function getSearchFieldOrders(): array
    {
        return $this->searchFieldOrders;
    }

    public function addSearchFieldOrder(SearchFieldOrder $searchFieldOrder)
    {
        $this->searchFieldOrders[] = $searchFieldOrder;
    }

    public static function createFhirConfigFromSearchParams($queryParams): SearchQueryConfig
    {
        $config = new SearchQueryConfig();
        $config->pagination = new QueryPagination(intval($queryParams['_count'] ?? 0), intval($queryParams['_offset'] ?? 0));

        if (!empty($queryParams['_sort'])) {
            foreach ($queryParams['_sort'] as $param) {
                if ($param instanceof SearchFieldOrder) {
                    $config->addSearchFieldOrder($param);
                }
            }
        }
        return $config;
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    public static function createConfigFromQueryParams(array $queryParams): SearchQueryConfig
    {
        $config = new SearchQueryConfig();
        // some clients use _limit, but currently FHIR TU uses _maxresults for the same purpose, so we will handle both
        // the links from QueryPagination::getLinks() carry the page size as _count
        // the first page size is used, but all of them must be valid
        $limits = [];
        foreach (['_maxresults', '_limit', '_count'] as $name) {
            if (isset($queryParams[$name])) {
                $limits[] = self::pageNumber($queryParams, $name);
            }
        }
        $config->pagination = new QueryPagination($limits[0] ?? 0, self::pageNumber($queryParams, '_offset'));

        if (!empty($queryParams['_sort'])) {
            $fields = explode(",", (string) $queryParams['_sort']);
            foreach ($fields as $field) {
                if (str_starts_with($field, '-')) {
                    $field = substr($field, 1);
                    $config->addSearchFieldOrder(new SearchFieldOrder($field, false));
                } else {
                    $config->addSearchFieldOrder(new SearchFieldOrder($field, true));
                }
            }
        }
        return $config;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @throws \InvalidArgumentException when the parameter is not a whole number in range
     */
    private static function pageNumber(array $queryParams, string $name): int
    {
        $value = $queryParams[$name] ?? '';
        if ($value === '') {
            return 0;
        }
        // the upper bound leaves room for QueryPagination to add a page to the offset
        $range = ['min_range' => 0, 'max_range' => PHP_INT_MAX - QueryPagination::MAX_LIMIT];
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => $range]);
        if ($number === false) {
            throw new \InvalidArgumentException($name . " must be a whole number from 0 to " . $range['max_range']);
        }
        return $number;
    }
}
