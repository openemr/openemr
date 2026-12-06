<?php

/**
 * MedEx Onboarding - the practice's identity, read from OpenEMR.
 *
 * A MedEx account is created from the facility marked as the Primary Business Entity
 * (Administration > Clinic > Facilities), not from values typed into a form. An OpenEMR install
 * without a complete primary facility is not ready for MedEx. The account e-mail is always the one the
 * person enters at sign-up (it is the MedEx login); it is never taken from OpenEMR.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\MedExOnboarding;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PracticeProfile
{
    /** Values OpenEMR ships as placeholders; a practice still using them has not been set up. */
    private const PLACEHOLDER_NAMES = ['your clinic name here'];

    /**
     * @param array<string,string> $fields
     */
    private function __construct(private array $fields)
    {
    }

    public static function load(): self
    {
        $row = QueryUtils::querySingleRow(
            "SELECT `name`, `phone`, `email`, `street`, `city`, `state`, `postal_code`, `country_code`
               FROM `facility` WHERE `primary_business_entity` = 1 AND `inactive` = 0 ORDER BY `id` LIMIT 1",
            [],
            false
        );
        $fields = [];
        foreach (['name', 'phone', 'email', 'street', 'city', 'state', 'postal_code', 'country_code'] as $key) {
            $value = is_array($row) ? ($row[$key] ?? '') : '';
            $fields[$key] = trim(is_string($value) ? $value : (is_scalar($value) ? (string) $value : ''));
        }
        return new self($fields);
    }

    public function get(string $key): string
    {
        return $this->fields[$key] ?? '';
    }

    /**
     * @return list<string> labels of the required values that are missing or still OpenEMR placeholders
     */
    public function missing(): array
    {
        $labels = [
            'name' => xl('Practice name'),
            'phone' => xl('Phone'),
            'street' => xl('Street address'),
            'city' => xl('City'),
            'state' => xl('State'),
            'postal_code' => xl('Postal code'),
        ];
        $missing = [];
        foreach ($labels as $key => $label) {
            if ($this->get($key) === '') {
                $missing[] = $label;
            }
        }
        if (in_array(strtolower($this->get('name')), self::PLACEHOLDER_NAMES, true)) {
            $missing[] = $labels['name'];
        }
        if ($this->get('phone') !== '' && preg_replace('/[^1-9]/', '', $this->get('phone')) === '') {
            $missing[] = $labels['phone'];
        }
        return array_values(array_unique($missing));
    }
}
