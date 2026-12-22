<?php

namespace App\Modules\SeoManager\Services\Growth;

/**
 * The rules every article of the content growth is held to (2026-12-23; the user: "using our SEO rules
 * (research seo rules in yoast) and complete setup like image alt and desc and titles, schema, meta tags").
 *
 * - SEO: Yoast SEO's analysis (yoastseo's scoring: keyphrase length 1-4 content words, in the SEO title (at
 *   the start), title 35-60 characters (about 600 px), meta description 120-156 characters with the
 *   keyphrase once or twice, keyphrase in the slug, the introduction, 30-75 % of the subheadings and the
 *   image alt texts, density 0.5-3 %, one H1, at least 300 words (900 for an article meant to rank), internal
 *   and outbound links, alt texts 10-200 characters that are not "image of").
 * - Readability: Yoast's readability analysis (at most 25 % of sentences over 20 words, paragraphs up to 150
 *   words, a subheading at least every 300 words, passive voice under 10 %, transition words in 30 %, never
 *   3 sentences in a row starting with the same word, Flesch reading ease 60 or more); English only.
 * - Answers (AEO / GEO / AIO: answer engines, generative engines, AI overviews): a direct answer first, key
 *   points, question headings, lists or tables, an FAQ, facts with numbers, sources, structured data.
 *
 * Every check is pass, warn or fail with a note written to be handed to the writer as it is.
 */
final class ContentRules
{
    const MIN_WORDS = 900;
    const ANSWER_WORDS = 400;   // an answer page (one question answered fully): shorter, to the point

    /** The words a piece needs: an answer page fewer than an article. */
    public static function minWords(?string $kind): int
    {
        return $kind === 'answer' ? self::ANSWER_WORDS : self::MIN_WORDS;
    }

    const FUNCTION_WORDS = ['a', 'an', 'the', 'of', 'in', 'on', 'for', 'to', 'and', 'or', 'with', 'at', 'by', 'from', 'is', 'are', 'be', 'it', 'its', 'as', 'how', 'what',
        'ng', 'sa', 'ang', 'mga', 'na', 'at', 'ay', 'si', 'ni', 'kay'];

    const TRANSITIONS = ['also', 'but', 'so', 'because', 'for example', 'for instance', 'first', 'second', 'third', 'next', 'then', 'after that', 'finally', 'besides', 'instead',
        'in fact', 'as a result', 'however', 'therefore', 'moreover', 'meanwhile', 'in addition', 'similarly', 'likewise', 'on the other hand', 'although', 'though', 'while',
        'since', 'unless', 'otherwise', 'thus', 'hence', 'overall', 'in short', 'to sum up', 'above all', 'for this reason', 'that is why', 'even so', 'still', 'yet', 'of course',
        'in other words', 'at the same time', 'as well', 'furthermore', 'consequently', 'before', 'after', 'until', 'when', 'once', 'especially', 'namely', 'specifically',
        'in the end', 'as long as', 'even if', 'so that', 'in case', 'compared to', 'unlike', 'rather', 'first of all', 'to start', 'lastly'];

    const GROUPS = ['seo' => 'SEO (Yoast)', 'readability' => 'Readability (Yoast)', 'answers' => 'AI answers and featured snippets (AEO, GEO, AIO)', 'setup' => 'Meta tags, pictures and schema'];

    // ------------------------------------------------------------------ the shapes it reads

