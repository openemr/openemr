<?php

/**
 * Token for the post-login main screen.
 *
 * The login issues the token and redirects to the main screen with it, so the
 * main screen cannot be opened without logging in first. The token is checked
 * against the session: it is not a credential by itself, and a browser
 * without the session cookie still fails.
 *
 * A match is accepted on every load. Refreshing or duplicating the window is
 * handled in the browser (the leave-page prompt and the single-window lock)
 * rather than by ending the session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Session;

final class MainScreenToken
{
    /**
     * Whether the presented token is the one this session was issued.
     */
    public static function matches(?string $expected, string $presented): bool
    {
        return $expected !== null
            && $expected !== ''
            && $presented !== ''
            && strlen($expected) === strlen($presented)
            && hash_equals($expected, $presented);
    }
}
