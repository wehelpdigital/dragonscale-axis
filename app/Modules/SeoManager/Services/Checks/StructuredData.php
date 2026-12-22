<?php

namespace App\Modules\SeoManager\Services\Checks;

/**
 * A page's structured data (schema.org): its JSON-LD blocks read and checked against what
 * Google asks of each rich-result type, plus the microdata types it declares.
 *
 * Each rule is [required, recommended]; "a|b" means one of them is enough. Required ones
 * missing stop the rich result (errors); recommended ones missing make it weaker (warnings,
 * only on the top-level items so nested authors and publishers do not flood the list).
 * Recommended fields in ONLY_IF_TRUE are never counted as missing.
 */
final class StructuredData
{
    const RULES = [
        'Product' => [['name', 'offers|review|aggregateRating'], ['image', 'description', 'brand', 'sku']],
        'Offer' => [['price|priceSpecification|lowPrice'], ['priceCurrency', 'availability', 'url']],
        'AggregateOffer' => [['lowPrice', 'priceCurrency'], ['offerCount', 'highPrice']],
        'AggregateRating' => [['ratingValue', 'ratingCount|reviewCount'], ['bestRating']],
        'Review' => [['author', 'reviewRating'], ['datePublished']],
        'Rating' => [['ratingValue'], []],
        'BreadcrumbList' => [['itemListElement'], []],
        'FAQPage' => [['mainEntity'], []],
        'Question' => [['name', 'acceptedAnswer|suggestedAnswer'], []],
        'Answer' => [['text'], []],
        'Event' => [['name', 'startDate', 'location'], ['endDate', 'eventStatus', 'image', 'description', 'offers', 'organizer']],
        'Recipe' => [['name', 'image'], ['author', 'datePublished', 'description', 'recipeIngredient', 'recipeInstructions']],
        'VideoObject' => [['name', 'thumbnailUrl', 'uploadDate'], ['description', 'contentUrl|embedUrl', 'duration']],
        'Article' => [[], ['headline', 'image', 'datePublished', 'author']],
        'LocalBusiness' => [['name', 'address'], ['telephone', 'url', 'image', 'geo', 'openingHoursSpecification|openingHours', 'priceRange']],
        'Organization' => [[], ['name', 'url', 'logo']],
        'WebSite' => [[], ['name', 'url']],
        'HowTo' => [['name', 'step'], ['image', 'totalTime']],
        'Course' => [['name', 'description'], ['provider']],
        'JobPosting' => [['title', 'description', 'datePosted', 'hiringOrganization', 'jobLocation|jobLocationType'], ['validThrough', 'baseSalary', 'employmentType']],
        'SoftwareApplication' => [['name'], ['offers', 'aggregateRating|review', 'applicationCategory', 'operatingSystem']],
        'TouristAttraction' => [['name'], ['address|geo', 'description', 'image']],
        'ImageObject' => [['contentUrl|url'], []],
    ];

    /**
     * Recommended fields that state a fact only the business knows: how long a how-to takes, the
     * ratings or reviews people gave an app. A page that does not have the fact has to leave the
     * field out, so a missing one is never a warning (it kept fixed pages "not done": the desktop
     * app rightly would not invent a total time; made-up ratings are against Google's rules).
     */
    const ONLY_IF_TRUE = ['totalTime', 'aggregateRating|review'];

    /** Types checked with another type's rule. */
    const ALIAS = [
        'NewsArticle' => 'Article', 'BlogPosting' => 'Article', 'TechArticle' => 'Article', 'Report' => 'Article', 'ScholarlyArticle' => 'Article',
        'Hotel' => 'LocalBusiness', 'Resort' => 'LocalBusiness', 'LodgingBusiness' => 'LocalBusiness', 'BedAndBreakfast' => 'LocalBusiness',
        'Hostel' => 'LocalBusiness', 'Motel' => 'LocalBusiness', 'Campground' => 'LocalBusiness', 'Restaurant' => 'LocalBusiness',
        'FoodEstablishment' => 'LocalBusiness', 'CafeOrCoffeeShop' => 'LocalBusiness', 'BarOrPub' => 'LocalBusiness', 'Bakery' => 'LocalBusiness',
        'Store' => 'LocalBusiness', 'TravelAgency' => 'LocalBusiness', 'ProfessionalService' => 'LocalBusiness', 'SportsActivityLocation' => 'LocalBusiness',
        'EntertainmentBusiness' => 'LocalBusiness', 'HealthAndBeautyBusiness' => 'LocalBusiness', 'MedicalBusiness' => 'LocalBusiness',
        'HomeAndConstructionBusiness' => 'LocalBusiness', 'AutomotiveBusiness' => 'LocalBusiness', 'FinancialService' => 'LocalBusiness',
        'MobileApplication' => 'SoftwareApplication', 'WebApplication' => 'SoftwareApplication', 'VacationRental' => 'LocalBusiness',
        'NGO' => 'Organization', 'Corporation' => 'Organization', 'EducationalOrganization' => 'Organization', 'OnlineStore' => 'Organization',
    ];

    /** The types that say who the site is (one of them on the home page). */
    const IDENTITY = ['Organization', 'LocalBusiness', 'WebSite', 'Person'];