    /** An article written by ArticleWriter (any site but anee.io): sections in Markdown. */
    public static function fromArticle(array $a, string $lang = 'en'): array
    {
        $headings = [];
        $paragraphs = [];
        $sections = [];
        $lists = 0;
        $tables = 0;
        $internal = 0;
        $outbound = 0;
        $anchors = [];
        $body = '';
        foreach ((array) ($a['sections'] ?? []) as $s) {
            $level = (int) ($s['level'] ?? 2) === 3 ? 3 : 2;
            $h = trim((string) ($s['heading'] ?? ''));
            if ($h !== '') {
                $headings[] = [$level, $h];
            }
            $md = (string) ($s['body'] ?? '');
            [$i, $o, $an] = self::links($md);
            $internal += $i;
            $outbound += $o;
            $anchors = array_merge($anchors, $an);
            $lists += preg_match_all('/^\s*(?:[-*+]|\d+[.)])\s+\S/m', $md) ? 1 : 0;
            $tables += preg_match('/^\s*\|.+\|\s*$/m', $md) ? 1 : 0;
            $words = 0;
            foreach (preg_split('/\n\s*\n/', $md) as $chunk) {
                $plain = self::plain($chunk);
                if ($plain === '' || preg_match('/^\s*\|/', $chunk)) {
                    continue;
                }
                if (!preg_match('/^\s*(?:[-*+]|\d+[.)])\s+/m', $chunk)) {
                    $paragraphs[] = $plain;
                }
                $words += self::wordCount($plain);
                $body .= ' ' . $plain;
            }
            $sections[] = ['heading' => $h, 'words' => $words];
        }
        foreach ((array) ($a['steps'] ?? []) as $st) {
            $body .= ' ' . self::plain(($st['name'] ?? '') . '. ' . ($st['text'] ?? ''));
        }
        $faq = array_values(array_filter((array) ($a['faq'] ?? []), fn ($f) => is_array($f) && trim((string) ($f['q'] ?? '')) !== ''));
        foreach ($faq as $f) {
            $body .= ' ' . self::plain(($f['q'] ?? '') . ' ' . ($f['a'] ?? ''));
            [$i, $o] = self::links((string) ($f['a'] ?? ''));
            $internal += $i;
            $outbound += $o;
        }
        foreach ((array) ($a['sources'] ?? []) as $src) {
            if (preg_match('#^https?://#i', (string) ($src['url'] ?? ''))) {
                $outbound++;
            }
        }
        $intro = self::plain((string) ($a['excerpt'] ?? ''));

        return [
            'lang' => $lang, 'title' => (string) ($a['title'] ?? ''), 'metaTitle' => (string) ($a['metaTitle'] ?? ''), 'metaDescription' => (string) ($a['metaDescription'] ?? ''),
            'slug' => (string) ($a['slug'] ?? ''), 'focusKeyword' => (string) ($a['focusKeyword'] ?? ''), 'synonyms' => array_values(array_filter((array) ($a['synonyms'] ?? []), 'is_string')),
            'intro' => $intro, 'headings' => $headings, 'sections' => $sections, 'paragraphs' => array_merge([$intro], $paragraphs), 'text' => trim($intro . ' ' . $body),
            'images' => array_values(array_map(fn ($im) => ['alt' => (string) ($im['alt'] ?? ''), 'src' => (string) ($im['src'] ?? '')], array_filter((array) ($a['images'] ?? []), 'is_array'))),
            'internal' => $internal, 'outbound' => $outbound, 'anchors' => $anchors, 'faq' => $faq, 'lists' => $lists + (empty($a['steps']) ? 0 : 1) + (empty($a['takeaways']) ? 0 : 1),
            'tables' => $tables, 'takeaways' => count((array) ($a['takeaways'] ?? [])), 'steps' => count((array) ($a['steps'] ?? [])), 'schema' => (array) ($a['schemaTypes'] ?? []),
            // 2026-12-23 (Promote): it leads the reader to what the business offers, with a call to action
            'leads' => trim((string) ($a['cta']['title'] ?? '')) !== '' ? [] : ['It has no call to action that leads the reader to what the business offers.'],
            'leadsStrict' => false,
        ];
    }

