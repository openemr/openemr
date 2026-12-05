<?php

/**
 * Writes a stand-in sqruff executable, so tests need no real sqruff
 *
 * Its lint reports LT01 on line 2 of any SQL containing "bad" and a parse error
 * on any containing "broken". Its fix uppercases "select" and turns "bad" into
 * "good".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\SqlLint;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class FakeSqruff
{
    public const SCRIPT = <<<'SH'
        #!/bin/sh
        set -eu

        fix() {
            for f in ./*.sql; do
                sed -e 's/select/SELECT/g' -e 's/bad/good/g' "${f}" > "${f}.new"
                mv "${f}.new" "${f}"
            done
        }

        lint() {
            separator=''
            printf '{'
            for f in ./*.sql; do
                printf '%s"%s":[' "${separator}" "${f}"
                if grep -q bad "${f}"; then
                    printf '{"range":{"start":{"line":2,"character":3}},"message":"Bad SQL","code":"LT01"}'
                elif grep -q broken "${f}"; then
                    printf '{"range":{"start":{"line":1,"character":1}},"message":"Unparsable section","code":null}'
                fi
                printf ']'
                separator=','
            done
            printf '}'
        }

        main() {
            case "$1" in
            fix) fix ;;
            lint) lint ;;
            *) printf 'not json' ;;
            esac
            # Like sqruff, exit 1 whatever happened.
            exit 1
        }

        main "$@"
        SH;

    public const NOT_JSON = <<<'SH'
        #!/bin/sh
        set -eu

        main() {
            printf 'Error: no such config' >&2
            exit 1
        }

        main "$@"
        SH;

    /**
     * @return string the path of the executable
     */
    public static function write(string $dir, string $script = self::SCRIPT): string
    {
        $filesystem = new Filesystem();
        $path = Path::join($dir, 'sqruff');
        $filesystem->dumpFile($path, $script . "\n");
        $filesystem->chmod($path, 0755);
        return $path;
    }
}