    /**
     * @param string[] $jsonLd    the text of each <script type="application/ld+json">
     * @param string[] $microdata the itemtype values of the page
     * @return array{blocks: int, types: string[], invalid: string[], errors: array, warnings: array}
     */
    public static function check(array $jsonLd, array $microdata = []): array
    {
        $out = ['blocks' => count($jsonLd), 'types' => [], 'invalid' => [], 'errors' => [], 'warnings' => []];
        foreach ($jsonLd as $n => $raw) {
            $text = trim(preg_replace(['/^\s*<!--/', '/-->\s*$/', '/^\s*\/\/\s*<!\[CDATA\[/', '/\/\/\s*\]\]>\s*$/'], '', (string) $raw));
            if ($text === '') {
                $out['invalid'][] = 'Block ' . ($n + 1) . ' is empty.';
                continue;
            }
            $data = json_decode($text, true);
            if (!is_array($data)) {
                $out['invalid'][] = 'Block ' . ($n + 1) . ' is not valid JSON (' . json_last_error_msg() . ')' . self::near($text) . '.';
                continue;
            }
            $tops = array_is_list($data) ? $data : [$data];
            foreach ($tops as $top) {
                if (!is_array($top)) {
                    continue;
                }
                $ctx = json_encode($top['@context'] ?? null);
                $graph = isset($top['@graph']) && is_array($top['@graph']) ? $top['@graph'] : null;
                if (!str_contains(strtolower((string) $ctx), 'schema.org')) {
                    $out['errors'][] = ['type' => self::typesOf($top)[0] ?? 'item', 'missing' => ['@context (https://schema.org)'], 'where' => 'block ' . ($n + 1)];
                }
                foreach ($graph ?? [$top] as $node) {
                    if (is_array($node)) {
                        self::walk($node, $out, 0, 'block ' . ($n + 1));
                    }
                }
            }
        }
        foreach ($microdata as $t) {
            $type = self::short((string) $t);
            if ($type !== '') {
                $out['types'][] = $type;
            }
        }
        $out['types'] = array_values(array_unique($out['types']));
        $out['errors'] = array_slice($out['errors'], 0, 20);
        $out['warnings'] = array_slice($out['warnings'], 0, 20);

        return $out;
    }

    private static function walk(array $node, array &$out, int $depth, string $where): void
    {
        if ($depth > 6) {
            return;
        }
        if (array_is_list($node)) {
            foreach ($node as $child) {
                if (is_array($child)) {
                    self::walk($child, $out, $depth + 1, $where);
                }
            }

            return;
        }
        $types = self::typesOf($node);
        foreach ($types as $type) {
            $out['types'][] = $type;
            $rule = self::RULES[$type] ?? self::RULES[self::ALIAS[$type] ?? ''] ?? null;
            if ($rule) {
                $missing = self::missing($node, $rule[0]);
                if ($missing) {
                    $out['errors'][] = ['type' => $type, 'missing' => $missing, 'where' => $where];
                }
                if ($depth === 0 && ($weak = self::missing($node, array_diff($rule[1], self::ONLY_IF_TRUE)))) {
                    $out['warnings'][] = ['type' => $type, 'missing' => $weak, 'where' => $where];
                }
            }
            if ($type === 'BreadcrumbList') {
                self::breadcrumbs($node, $out, $where);
            }
            if ($type === 'FAQPage' && isset($node['mainEntity']) && is_array($node['mainEntity']) && !$node['mainEntity']) {
                $out['errors'][] = ['type' => 'FAQPage', 'missing' => ['mainEntity (the questions)'], 'where' => $where];
            }
        }
        foreach ($node as $k => $v) {
            if (is_array($v) && $k !== '@context' && !($types && in_array('BreadcrumbList', $types, true) && $k === 'itemListElement')) {
                self::walk($v, $out, $depth + 1, $where);
            }
        }
    }

    /** A breadcrumb trail: each step has a position and a name, and every step but the last a link. */
    private static function breadcrumbs(array $node, array &$out, string $where): void
    {
        $items = $node['itemListElement'] ?? null;
        if (!is_array($items) || !$items) {
            return;   // already reported as missing
        }
        $items = array_is_list($items) ? $items : [$items];
        $last = count($items) - 1;
        foreach ($items as $i => $it) {
            if (!is_array($it)) {
                continue;
            }
            $miss = [];
            if (!self::has($it, 'position')) {
                $miss[] = 'position';
            }
            $item = $it['item'] ?? null;
            if (!self::has($it, 'name') && !(is_array($item) && self::has($item, 'name'))) {
                $miss[] = 'name';
            }
            if ($i < $last && !self::has($it, 'item')) {
                $miss[] = 'item (the link)';
            }
            if ($miss) {
                $out['errors'][] = ['type' => 'BreadcrumbList step ' . ($i + 1), 'missing' => $miss, 'where' => $where];
            }
        }
    }

    private static function missing(array $node, array $props): array
    {
        $miss = [];
        foreach ($props as $p) {
            $any = false;
            foreach (explode('|', $p) as $alt) {
                if (self::has($node, $alt)) {
                    $any = true;
                    break;
                }
            }
            if (!$any) {
                $miss[] = str_replace('|', ' or ', $p);
            }
        }

        return $miss;
    }

    private static function has(array $node, string $prop): bool
    {
        if (!array_key_exists($prop, $node)) {
            return false;
        }
        $v = $node[$prop];

        return !($v === null || $v === '' || $v === []);
    }

    /** "https://schema.org/Product", "schema:Product", ["Product", "Thing"] -> short names. */
    public static function typesOf(array $node): array
    {
        $t = $node['@type'] ?? null;
        if ($t === null) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($x) => is_string($x) ? self::short($x) : '', (array) $t)));
    }

    private static function short(string $type): string
    {
        $type = trim($type);
        $type = preg_replace('#^(https?://)?(www\.)?schema\.org/#i', '', $type);

        return trim((string) preg_replace('/^schema:/i', '', $type), '/ ');
    }

    /** Where in the text a parse error is, roughly. */
    private static function near(string $text): string
    {
        return mb_strlen($text) > 0 ? ', starting "' . mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 40) . '…"' : '';
    }
}