    /** An anee.io page (as_site_pages: excerpt + blocks). */
    public static function fromAnee(array $p): array
    {
        $headings = [];
        $paragraphs = [];
        $sections = [['heading' => '', 'words' => 0]];
        $images = [];
        $faq = [];
        $lists = 0;
        $tables = 0;
        $internal = 0;
        $outbound = 0;
        $anchors = [];
        $steps = 0;
        $body = '';
        $add = function (string $plain) use (&$sections, &$body) {
            $sections[count($sections) - 1]['words'] += self::wordCount($plain);
            $body .= ' ' . $plain;
        };
        if (!empty($p['heroImage']['src'])) {
            $images[] = ['alt' => (string) ($p['heroImage']['alt'] ?? ''), 'src' => (string) $p['heroImage']['src']];
        }
        foreach ((array) ($p['blocks'] ?? []) as $b) {
            $type = (string) ($b['type'] ?? '');
            $texts = [];
            array_walk_recursive($b, function ($v, $k) use (&$texts) {
                if (is_string($v) && !in_array($k, ['type', 'url', 'src', 'tone', 'style', 'id', 'textTl'], true)) {
                    $texts[] = $v;
                }
            });
            [$i, $o, $an] = self::links(implode("\n", $texts));
            $internal += $i;
            $outbound += $o;
            $anchors = array_merge($anchors, $an);
            switch ($type) {
                case 'heading':
                    $headings[] = [(int) ($b['level'] ?? 2) === 3 ? 3 : 2, (string) ($b['text'] ?? '')];
                    $sections[] = ['heading' => (string) ($b['text'] ?? ''), 'words' => 0];
                    break;
                case 'text':
                    foreach (preg_split('/\n\s*\n/', (string) ($b['text'] ?? '')) as $chunk) {
                        if (($plain = self::plain($chunk)) !== '') {
                            $paragraphs[] = $plain;
                            $add($plain);
                        }
                    }
                    break;
                case 'image':
                    $images[] = ['alt' => (string) ($b['alt'] ?? ''), 'src' => (string) ($b['src'] ?? '')];
                    break;
                case 'faq':
                    foreach ((array) ($b['items'] ?? []) as $f) {
                        $faq[] = ['q' => (string) ($f['q'] ?? ''), 'a' => (string) ($f['a'] ?? '')];
                    }
                    $add(self::plain(implode(' ', $texts)));
                    break;
                case 'links':
                case 'sources':
                case 'cta':
                    foreach ((array) ($b['items'] ?? []) as $it) {
                        $u = (string) ($it['url'] ?? '');
                        preg_match('#^https?://#i', $u) ? $outbound++ : ($u !== '' ? $internal++ : null);
                    }
                    if ($type === 'cta' && ($u = (string) ($b['url'] ?? '')) !== '') {
                        preg_match('#^https?://#i', $u) ? $outbound++ : $internal++;
                    }
                    break;
                default:
                    $lists += in_array($type, ['list', 'steps'], true) ? 1 : 0;
                    $tables += $type === 'table' ? 1 : 0;
                    $steps += $type === 'steps' ? count((array) ($b['items'] ?? [])) : 0;
                    $add(self::plain(implode(' ', $texts)));
            }
        }
        $intro = self::plain((string) ($p['excerpt'] ?? ''));

        return [
            'lang' => (string) ($p['lang'] ?? 'en') ?: 'en', 'title' => (string) ($p['title'] ?? ''), 'metaTitle' => (string) ($p['metaTitle'] ?? ''),
            'metaDescription' => (string) ($p['metaDescription'] ?? ''), 'slug' => (string) ($p['slug'] ?? ''), 'focusKeyword' => (string) ($p['focusKeyword'] ?? ''),
            'synonyms' => array_values(array_filter((array) ($p['keywords'] ?? []), 'is_string')), 'intro' => $intro, 'headings' => $headings, 'sections' => $sections,
            'paragraphs' => array_merge([$intro], $paragraphs), 'text' => trim($intro . ' ' . $body), 'images' => $images, 'internal' => $internal, 'outbound' => $outbound,
            'anchors' => $anchors, 'faq' => $faq, 'lists' => $lists, 'tables' => $tables, 'takeaways' => 0, 'steps' => $steps,
            // anee.io draws Article, FAQPage and HowTo data from the page's own blocks
            'schema' => array_values(array_filter(['Article', $faq ? 'FAQPage' : null, $steps ? 'HowTo' : null, 'BreadcrumbList'])),
            // 2026-12-23 (Promote): anee.io is the answer: the tool named, a call to action that names it
            'format' => 'anee', 'leads' => Promote::aneeProblems($p), 'leadsStrict' => true,
        ];
    }

    // ------------------------------------------------------------------ the checks

