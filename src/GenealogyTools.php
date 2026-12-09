<?php

/**
 * webtrees AI chat
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace Tomasuz\WebtreesAiChat;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Place;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\RelationshipService;
use Fisharebest\Webtrees\Services\SearchService;
use Fisharebest\Webtrees\Tree;
use Throwable;

use function array_filter;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function end;
use function explode;
use function html_entity_decode;
use function in_array;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function preg_match;
use function preg_split;
use function str_starts_with;
use function strip_tags;
use function trim;

/**
 * Tools (OpenAI function calling) that let the language model read the tree.
 *
 * All access goes through the normal webtrees record classes and search
 * services, so the privacy rules for the current user are always applied:
 * the model can only see what the user could see in the web pages.
 */
final class GenealogyTools
{
    // Results returned to the model per call.
    private const int MAX_RESULTS = 25;

    // Upper limit for a name search, to protect against huge trees.
    private const int MAX_SEARCH = 2000;

    private const int MAX_OUTPUT = 16000;

    private const int MAX_TEXT = 500;

    // Level-1 tags that are not useful to the model or are shown elsewhere.
    private const array SKIP_FACTS = ['NAME', 'SEX', 'FAMS', 'FAMC', 'HUSB', 'WIFE', 'CHIL', 'CHAN', '_UID', 'RIN', 'RFN', 'AFN', 'REFN', 'SUBM', 'OBJE', 'SOUR', '_WT_USER'];

