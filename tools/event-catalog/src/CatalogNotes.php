<?php

/**
 * Hand-written notes the generated catalog shows beside an event class
 *
 * The source can't say everything a listener needs to know: that core dispatches
 * a GenericEvent under a class's names, or fires an event from Twig. Those facts
 * live in docs/events/catalog-notes.yaml, keyed by FQCN:
 *
 *     'OpenEMR\Events\Foo\BarEvent':
 *       note: Shown under the class heading.
 *       dispatched: 2 sites (Twig)   # optional; replaces "not by core" in the index
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

use Symfony\Component\Yaml\Yaml;

final readonly class CatalogNotes
{
    /**
     * The keys a note entry may have; any other key is a typo.
     */
    private const KEYS = ['note', 'dispatched', 'problem'];

    /**
     * @param array<string, string> $notes      FQCN => note
     * @param array<string, string> $dispatched FQCN => label for events core fires by other means
     * @param array<string, string> $problems   FQCN => a problem the code can't show, listed under Problems found
     */
    public function __construct(
        public array $notes = [],
        public array $dispatched = [],
        public array $problems = [],
    ) {
    }

    /**
     * @throws \UnexpectedValueException when the file is not a map of FQCN => {note, dispatched?, problem?},
     *                                    or an entry has a key that isn't one of those
     */
    public static function fromFile(string $path): self
    {
        return self::fromArray(Yaml::parseFile($path));
    }

    /**
     * @throws \UnexpectedValueException when the data is not a map of FQCN => {note, dispatched?, problem?},
     *                                    or an entry has a key that isn't one of those
     */
    public static function fromArray(mixed $data): self
    {
        if ($data === null) {
            return new self();
        }
        if (!is_array($data)) {
            throw new \UnexpectedValueException('Catalog notes must be a map keyed by class name.');
        }
        $notes = [];
        $dispatched = [];
        $problems = [];
        foreach ($data as $class => $entry) {
            if (!is_string($class) || !is_array($entry)) {
                throw new \UnexpectedValueException('Each catalog note must be a class name mapped to {note, dispatched}.');
            }
            $unknown = array_diff(array_map(strval(...), array_keys($entry)), self::KEYS);
            if ($unknown !== []) {
                throw new \UnexpectedValueException(sprintf(
                    'Catalog note for %s has unknown key(s) %s; the keys are %s.',
                    $class,
                    implode(', ', $unknown),
                    implode(', ', self::KEYS),
                ));
            }
            $note = $entry['note'] ?? null;
            if (is_string($note) && $note !== '') {
                $notes[$class] = trim($note);
            }
            $label = $entry['dispatched'] ?? null;
            if (is_string($label) && $label !== '') {
                $dispatched[$class] = $label;
            }
            $problem = $entry['problem'] ?? null;
            if (is_string($problem) && $problem !== '') {
                $problems[$class] = trim($problem);
            }
        }
        return new self($notes, $dispatched, $problems);
    }

    /**
     * Classes with a note, label, or problem that aren't event classes in the catalog, so
     * whatever was written for them never shows. Usually a typo or a renamed class.
     *
     * @return list<string>
     */
    public function unmatched(EventCatalog $catalog): array
    {
        $events = $catalog->events();
        $classes = array_unique([...array_keys($this->notes), ...array_keys($this->dispatched), ...array_keys($this->problems)]);
        $unmatched = array_values(array_filter($classes, static fn(string $class): bool => !isset($events[$class])));
        sort($unmatched);
        return $unmatched;
    }
}