    /** @return list<array{key: string, group: string, label: string, state: string, note: string}> */
    public static function check(array $x): array
    {
        $out = [];
        $put = function (string $key, string $group, string $label, string $state, string $note) use (&$out) {
            $out[] = compact('key', 'group', 'label', 'state', 'note');
        };
        $focus = trim(mb_strtolower((string) $x['focusKeyword']));
        $words = self::contentWords($focus);
        $all = array_merge([$focus], array_map('mb_strtolower', $x['synonyms']));
        $has = fn (string $text) => $focus !== '' && self::hasAll($text, $words);
        $text = (string) $x['text'];
        $count = self::wordCount($text);
        $sentences = self::sentences($text);

        // ---- SEO (Yoast)
        $n = count($words);
        if ($focus === '') {
            $put('keyphrase', 'seo', 'Focus keyphrase', 'fail', 'There is no focus keyphrase.');
        } else {
            $put('keyphrase', 'seo', 'Keyphrase length', $n <= 4 ? 'pass' : ($n <= 8 ? 'warn' : 'fail'),
                'The focus keyphrase "' . $focus . '" has ' . $n . ' content word' . ($n === 1 ? '' : 's') . ($n <= 4 ? '.' : ': keep it to 1 to 4.'));
        }
        $mt = (string) $x['metaTitle'];
        $mtl = mb_strlen($mt);
        $starts = $focus !== '' && str_starts_with(self::norm($mt), self::norm($focus));
        $put('title_keyphrase', 'seo', 'Keyphrase in the SEO title', $starts ? 'pass' : ($has($mt) ? 'warn' : 'fail'),
            $starts ? 'The SEO title starts with the keyphrase.' : ($has($mt) ? 'Move the keyphrase to the start of the SEO title.' : 'The SEO title (metaTitle) does not have the keyphrase.'));
        $put('title_length', 'seo', 'SEO title length', $mtl >= 35 && $mtl <= 60 ? 'pass' : ($mtl >= 25 && $mtl <= 65 ? 'warn' : 'fail'),
            'The SEO title has ' . $mtl . ' characters; 35 to 60 fit in Google (about 600 pixels).');
        $md = (string) $x['metaDescription'];
        $mdl = mb_strlen($md);
        $put('desc_length', 'seo', 'Meta description length', $mdl >= 120 && $mdl <= 156 ? 'pass' : ($mdl >= 100 && $mdl <= 170 ? 'warn' : 'fail'),
            $mdl ? 'The meta description has ' . $mdl . ' characters; 120 to 156 is right.' : 'There is no meta description.');
        $inDesc = $focus !== '' ? self::occurrences($md, $words) : 0;
        $put('desc_keyphrase', 'seo', 'Keyphrase in the meta description', $inDesc >= 1 && $inDesc <= 2 ? 'pass' : 'fail',
            $inDesc ? ($inDesc <= 2 ? 'The meta description has the keyphrase.' : 'The meta description has the keyphrase ' . $inDesc . ' times; once or twice.') : 'Put the keyphrase in the meta description.');
        $slugWords = preg_split('/[-_]+/', mb_strtolower((string) $x['slug']));
        $slugHas = $words ? count(array_filter($words, fn ($w) => self::inList($w, $slugWords))) : 0;
        $put('slug', 'seo', 'Keyphrase in the slug', $words && ($n <= 2 ? $slugHas === $n : $slugHas > $n / 2) ? 'pass' : ($slugHas ? 'warn' : 'fail'),
            'The slug "' . $x['slug'] . '" ' . ($slugHas === $n ? 'has the keyphrase.' : 'should have the keyphrase\'s words.'));
        $put('intro', 'seo', 'Keyphrase in the introduction', $has((string) $x['intro']) ? 'pass' : 'fail',
            $has((string) $x['intro']) ? 'The first paragraph has the keyphrase.' : 'Use the keyphrase in the first paragraph (the excerpt).');
        $occ = $focus !== '' ? self::occurrences($text, $words) : 0;
        $density = $count ? $occ / $count * 100 : 0;
        $put('density', 'seo', 'Keyphrase density', $density >= 0.5 && $density <= 3 ? 'pass' : ($occ === 0 || $density > 4 ? 'fail' : 'warn'),
            'The keyphrase is used ' . $occ . ' time' . ($occ === 1 ? '' : 's') . ' in ' . $count . ' words (' . number_format($density, 1) . ' %); 0.5 to 3 % reads naturally.');
        $heads = array_map(fn ($h) => $h[1], $x['headings']);
        $withKey = count(array_filter($heads, fn ($h) => array_filter($all, fn ($k) => $k !== '' && self::hasAll($h, self::contentWords($k)))));
        $share = $heads ? $withKey / count($heads) * 100 : 0;
        $put('subheadings', 'seo', 'Keyphrase in subheadings', !$heads ? ($count > 300 ? 'fail' : 'pass') : ($share >= 30 && $share <= 75 ? 'pass' : ($withKey ? 'warn' : 'fail')),
            $heads ? $withKey . ' of ' . count($heads) . ' subheadings have the keyphrase or a synonym (' . round($share) . ' %); 30 to 75 % is right.' : 'There are no subheadings.');
        $h1 = count(array_filter($x['headings'], fn ($h) => $h[0] === 1));
        $put('single_h1', 'seo', 'One H1', $h1 === 0 ? 'pass' : 'fail', $h1 === 0 ? 'The title is the only H1.' : 'Only the title may be an H1: make the other ones H2.');
        $min = self::minWords($x['kind'] ?? null);
        $put('length', 'seo', 'Text length', $count >= $min ? 'pass' : ($count >= 300 ? 'warn' : 'fail'),
            'The text has ' . $count . ' words; at least ' . $min . ' for ' . ($min === self::MIN_WORDS ? 'an article' : 'an answer page') . ' meant to rank (Yoast: 300 at the least).');
        $put('internal_links', 'seo', 'Internal links', $x['internal'] >= 2 ? 'pass' : ($x['internal'] ? 'warn' : 'fail'),
            $x['internal'] . ' link' . ($x['internal'] === 1 ? '' : 's') . ' to other pages of the site; at least 2.');
        $put('outbound_links', 'seo', 'Outbound links', $x['outbound'] >= 1 ? 'pass' : 'warn',
            $x['outbound'] ? $x['outbound'] . ' link' . ($x['outbound'] === 1 ? '' : 's') . ' to sources.' : 'Link to at least one good source.');
        $competing = array_filter($x['anchors'], fn ($a) => $focus !== '' && self::norm($a) === self::norm($focus));
        $put('competing_links', 'seo', 'Competing links', $competing ? 'fail' : 'pass',
            $competing ? 'A link\'s words are exactly the keyphrase: that tells Google the other page is about it. Use other words.' : 'No link competes for the keyphrase.');

        // ---- pictures, meta tags, schema
        $imgs = $x['images'];
        $alts = array_map(fn ($i) => trim((string) $i['alt']), $imgs);
        $withAlt = array_filter($alts, 'strlen');
        $keyAlts = count(array_filter($alts, fn ($a) => $words && self::share($a, $words) >= 0.5));
        $put('images', 'setup', 'Pictures', $imgs ? 'pass' : 'warn', $imgs ? count($imgs) . ' picture' . (count($imgs) === 1 ? '' : 's') . '.' : 'Add at least one picture.');
        if ($imgs) {
            $ok = count($imgs) < 5 ? $keyAlts >= 1 : ($keyAlts / count($imgs) >= 0.3 && $keyAlts / count($imgs) <= 0.75);
            $put('alt_keyphrase', 'setup', 'Keyphrase in the alt texts', $ok ? 'pass' : 'warn',
                $keyAlts . ' of ' . count($imgs) . ' alt texts have the keyphrase' . (count($imgs) < 5 ? '; at least one.' : '; 30 to 75 % of them.'));
            $bad = array_filter($alts, fn ($a) => mb_strlen($a) < 10 || mb_strlen($a) > 200 || preg_match('/^(image|picture|photo|larawan) of\b|\.(jpe?g|png|webp|gif)$/i', $a));
            $put('alt_text', 'setup', 'Alt texts', count($withAlt) === count($imgs) && !$bad ? 'pass' : 'fail',
                count($withAlt) < count($imgs) ? 'A picture has no alt text.' : ($bad ? 'Alt texts describe what is in the picture in 10 to 200 characters, never "image of" or a file name.' : 'Every picture has a describing alt text.'));
            $dupes = count($withAlt) - count(array_unique(array_map('mb_strtolower', $withAlt)));
            if ($dupes) {
                $put('alt_unique', 'setup', 'Different alt texts', 'warn', 'Two pictures have the same alt text.');
            }
        }
        $types = array_map('strtolower', $x['schema']);
        $put('schema', 'setup', 'Structured data', in_array('article', $types, true) || in_array('blogposting', $types, true) ? 'pass' : 'fail',
            $types ? 'Structured data: ' . implode(', ', $x['schema']) . '.' : 'There is no structured data (Article / BlogPosting).');

        // ---- readability (Yoast), English only
        if (($x['lang'] ?? 'en') === 'en' && $sentences) {
            $long = count(array_filter($sentences, fn ($s) => self::wordCount($s) > 20));
            $pct = $long / count($sentences) * 100;
            $put('sentence_length', 'readability', 'Sentence length', $pct <= 25 ? 'pass' : ($pct <= 30 ? 'warn' : 'fail'),
                round($pct) . ' % of sentences have more than 20 words; at most 25 %.');
            $maxP = 0;
            foreach ($x['paragraphs'] as $p) {
                $maxP = max($maxP, self::wordCount($p));
            }
            $put('paragraph_length', 'readability', 'Paragraph length', $maxP <= 150 ? 'pass' : ($maxP <= 200 ? 'warn' : 'fail'),
                'The longest paragraph has ' . $maxP . ' words; at most 150.');
            $maxS = 0;
            foreach ($x['sections'] as $s) {
                $maxS = max($maxS, (int) $s['words']);
            }
            $put('subheading_spread', 'readability', 'Subheading distribution', $maxS <= 300 ? 'pass' : ($maxS <= 350 ? 'warn' : 'fail'),
                'The longest stretch without a subheading has ' . $maxS . ' words; at most 300.');
            $passive = count(array_filter($sentences, [self::class, 'passive']));
            $pp = $passive / count($sentences) * 100;
            $put('passive', 'readability', 'Passive voice', $pp <= 10 ? 'pass' : ($pp <= 15 ? 'warn' : 'fail'), round($pp) . ' % of sentences are passive; at most 10 %.');
            $tr = count(array_filter($sentences, [self::class, 'hasTransition']));
            $tp = $tr / count($sentences) * 100;
            $put('transitions', 'readability', 'Transition words', $tp >= 30 ? 'pass' : ($tp >= 20 ? 'warn' : 'fail'), round($tp) . ' % of sentences have a transition word; at least 30 %.');
            $run = self::sameStart($sentences);
            $put('consecutive', 'readability', 'Sentence beginnings', $run < 3 ? 'pass' : 'fail',
                $run < 3 ? 'No three sentences in a row start with the same word.' : $run . ' sentences in a row start with the same word: vary them.');
            $flesch = self::flesch($sentences);
            $put('flesch', 'readability', 'Flesch reading ease', $flesch >= 60 ? 'pass' : ($flesch >= 50 ? 'warn' : 'fail'),
                'Flesch reading ease ' . round($flesch) . '; 60 or more reads easily (shorter sentences, shorter words).');
        }

        // ---- answer engines, generative engines, AI overviews
        $iw = self::wordCount((string) $x['intro']);
        $anee = ($x['format'] ?? '') === 'anee';
        $put('answer_first', 'answers', $anee ? 'The answer first' : 'A direct answer first', $iw >= 25 && $iw <= 80 && $has((string) $x['intro']) ? 'pass' : ($iw ? 'warn' : 'fail'),
            'The first paragraph has ' . $iw . ' words; 25 to 80 that answer the main question'
            . ($anee ? ' (what it depends on, and that the anee.io tool works it out for the farmer\'s own lot)' : ' directly') . ', with the keyphrase, so an AI or a featured snippet can quote it.');
        if (array_key_exists('leads', $x)) {
            $leads = (array) $x['leads'];
            $put('leads', 'answers', $anee ? 'Leads to anee.io' : 'Leads to what the business offers', $leads ? (empty($x['leadsStrict']) ? 'warn' : 'fail') : 'pass',
                $leads ? implode(' ', $leads) . ($anee ? ' Name the anee.io tool that works it out for the farmer\'s own lot, why it matters, and end with a call to action that names it (no ready amounts).' : '')
                    : ($anee ? 'It names the anee.io tool and its call to action leads there.' : 'Its call to action leads the reader to what the business offers.'));
        }
        $nf = count($x['faq']);
        $put('faq', 'answers', 'Questions and answers', $nf >= 3 && $nf <= 8 ? 'pass' : ($nf ? 'warn' : 'fail'),
            $nf ? $nf . ' questions with answers (FAQ data); 3 to 8.' : 'Add 3 to 8 questions people really ask, each with a short direct answer.');
        $qh = count(array_filter($heads, fn ($h) => str_ends_with(trim($h), '?') || preg_match('/^(what|how|why|when|where|which|who|can|is|are|does|do|should|ano|paano|bakit|kailan|saan|magkano|alin|sino)\b/i', trim($h))));
        $put('question_headings', 'answers', 'Headings people ask', $qh >= 2 ? 'pass' : ($qh ? 'warn' : 'fail'),
            $qh . ' subheading' . ($qh === 1 ? ' is' : 's are') . ' a question people ask; at least 2.');
        $put('lists', 'answers', 'Lists or tables', $x['lists'] + $x['tables'] >= 2 ? 'pass' : ($x['lists'] + $x['tables'] ? 'warn' : 'fail'),
            ($x['lists'] + $x['tables']) . ' lists, steps or tables; AI answers quote them: at least 2.');
        $numbers = preg_match_all('/\b\d[\d,.]*\s*(%|percent|php|₱|pesos?|kg|g|ml|l|cm|m|km|ha|hectares?|days?|weeks?|months?|years?|hours?|minutes?|cavans?|sacks?|bags?|\b)/iu', $text);
        $put('facts', 'answers', 'Facts with numbers', $numbers >= 5 ? 'pass' : ($numbers >= 2 ? 'warn' : 'fail'),
            $numbers . ' facts with numbers; generative engines cite pages with exact figures: at least 5.');
        $put('sources', 'answers', 'Sources', $x['outbound'] >= 2 ? 'pass' : ($x['outbound'] ? 'warn' : 'fail'), $x['outbound'] . ' source link' . ($x['outbound'] === 1 ? '' : 's') . '; at least 2 trusted ones.');
        $put('faq_schema', 'answers', 'FAQ data for answer engines', in_array('faqpage', $types, true) ? 'pass' : ($nf ? 'warn' : 'fail'),
            in_array('faqpage', $types, true) ? 'The questions go out as FAQPage data.' : 'The questions are not marked as FAQPage data.');

        return $out;
    }

