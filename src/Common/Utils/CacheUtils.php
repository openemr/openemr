<?php

/**
 * CacheUtils handles utility functions to facilitate javascript and other caching utilities in OpenEMR
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Discover and Change, Inc <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\OEGlobalsBag;

class CacheUtils
{
    public static function getAssetCacheParamRaw()
    {
        return OEGlobalsBag::getInstance()->get('v_js_includes');
    }
    /**
     * Returns the asset cache param that is used to bust the cache when the javascript versions change on the frontend.
     */
    public static function getAssetCacheParam(): string
    {
        return QueryString::build(self::assetCacheParams());
    }

    /**
     * Adds the cache-busting parameter to $path, joining with '&' if it already has a query.
     */
    public static function addAssetCacheParamToPath(string $path): string
    {
        return QueryString::append($path, self::assetCacheParams());
    }

    /**
     * @return array{v: string}
     */
    private static function assetCacheParams(): array
    {
        return ['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')];
    }
}