    public function __construct(
        private readonly Tree $tree,
        private readonly SearchService $search_service,
        private readonly RelationshipService $relationship_service,
    ) {
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function definitions(): array
    {
        return [
            $this->definition('search_individuals', 'Find individuals whose name contains all the given words (given names and/or surname, any order). Returns the total number of matches and basic details with the xref identifier of up to 25 matches; use offset to get more.', [
                'name'      => ['type' => 'string', 'description' => 'Words of the name to search for'],
                'born_from' => ['type' => 'integer', 'description' => 'Optional: only individuals born in or after this year'],
                'born_to'   => ['type' => 'integer', 'description' => 'Optional: only individuals born in or before this year'],
                'offset'    => ['type' => 'integer', 'description' => 'Optional: number of results to skip (for paging)'],
            ], ['name']),
            $this->definition('search_text', 'Full-text search in all data of individuals (occupations, places, notes, dates, etc.). Use when a name search is not appropriate. Returns up to 25 matches; use offset to get more.', [
                'query'  => ['type' => 'string', 'description' => 'Words that must all appear in the record'],
                'offset' => ['type' => 'integer', 'description' => 'Optional: number of results to skip (for paging)'],
            ], ['query']),
            $this->definition('get_individual', 'Get details of an individual: names, facts and events, parents, siblings, spouses and children.', [
                'xref' => ['type' => 'string', 'description' => 'Identifier of the individual, e.g. I123'],
            ], ['xref']),
            $this->definition('get_family', 'Get details of a family: spouses, marriage and other events, children.', [
                'xref' => ['type' => 'string', 'description' => 'Identifier of the family, e.g. F45'],
            ], ['xref']),
            $this->definition('get_relationship', 'Get the name of the close relationship between two individuals (how individual 2 is related to individual 1).', [
                'xref1' => ['type' => 'string', 'description' => 'Identifier of the first individual'],
                'xref2' => ['type' => 'string', 'description' => 'Identifier of the second individual'],
            ], ['xref1', 'xref2']),
            $this->definition('search_places', 'Find places in the tree whose name contains the given text. Returns full place names.', [
                'query' => ['type' => 'string', 'description' => 'Part of the place name'],
            ], ['query']),
            $this->definition('individuals_in_place', 'List individuals who have any event or fact in the given place. Returns up to 25 matches; use offset to get more.', [
                'place'  => ['type' => 'string', 'description' => 'Full place name, as returned by search_places'],
                'offset' => ['type' => 'integer', 'description' => 'Optional: number of results to skip (for paging)'],
            ], ['place']),
            $this->definition('tree_summary', 'Get the title of the tree and the number of individuals, families, sources, media objects and notes.', [], []),
        ];
    }

    /**
     * Run a tool and return its result as JSON text for the model.
     *
     * @param array<mixed> $args
     */
    public function execute(string $name, array $args): string
    {
        try {
            $result = match ($name) {
                'search_individuals'   => $this->searchIndividuals($this->string($args, 'name'), $this->int($args, 'born_from'), $this->int($args, 'born_to'), $this->int($args, 'offset') ?? 0),
                'search_text'          => $this->searchText($this->string($args, 'query'), $this->int($args, 'offset') ?? 0),
                'get_individual'       => $this->getIndividual($this->xref($args, 'xref')),
                'get_family'           => $this->getFamily($this->xref($args, 'xref')),
                'get_relationship'     => $this->getRelationship($this->xref($args, 'xref1'), $this->xref($args, 'xref2')),
                'search_places'        => $this->searchPlaces($this->string($args, 'query')),
                'individuals_in_place' => $this->individualsInPlace($this->string($args, 'place'), $this->int($args, 'offset') ?? 0),
                'tree_summary'         => $this->treeSummary(),
                default                => ['error' => 'Unknown tool: ' . $name],
            };
        } catch (Throwable $ex) {
            $result = ['error' => $ex->getMessage()];
        }

        $json = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if (mb_strlen($json) > self::MAX_OUTPUT) {
            $json = mb_substr($json, 0, self::MAX_OUTPUT) . ' …[truncated]';
        }

        return $json;
    }

    /**
     * @return array<string,mixed>
     */
    private function searchIndividuals(string $name, int|null $born_from, int|null $born_to, int $offset): array
    {
        $words = $this->words($name);

        if ($words === []) {
            return ['error' => 'Empty search'];
        }

        $individuals = $this->search_service
            ->searchIndividualNames([$this->tree], $words, 0, self::MAX_SEARCH)
            ->unique(static fn (Individual $individual): string => $individual->xref());

        if ($born_from !== null || $born_to !== null) {
            // Only use birth dates that the current user may see.
            $individuals = $individuals->filter(static function (Individual $individual) use ($born_from, $born_to): bool {
                if (!$individual->canShow() || !$individual->getBirthDate()->isOK()) {
                    return false;
                }

                $from = $individual->getBirthDate()->minimumDate()->year();
                $to   = $individual->getBirthDate()->maximumDate()->year();

                return ($born_from === null || $to >= $born_from) && ($born_to === null || $from <= $born_to);
            });
        }

        $result = $this->listResult($individuals->all(), $offset);

        if ($born_from !== null || $born_to !== null) {
            $result['filter'] = 'Only individuals with a known (visible) birth date in the requested range are included.';
        }

        return $result;
    }

    /**
     * @return array<string,mixed>
     */
    private function searchText(string $query, int $offset): array
    {
        $words = $this->words($query);

        if ($words === []) {
            return ['error' => 'Empty search'];
        }

        $individuals = $this->search_service->searchIndividuals([$this->tree], $words);

        return $this->listResult($individuals->all(), $offset);
    }

    /**
     * @return array<string,mixed>
     */
    private function getIndividual(string $xref): array
    {
        $individual = Registry::individualFactory()->make($xref, $this->tree);

        if (!$individual instanceof Individual || !$individual->canShow()) {
            return ['error' => 'Individual ' . $xref . ' not found or not visible to the current user'];
        }

        $data = $this->summary($individual);

        $names = [];
        foreach ($individual->getAllNames() as $name) {
            $names[] = $this->plain($name['full']);
        }
        $names = array_values(array_unique(array_filter($names)));
        if (count($names) > 1) {
            $data['all_names'] = $names;
        }

        $data['facts'] = $this->facts($individual);

        $data['parent_families'] = [];
        foreach ($individual->childFamilies() as $family) {
            $siblings = [];
            foreach ($family->children() as $child) {
                if ($child->xref() !== $individual->xref()) {
                    $siblings[] = $this->summary($child);
                }
            }

            $data['parent_families'][] = [
                'family'   => $family->xref(),
                'father'   => $this->optionalSummary($family->husband()),
                'mother'   => $this->optionalSummary($family->wife()),
                'siblings' => $siblings,
            ];
        }

        $data['spouse_families'] = [];
        foreach ($individual->spouseFamilies() as $family) {
            $children = [];
            foreach ($family->children() as $child) {
                $children[] = $this->summary($child);
            }

            $data['spouse_families'][] = [
                'family'   => $family->xref(),
                'spouse'   => $this->optionalSummary($family->spouse($individual)),
                'marriage' => $this->event($family->getMarriageDate()->isOK() ? $this->plain($family->getMarriageDate()->display()) : '', $family->getMarriagePlace()->gedcomName()),
                'children' => $children,
            ];
        }

        return $data;
    }

    /**
     * @return array<string,mixed>
     */
    private function getFamily(string $xref): array
    {
        $family = Registry::familyFactory()->make($xref, $this->tree);

        if (!$family instanceof Family || !$family->canShow()) {
            return ['error' => 'Family ' . $xref . ' not found or not visible to the current user'];
        }

        $children = [];
        foreach ($family->children() as $child) {
            $children[] = $this->summary($child);
        }

        return [
            'xref'     => $family->xref(),
            'husband'  => $this->optionalSummary($family->husband()),
            'wife'     => $this->optionalSummary($family->wife()),
            'facts'    => $this->facts($family),
            'children' => $children,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function getRelationship(string $xref1, string $xref2): array
    {
        $individual1 = Registry::individualFactory()->make($xref1, $this->tree);
        $individual2 = Registry::individualFactory()->make($xref2, $this->tree);

        foreach ([$xref1 => $individual1, $xref2 => $individual2] as $xref => $individual) {
            if (!$individual instanceof Individual || !$individual->canShow()) {
                return ['error' => 'Individual ' . $xref . ' not found or not visible to the current user'];
            }
        }

        // getCloseRelationshipName(a, b) names what b is to a.  Give both
        // directions explicitly, so that the model cannot mix them up.
        $two_to_one = $this->plain($this->relationship_service->getCloseRelationshipName($individual1, $individual2));
        $one_to_two = $this->plain($this->relationship_service->getCloseRelationshipName($individual2, $individual1));

        if ($two_to_one === '' && $one_to_two === '') {
            return [
                'individual1'  => $this->summary($individual1),
                'individual2'  => $this->summary($individual2),
                'relationship' => 'No close relationship found (searched up to 4 steps). The relationships chart in webtrees can search further.',
            ];
        }

        return [
            'individual1'                         => $this->summary($individual1),
            'individual2'                         => $this->summary($individual2),
            $xref2 . ' is the following to ' . $xref1 => $two_to_one,
            $xref1 . ' is the following to ' . $xref2 => $one_to_two,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function searchPlaces(string $query): array
    {
        $query = trim($query);

        if ($query === '') {
            return ['error' => 'Empty search'];
        }

        $places = $this->search_service->searchPlaces($this->tree, $query, 0, self::MAX_RESULTS);

        return ['places' => $places->map(static fn (Place $place): string => $place->gedcomName())->values()->all()];
    }

    /**
     * @return array<string,mixed>
     */
    private function individualsInPlace(string $place_name, int $offset): array
    {
        $place = new Place(trim($place_name), $this->tree);

        if ($place->id() === 0) {
            return ['error' => 'Place not found. Use search_places to find the full place name.'];
        }

        $individuals = $this->search_service->searchIndividualsInPlace($place);

        return ['place' => $place->gedcomName()] + $this->listResult($individuals->all(), $offset);
    }

    /**
     * @return array<string,mixed>
     */
    private function treeSummary(): array
    {
        $id = $this->tree->id();

        return [
            'title'       => $this->tree->title(),
            'individuals' => DB::table('individuals')->where('i_file', '=', $id)->count(),
            'families'    => DB::table('families')->where('f_file', '=', $id)->count(),
            'sources'     => DB::table('sources')->where('s_file', '=', $id)->count(),
            'media'       => DB::table('media')->where('m_file', '=', $id)->count(),
            'notes'       => DB::table('other')->where('o_file', '=', $id)->where('o_type', '=', 'NOTE')->count(),
        ];
    }

    /**
     * @param array<Individual> $individuals
     *
     * @return array<string,mixed>
     */
    private function listResult(array $individuals, int $offset): array
    {
        $individuals = array_values($individuals);
        $total       = count($individuals);
        $offset      = max(0, $offset);
        $page        = array_slice($individuals, $offset, self::MAX_RESULTS);
        $result      = [
            'total'       => $total,
            'offset'      => $offset,
            'returned'    => count($page),
            'individuals' => [],
        ];

        foreach ($page as $individual) {
            $result['individuals'][] = $this->summary($individual);
        }

        if ($offset + count($page) < $total) {
            $result['more'] = 'More results exist: call again with offset ' . ($offset + count($page)) . ', or refine the search.';
        }

        if ($total >= self::MAX_SEARCH) {
            $result['total'] = 'at least ' . $total;
        }

        return $result;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function optionalSummary(Individual|null $individual): array|null
    {
        return $individual instanceof Individual ? $this->summary($individual) : null;
    }

    /**
     * Basic details of an individual, respecting privacy.
     *
     * @return array<string,mixed>
     */
    private function summary(Individual $individual): array
    {
        if (!$individual->canShowName()) {
            return ['xref' => $individual->xref(), 'name' => I18N::translate('Private')];
        }

        $data = [
            'xref' => $individual->xref(),
            'name' => $this->plain($individual->fullName()),
            'sex'  => $individual->sex(),
        ];

        if ($individual->canShow()) {
            $birth = $this->event(
                $individual->getBirthDate()->isOK() ? $this->plain($individual->getBirthDate()->display()) : '',
                $individual->getBirthPlace()->gedcomName()
            );
            $death = $this->event(
                $individual->getDeathDate()->isOK() ? $this->plain($individual->getDeathDate()->display()) : '',
                $individual->getDeathPlace()->gedcomName()
            );

            if ($birth !== null) {
                $data['birth'] = $birth;
            }

            if ($death !== null) {
                $data['death'] = $death;
            }

            $data['dead'] = $individual->isDead();
        } else {
            $data['details'] = 'private';
        }

        return $data;
    }

    /**
     * @return array<string,string>|null
     */
    private function event(string $date, string $place): array|null
    {
        $event = array_filter(['date' => $date, 'place' => $place], static fn (string $x): bool => $x !== '');

        return $event === [] ? null : $event;
    }

    /**
     * @return list<array<string,string>>
     */
    private function facts(GedcomRecord $record): array
    {
        $facts = [];

        foreach ($record->facts([], true) as $fact) {
            // Fact::tag() is e.g. "INDI:BIRT".
            $parts = explode(':', $fact->tag());
            $tag   = end($parts);

            if (!in_array($tag, self::SKIP_FACTS, true)) {
                $facts[] = $this->fact($fact);
            }
        }

        return $facts;
    }

    /**
     * @return array<string,string>
     */
    private function fact(Fact $fact): array
    {
        $row = ['type' => $this->plain($fact->label())];

        if ($fact->date()->isOK()) {
            $row['date'] = $this->plain($fact->date()->display());
        }

        $place = $fact->place()->gedcomName();
        if ($place !== '') {
            $row['place'] = $place;
        }

        $value  = trim($fact->value());
        $target = $fact->target();

        if ($target instanceof GedcomRecord) {
            if ($target->canShowName()) {
                $row['linked_record'] = $target->xref() . ' (' . $this->plain($target->fullName()) . ')';
            }
        } elseif ($value !== '' && $value !== 'Y' && preg_match('/^@[^@]+@$/', $value) !== 1) {
            $row['value'] = mb_substr($value, 0, self::MAX_TEXT);
        }

        $type = $fact->attribute('TYPE');
        if ($type !== '') {
            $row['subtype'] = $type;
        }

        $note = $fact->attribute('NOTE');
        if ($note !== '' && !str_starts_with($note, '@')) {
            $row['note'] = mb_substr($note, 0, self::MAX_TEXT);
        }

        return $row;
    }

    private function plain(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        return array_values(array_filter(preg_split('/\s+/u', trim($text)) ?: [], static fn (string $w): bool => $w !== ''));
    }

    /**
     * @param array<mixed> $args
     */
    private function string(array $args, string $key): string
    {
        $value = $args[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<mixed> $args
     */
    private function int(array $args, string $key): int|null
    {
        $value = $args[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * @param array<mixed> $args
     */
    private function xref(array $args, string $key): string
    {
        // Models sometimes write "@I1@" instead of "I1".
        return trim($this->string($args, $key), " \t@");
    }

    /**
     * @param array<string,array<string,string>> $properties
     * @param list<string>                       $required
     *
     * @return array<string,mixed>
     */
    private function definition(string $name, string $description, array $properties, array $required): array
    {
        return [
            'type'     => 'function',
            'function' => [
                'name'        => $name,
                'description' => $description,
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => $properties === [] ? new \stdClass() : $properties,
                    'required'   => $required,
                ],
            ],
        ];
    }
}