    /** 0-100: pass 1, warn ½, fail 0. */
    public static function score(array $checks): int
    {
        if (!$checks) {
            return 0;
        }
        $p = array_sum(array_map(fn ($c) => ['pass' => 1, 'warn' => 0.5][$c['state']] ?? 0, $checks));

        return (int) round($p / count($checks) * 100);
    }

    /** What is not right yet, one line each, to hand back to the writer. */
    public static function problems(array $checks, bool $warnings = true): array
    {
        return array_values(array_map(fn ($c) => $c['label'] . ': ' . $c['note'], array_filter($checks, fn ($c) => $c['state'] === 'fail' || ($warnings && $c['state'] === 'warn'))));
    }

    public static function failures(array $checks): int
    {
        return count(array_filter($checks, fn ($c) => $c['state'] === 'fail'));
    }

    /** The rules in words, for the writer's instructions (the same numbers the checks use). */
    public static function rules(?string $kind = null, ?string $format = null): string
    {
        $first = $format === 'anee'
            ? 'the first paragraph answers the main question honestly in 25 to 80 words with the keyphrase: what the answer depends on, and that the anee.io tool works it out for the reader\'s own lot (never a ready amount, rate, product or schedule), so it can be quoted as it is. '
            : 'the first paragraph answers the main question directly in 25 to 80 words with the keyphrase, so it can be quoted as it is. ';

        return "SEO (Yoast): one focus keyphrase of 1 to 4 content words. The SEO title (metaTitle) starts with it and has 35 to 60 characters. The meta description has 120 to 156 characters and the keyphrase once. "
            . "The slug is the keyphrase's words joined by hyphens. The keyphrase is in the first paragraph, in 30 to 75 percent of the H2 and H3 subheadings (or a synonym), and makes 0.5 to 3 percent of the words. "
            . "The title is the only H1: sections are H2, with H3 only inside an H2. At least " . self::minWords($kind) . " words. At least 2 links to other pages of the site (only from the list given), at least 2 links to trusted sources. "
            . "A link's words are never exactly the keyphrase.\n"
            . "Readability (Yoast): at most a quarter of sentences over 20 words, paragraphs of 2 to 4 sentences and never over 150 words, a subheading at least every 300 words, passive voice in under 10 percent of sentences, "
            . "transition words (also, but, so, because, for example, first, then, after that, finally, however, as a result) in at least 30 percent of sentences, never three sentences in a row starting with the same word, short common words (Flesch reading ease 60 or more).\n"
            . "Answer engines, generative engines and AI overviews (AEO, GEO, AIO): " . $first
            . "Then 3 to 5 key points. At least 2 subheadings are the questions people ask, each answered in its first sentence. Use lists, numbered steps and tables where they help. "
            . "Give exact facts with numbers (at least 5), each true and from the research notes, and name where they come from. End with 3 to 8 questions people really ask, each with a direct answer of 2 to 4 sentences. "
            . "Write about the entities by their full names (places, products, organizations), and say who the page is for.\n"
            . "Pictures: every picture has an alt text of 10 to 200 characters that says what is in it (one or two of them with the keyphrase, never \"image of\"), a title and a caption.";
    }

