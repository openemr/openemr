<?php

/**
 * Test stub that provides stub CSRF token
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\PaginationUtils;

/**
 * Test stub that provides stub CSRF token
 */
class PaginationUtilsStub extends PaginationUtils
{
    public function __construct(private readonly ?array $stubDefaultRequestParams = null)
    {
        // Don't call parent constructor to avoid $_REQUEST dependency
    }

    /**
     * Override buildQueryParams to provide stub CSRF token
     */
    private function buildQueryParams(array $requestParams, array $excludeParams): array
    {
        $params = $requestParams;

        // Remove excluded parameters
        foreach ($excludeParams as $param) {
            unset($params[$param]);
        }

        // Add stub CSRF token instead of calling CsrfUtils
        $params['csrf_token_form'] = 'stub_csrf_token';

        return $params;
    }

    /**
     * Override buildQueryString to make it accessible for testing
     */
    private function buildQueryString(array $baseParams, array $additionalParams = []): string
    {
        return http_build_query(array_merge($baseParams, $additionalParams));
    }

    /**
     * Need to expose the render method's internal methods for our stub
     * This is a workaround since private methods can't be directly overridden
     */
    public function render(
        int $offset,
        int $pageSize,
        int $totalCount,
        string $filename,
        ?array $requestParams = null,
        array $excludeParams = [],
        ?string $onclick = null,
        string $separator = '&nbsp;&nbsp;',
        string $prevText = '<<',
        string $nextText = '>>'
    ): string {
        // Validate input parameters for pagination
        if ($pageSize <= 0) {
            throw new \InvalidArgumentException('Page size must be greater than zero');
        }
        if ($offset < 0) {
            throw new \InvalidArgumentException('Offset must be non-negative');
        }
        if ($totalCount < 0) {
            throw new \InvalidArgumentException('Total count must be non-negative');
        }
        $requestParams ??= $this->stubDefaultRequestParams ?? [];

        // Calculate end position
        $end = min($totalCount, $offset + $pageSize);

        // Build query parameters (using our stub version)
        $queryParams = $this->buildQueryParams($requestParams, $excludeParams);

        // Generate HTML
        $html = '';

        // Only escape separator if it contains something other than &nbsp; entities
        $cleanSeparator = preg_match('/^(&nbsp;)*$/', $separator) ? $separator : text($separator);

        // Previous link
        if ($offset > 0) {
            $prevOffset = max(0, $offset - $pageSize);
            $prevParams = $this->buildQueryString($queryParams, ['fstart' => $prevOffset]);
            $onclickAttr = $onclick ? ' onclick="' . attr($onclick) . '"' : '';
            $html .= "<a{$onclickAttr} href='" . attr($filename . '?' . $prevParams) . "' rel='prev'>" . text($prevText) . "</a>";
            $html .= $cleanSeparator;
        }

        // Current position display (using 'of' directly instead of xl('of') to avoid translation dependency)
        $countStatement = " - " . $end . " of " . $totalCount;
        $html .= text(($offset + 1) . $countStatement);

        // Next link
        if ($totalCount > $end) {
            $nextOffset = $offset + $pageSize;
            $nextParams = $this->buildQueryString($queryParams, ['fstart' => $nextOffset]);
            $onclickAttr = $onclick ? ' onclick="' . attr($onclick) . '"' : '';
            $html .= $cleanSeparator;
            $html .= "<a{$onclickAttr} href='" . attr($filename . '?' . $nextParams) . "' rel='next'>" . text($nextText) . "</a>";
        }

        return $html;
    }
}