    // ------------------------------------------------------------------ text helpers

    public static function plain(string $md): string
    {
        $s = preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $md);
        $s = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $s);
        $s = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+/mu', '', $s);
        $s = preg_replace('/[*_`|]+/u', ' ', $s);
        $s = preg_replace('/^\s*:?-{3,}:?\s*$/mu', ' ', $s);

        return trim(preg_replace('/\s+/u', ' ', strip_tags((string) $s)));
    }

    /** [internal, outbound, anchor texts] of the Markdown links in a text. */
    private static function links(string $md): array
    {
        preg_match_all('/(?<!!)\[([^\]]+)\]\(([^)\s]+)\)/u', $md, $m, PREG_SET_ORDER);
        $in = 0;
        $out = 0;
        $anchors = [];
        foreach ($m as $l) {
            preg_match('#^https?://#i', $l[2]) ? $out++ : $in++;
            $anchors[] = $l[1];
        }

        return [$in, $out, $anchors];
    }

    public static function wordCount(string $s): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $s);
    }

    private static function words(string $s): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', mb_strtolower($s), $m);

        return $m[0];
    }

    public static function contentWords(string $phrase): array
    {
        return array_values(array_filter(self::words($phrase), fn ($w) => !in_array($w, self::FUNCTION_WORDS, true)));
    }

    private static function norm(string $s): string
    {
        return implode(' ', self::words($s));
    }

    /** A word, or its plural / singular. */
    private static function inList(string $w, array $list): bool
    {
        foreach ([$w, $w . 's', $w . 'es', preg_replace('/(es|s)$/u', '', $w)] as $f) {
            if ($f !== '' && in_array($f, $list, true)) {
                return true;
            }
        }

        return false;
    }

    private static function hasAll(string $text, array $words): bool
    {
        if (!$words) {
            return false;
        }
        $have = self::words($text);
        foreach ($words as $w) {
            if (!self::inList($w, $have)) {
                return false;
            }
        }

        return true;
    }

    private static function share(string $text, array $words): float
    {
        $have = self::words($text);

        return $words ? count(array_filter($words, fn ($w) => self::inList($w, $have))) / count($words) : 0;
    }

    /** Sentences that have every content word of the keyphrase (Yoast counts a keyphrase that way). */
    private static function occurrences(string $text, array $words): int
    {
        if (!$words) {
            return 0;
        }

        return count(array_filter(self::sentences($text), fn ($s) => self::hasAll($s, $words)));
    }

    public static function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+(?=[\p{Lu}\p{N}"“\'(])/u', trim($text)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => self::wordCount($s) >= 3));
    }

    public static function passive(string $s): bool
    {
        return (bool) preg_match('/\b(am|is|are|was|were|be|been|being|get|gets|got|gotten)\s+(?:\w+ly\s+)?(?:\w+ed|\w+en|made|done|given|taken|seen|known|shown|found|built|sold|grown|held|kept|left|paid|put|set|told|used|bought|brought|caught|fed|led|meant|sent|spent|thought|won|written)\b/i', $s);
    }

    public static function hasTransition(string $s): bool
    {
        $l = ' ' . self::norm($s) . ' ';
        foreach (self::TRANSITIONS as $t) {
            if (str_contains($l, ' ' . $t . ' ')) {
                return true;
            }
        }

        return false;
    }

    /** The longest run of sentences starting with the same word. */
    private static function sameStart(array $sentences): int
    {
        $best = 0;
        $run = 0;
        $last = null;
        foreach ($sentences as $s) {
            $first = self::words($s)[0] ?? '';
            $run = $first !== '' && $first === $last ? $run + 1 : 1;
            $last = $first;
            $best = max($best, $run);
        }

        return $best;
    }

    private static function flesch(array $sentences): float
    {
        $w = 0;
        $syl = 0;
        foreach ($sentences as $s) {
            foreach (self::words($s) as $word) {
                $w++;
                $syl += self::syllables($word);
            }
        }

        return $w ? 206.835 - 1.015 * ($w / count($sentences)) - 84.6 * ($syl / $w) : 0;
    }

    private static function syllables(string $w): int
    {
        $w = preg_replace('/[^a-z]/', '', strtolower($w));
        if ($w === '') {
            return 1;
        }
        if (strlen($w) <= 3) {
            return 1;
        }
        $w = preg_replace('/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $w);
        $w = preg_replace('/^y/', '', $w);

        return max(1, (int) preg_match_all('/[aeiouy]{1,2}/', $w));
    }
}
