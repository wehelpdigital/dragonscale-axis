<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Growth\ContentRules;
use App\Modules\SeoManager\Services\Growth\Growth;
use App\Modules\SeoManager\Services\Growth\GrowthPlacer;
use App\Modules\SeoManager\Services\Growth\GrowthQuestions;
use App\Modules\SeoManager\Services\Growth\GrowthResearch;
use App\Modules\SeoManager\Services\Growth\Promote;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\SeoAi;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Content growth: the weekly keyword research in rounds (Ubersuggest's keyword ideas, Claude's seeds and
 * verdicts), what people ask, the article ideas, the articles (anee.io's own writer, or Claude with web
 * research and one revision after the checks), and where they go: anee.io's pages and TouristGuide.ph's blog
 * (published by DS AXIS, with Undo) or the desktop app (every other site, with the whole article).
 * Test time: Friday 18 Dec 2026, 10:00 in Manila (its week starts Monday 14 Dec).
 */
class GrowthTest extends SeoTestCase
{
    use FakesUbersuggest;

    /** system-prompt marker => answer (an array, or fn (array $body, int $nth): array). */
    private array $claude = [];
    /** [marker, body] of every Claude call. */
    private array $claudeCalls = [];
    /** anee.io's writer: [method, path, body]. */
    private array $anee = [];
    private array $aneeAnswers = [];
    /** anee.io's live pages: path => html. */
    private array $aneeHtml = [];
    /** anee.io's GET /mother-api/pitch: [status, body]; null = 404. */
    private ?array $pitch = null;
    private int $pitchAsked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Growth::forget();
        DesktopApp::forget();
        $this->connectUbersuggest();
        Http::fake([
            'api.anthropic.com/*' => fn (Request $r) => $this->claudeSays($r),
            'anee.io/*' => fn (Request $r) => $this->aneeSays($r),
        ]);
    }

    // ------------------------------------------------------------------ fakes

    private function claudeSays(Request $r)
    {
        $body = $r->data();
        foreach ($this->claude as $marker => $answer) {
            if (str_contains((string) $body['system'], $marker)) {
                $this->claudeCalls[] = [$marker, $body];
                $nth = count(array_filter($this->claudeCalls, fn ($c) => $c[0] === $marker));
                $a = $answer instanceof \Closure ? $answer($body, $nth) : $answer;

                return Http::response(isset($a['content']) ? $a : self::claudeAnswer($a));
            }
        }

        return Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'This test has no answer for that.']], 500);
    }

    private function aneeSays(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if (str_starts_with($path, '/mother-api/writer')) {
            $this->assertSame(['writer-token-for-tests'], $r->header('X-Anee-Token'));
            $this->anee[] = [$r->method(), $path, $r->data()];
            $a = array_shift($this->aneeAnswers) ?? [500, ['success' => false, 'message' => 'Nothing more in this test.']];

            return Http::response($a[1], $a[0]);
        }

        if ($path === '/mother-api/pitch') {
            $this->assertSame(['writer-token-for-tests'], $r->header('X-Anee-Token'));
            $this->pitchAsked++;

            return Http::response($this->pitch[1] ?? '', $this->pitch[0] ?? 404);
        }

        if ($r->method() === 'GET' && isset($this->aneeHtml[$path])) {
            return Http::response($this->aneeHtml[$path], 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        return Http::response('', $r->method() === 'HEAD' && in_array($path, ['/images/site/rice-field.jpg'], true) ? 200 : 404);
    }

    private function asks(string $marker): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->claudeCalls, fn ($c) => $c[0] === $marker)));
    }

    /** What Claude's web research gives back: its notes and the pages it read. */
    private static function researched(string $notes = 'Rates run from PHP 15,000 to PHP 80,000 (DTI survey, 2026).'): array
    {
        return [
            'id' => 'msg_research', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['query' => 'web developer rates philippines']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [
                    ['type' => 'web_search_result', 'url' => 'https://www.dti.gov.ph/rates', 'title' => 'DTI rates', 'encrypted_content' => 'x'],
                    ['type' => 'web_search_result', 'url' => 'https://psa.gov.ph/stats', 'title' => 'PSA', 'encrypted_content' => 'x'],
                ]],
                ['type' => 'text', 'text' => $notes],
            ],
        ];
    }

    private function settings(array $growth): SeoSetting
    {
        $s = SeoSetting::for($this->admin()->id);
        $s->forceFill(['growth' => $growth + SeoSetting::GROWTH])->save();

        return $s;
    }

    /** A full article as Claude writes it, for the focus keyword. */
    private static function article(string $focus, array $over = []): array
    {
        $kw = $focus;

        return $over + [
            'title' => ucfirst($kw) . ': Rates and How to Hire One',
            'metaTitle' => ucfirst($kw) . ': rates, tips and a guide',
            'metaDescription' => 'What a ' . $kw . ' charges in 2026, what to check before you hire one, and the questions to ask, with real rates and sources for small businesses.',
            'slug' => str_replace(' ', '-', $kw),
            'focusKeyword' => $kw,
            'synonyms' => ['web developer for hire'],
            'excerpt' => 'A ' . $kw . ' charges PHP 15,000 to PHP 80,000 for a small business website, based on the pages, the shop and the upkeep. '
                . 'So ask for three quotes, check past work, and agree on the steps in writing before you pay.',
            'takeaways' => ['Rates run from PHP 15,000 to PHP 80,000.', 'Ask for 3 quotes.', 'Put the steps in writing.'],
            'sections' => [
                ['heading' => 'How much does a ' . $kw . ' charge?', 'level' => 2,
                    'body' => "Most charge PHP 15,000 for 1 page and PHP 60,000 for a shop. See [our services](/services) and [an old page](/made-up).\n\n- A 1-page site: PHP 15,000\n- A shop: PHP 60,000"],
                ['heading' => 'What should you check before you hire?', 'level' => 2,
                    'body' => 'First, look at 3 sites they made. Then check the business name with the [DTI](https://www.dti.gov.ph/rates). Also ask who owns the domain after 12 months.'],
                ['heading' => 'Rates by project', 'level' => 3, 'body' => "| Project | Price |\n|---|---|\n| Landing page | PHP 15,000 |\n| Shop | PHP 60,000 |"],
            ],
            'howToName' => 'How to hire one',
            'stepsAfter' => 1,
            'steps' => [['name' => 'Write what you need', 'text' => 'List the pages, about 5 to 10.'], ['name' => 'Ask for 3 quotes', 'text' => 'Compare them side by side.']],
            'faq' => [
                ['q' => 'How long does a website take?', 'a' => 'About 2 to 6 weeks. A shop takes longer.'],
                ['q' => 'Do I pay all at once?', 'a' => 'No. Most ask 50 percent first and 50 percent at the end.'],
                ['q' => 'Who owns the website?', 'a' => 'You do, once it is paid. Put it in the contract.'],
            ],
            'images' => [
                ['after' => 0, 'src' => '', 'shows' => 'A developer at a laptop', 'alt' => 'A ' . $kw . ' at work on a laptop at home', 'title' => 'At work', 'caption' => 'Most work from home.'],
                ['after' => 1, 'src' => 'https://evil.example/x.jpg', 'shows' => '', 'alt' => 'A picture from somewhere else', 'title' => '', 'caption' => ''],
            ],
            'sources' => [['title' => 'DTI rates', 'url' => 'https://www.dti.gov.ph/rates'], ['title' => 'PSA', 'url' => 'https://psa.gov.ph/stats'], ['title' => 'Bad', 'url' => 'javascript:alert(1)']],
            'category' => 'Web design', 'tags' => ['web developer', 'Philippines', 'rates'],
            'forWhom' => 'Small business owners.', 'when' => 'Before you build a site.', 'where' => 'The Philippines.', 'why' => 'To pay a fair price.',
            'cta' => ['title' => 'Get a fixed price for your website', 'text' => 'You know the cost before any work starts.', 'label' => 'See the rates', 'path' => '/services'],
        ];
    }

    private function run_(SeoSite $site, string $step = 'write'): SeoGrowthRun
    {
        $run = Growth::start($site, 'now');
        $run->forceFill(['status' => SeoGrowthRun::RUNNING, 'step' => $step])->save();

        return $run;
    }

    private function content(SeoSite $site, SeoGrowthRun $run, array $over = []): SeoContent
    {
        return SeoContent::create($over + [
            'usersId' => $site->usersId, 'siteId' => $site->id, 'runId' => $run->id, 'status' => SeoContent::WRITING, 'format' => 'article', 'kind' => 'guide',
            'focusKeyword' => 'freelance web developer philippines', 'volume' => 400, 'keywords' => [['keyword' => 'web developer rates philippines', 'volume' => 200, 'sd' => 15]],
            'questions' => ['How much does a freelance web developer charge?'], 'angle' => 'For small business owners who want a fair price.', 'priority' => 8,
            'title' => 'Freelance Web Developer Philippines', 'delete_status' => 'active',
        ]);
    }

    private function tick(SeoGrowthRun $run, int $max = 20): SeoGrowthRun
    {
        for ($n = 0; $n < $max && in_array($run->status, [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING], true); $n++) {
            Growth::tick($run);
            $run->refresh();
        }

        return $run;
    }

    // ------------------------------------------------------------------ the whole week, for a site the desktop app changes

    public function test_a_week_researches_keywords_in_rounds_finds_questions_plans_writes_and_puts_the_article_in_the_plan(): void
    {
        $this->withClaude();
        $this->settings(['keywords' => 5, 'articles' => 1, 'answers' => 0, 'rounds' => 3, 'lookups' => 10, 'minVolume' => 50, 'maxSd' => 40]);   // answer pages: their own test
        $site = $this->site('johntugare', 'https://johntugare.com');
        SeoPage::create(['siteId' => $site->id, 'url' => 'https://johntugare.com/services', 'urlHash' => sha1('services'), 'httpStatus' => 200, 'title' => 'Services', 'checkedAt' => now()]);
        SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => 'hire web developer', 'source' => 'manual', 'delete_status' => 'active']);
        SeoRun::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => 'manual', 'status' => SeoRun::DONE, 'score' => 80, 'summary' => 'Fine.', 'steps' => [],
            'stats' => ['gsc' => ['topQueries' => [['query' => 'how to hire a web developer', 'clicks' => 3, 'impressions' => 90, 'position' => 9.1], ['query' => 'john tugare', 'clicks' => 9, 'impressions' => 20, 'position' => 1]]]]]);

        $row = fn (string $k, int $v, int $sd) => ['keyword' => $k, 'volume' => $v, 'sd' => $sd, 'pd' => 10, 'cpc' => 0.5, 'competition' => 0.2, 'search_intent' => 'commercial'];
        $this->ubAnswers['match_keywords'] = function (array $args) use ($row) {
            return match ($args['keywords'][0]) {
                'freelance web developer' => ['searched_keywords' => [$row('freelance web developer', 900, 30)], 'suggestions' => [
                    $row('freelance web developer philippines', 400, 20), $row('hire web developer', 300, 35), $row('web developer rates philippines', 200, 15),
                    $row('web developer salary', 5000, 70), $row('web developer jobs near me', 20, 10), $row('spider man web', 99999, 10),
                ]],
                // nothing measured in the Philippines: the worldwide numbers
                'website cost philippines' => isset($args['locId']) ? ['searched_keywords' => [], 'suggestions' => []] : ['searched_keywords' => [], 'suggestions' => [
                    $row('website cost philippines', 700, 25), $row('how much is a website in the philippines', 150, 18), $row('website maintenance cost', 120, 30),
                ]],
            };
        };
        $this->ubAnswers['google_suggestions'] = ['keywords' => ['freelance web developer' => [
            'questions' => ['how much does a freelance web developer charge', 'what does a web developer do'],
            'comparisons' => ['freelance web developer vs agency'], 'suggestions' => ['freelance web developer near me'], 'prepositions' => [],
        ]], 'failedKeywords' => [], 'emptyKeywords' => []];
        $this->claude = [
            'You do keyword research' => fn ($b, $n) => ['seeds' => $n === 1 ? ['Freelance  Web Developer'] : ['freelance web developer', 'website cost philippines'], 'enough' => false, 'note' => 'Prices next.'],
            'You check keyword ideas' => function ($b) {
                $text = $b['messages'][0]['content'];
                $list = json_decode(substr($text, strrpos($text, "\n") + 1), true);

                return ['keywords' => array_map(fn ($k) => ['keyword' => $k[0], 'fit' => str_contains($k[0], 'spider') ? 'no' : 'yes', 'why' => str_contains($k[0], 'spider') ? 'A film.' : 'Fits.'], $list)];
            },
            'answer what people ask' => ['keep' => [['n' => 0, 'keyword' => 'freelance web developer'], ['n' => 2, 'keyword' => ''], ['n' => 3, 'keyword' => '']],
                'prompts' => [['text' => 'I run a small resort in Siargao, who can build my booking website?', 'kind' => 'prompt', 'keyword' => 'freelance web developer']]],
            'You plan new articles' => function ($b) {
                $in = json_decode($b['messages'][0]['content'], true);
                $qs = array_column($in['questions'], 0);

                return ['ideas' => [
                    ['focusKeyword' => 'Freelance web developer philippines', 'keywords' => ['hire web developer', 'web developer rates philippines', 'freelance web developer', 'made up'], 'questionIds' => $qs,
                        'title' => 'Freelance Web Developer Philippines: Rates and How to Hire One', 'angle' => 'For owners who want a fair price.', 'kind' => 'guide', 'priority' => 9],
                    ['focusKeyword' => 'web developer salary', 'keywords' => [], 'questionIds' => [], 'title' => 'Salary', 'angle' => '', 'kind' => 'answer', 'priority' => 10],
                    ['focusKeyword' => 'website cost philippines', 'keywords' => ['web developer rates philippines', 'how much is a website in the philippines'], 'questionIds' => [],
                        'title' => 'Website Cost in the Philippines', 'angle' => 'Prices.', 'kind' => 'answer', 'priority' => 6],
                    ['focusKeyword' => 'website cost philippines', 'keywords' => [], 'questionIds' => [], 'title' => 'Again', 'angle' => '', 'kind' => 'list', 'priority' => 5],
                ]];
            },
            'You research one article' => self::researched(),
            // the first draft fails the checks: it is sent back once with what they found
            'You write one article' => fn ($b, $n) => $n === 1
                ? ['title' => 'Short', 'metaTitle' => 'x', 'metaDescription' => 'y', 'slug' => 'x', 'focusKeyword' => 'freelance web developer philippines', 'excerpt' => 'Short.',
                    'sections' => [['heading' => 'One', 'level' => 2, 'body' => 'Too little.']], 'faq' => [], 'images' => [], 'sources' => []]
                : self::article('freelance web developer philippines'),
        ];

        $run = $this->tick(Growth::start($site));

        // the research: two rounds, the second from the worldwide numbers, until there were enough good keywords
        $this->assertSame([SeoGrowthRun::DONE, 'done', 2, 4], [$run->status, $run->step, $run->rounds, $run->lookups], (string) $run->error);
        $asked = $this->asked('match_keywords');
        $this->assertSame(['freelance web developer', 'website cost philippines', 'website cost philippines'], array_map(fn ($a) => $a['keywords'][0], $asked));
        $this->assertSame([2608, 2608, null], array_map(fn ($a) => $a['locId'] ?? null, $asked), 'the Philippines first, then the world');
        $k = SeoGrowthKeyword::where('siteId', $site->id)->get()->keyBy('keyword');
        $this->assertCount(10, $k);
        $this->assertSame([SeoGrowthKeyword::WEAK, 'Tracked already.'], [$k['hire web developer']->status, $k['hire web developer']->why]);
        $this->assertSame([SeoGrowthKeyword::WEAK, 'Too hard (difficulty 70).'], [$k['web developer salary']->status, $k['web developer salary']->why]);
        $this->assertSame([SeoGrowthKeyword::WEAK, 'Too few searches (20).'], [$k['web developer jobs near me']->status, $k['web developer jobs near me']->why]);
        $this->assertSame([SeoGrowthKeyword::OFF, 'A film.'], [$k['spider man web']->status, $k['spider man web']->why]);
        $this->assertSame(['world', 315.0], [$k['website cost philippines']->place, (float) $k['website cost philippines']->score]);
        $this->assertSame(SeoGrowthKeyword::GOOD, $k['website maintenance cost']->status, 'not used by an idea: kept for the next weeks');
        $this->assertStringContainsString('enough for this week', $run->log['researchEnd']);
        $seeds = $this->asks('You do keyword research');
        $this->assertStringContainsString('freelance web developer', json_encode(json_decode(substr($seeds[1]['messages'][0]['content'], strpos($seeds[1]['messages'][0]['content'], "\n") + 1), true)['seedsTried']));

        // what people ask: Google's questions and comparisons, Search Console's questions, what people ask AI assistants
        $q = SeoGrowthQuestion::where('siteId', $site->id)->orderBy('id')->get();
        $this->assertSame(['how much does a freelance web developer charge', 'freelance web developer vs agency', 'how to hire a web developer', 'I run a small resort in Siargao, who can build my booking website?'], $q->pluck('text')->all());
        $this->assertSame(['google', 'google', 'search_console', 'ai'], $q->pluck('source')->all());
        $this->assertSame(['question', 'comparison', 'question', 'prompt'], $q->pluck('kind')->all());
        $this->assertSame(['ph'], array_column($this->asked('google_suggestions'), 'country'));

        // the ideas: only researched keywords, never one twice, as many as the week writes (the best that pass): none waits
        $this->assertSame(3, json_decode($this->asks('You plan new articles')[0]['messages'][0]['content'], true)['ideasWanted'], 'a few more than the week writes');
        $ideas = SeoContent::where('siteId', $site->id)->orderBy('id')->get();
        $this->assertSame(['freelance web developer philippines'], $ideas->pluck('focusKeyword')->all());
        $this->assertSame(['web developer rates philippines', 'freelance web developer'], array_column($ideas[0]->keywords, 'keyword'));
        $this->assertSame([SeoContent::WRITTEN], $ideas->pluck('status')->all());
        $this->assertSame(SeoGrowthKeyword::GOOD, $k['website cost philippines']->fresh()->status, 'the idea not taken: its keyword waits for the next weeks');
        $this->assertStringContainsString('1 new article idea; 1 to write this week, in the action plan.', $run->steps['plan']['note']);
        $this->assertCount(4, $ideas[0]->questions);
        $this->assertSame(4, SeoGrowthQuestion::where('contentId', $ideas[0]->id)->count());
        $this->assertSame(SeoGrowthKeyword::USED, $k['freelance web developer philippines']->fresh()->status);

        // the article: researched on the web first, written, sent back once, then kept
        $writes = $this->asks('You write one article');
        $this->assertCount(2, $writes);
        $this->assertStringContainsString('PHP 15,000 to PHP 80,000 (DTI survey', $writes[0]['messages'][0]['content']);
        $this->assertStringContainsString('The checks found this', $writes[1]['messages'][0]['content']);
        $this->assertSame('web_search_20260318', $this->asks('You research one article')[0]['tools'][0]['type']);
        $c = $ideas[0];
        $this->assertSame([true, 2], [$c->job['revised'], count($c->job['found'])]);
        $html = $c->page['html'];
        $this->assertStringContainsString('<a href="/services">our services</a>', $html);
        $this->assertStringContainsString('an old page', $html);
        $this->assertStringNotContainsString('/made-up', $html, 'a link to a page the site does not have loses its link');
        $this->assertStringNotContainsString('evil.example', json_encode($c->page));
        $this->assertStringNotContainsString('javascript:', json_encode($c->page));
        $this->assertStringContainsString('<h2 id="faq">Frequently asked questions</h2>', $html);
        // it leads the reader to what the business offers: the planner and the writer are told, the call to action goes to the business page
        $this->assertStringContainsString('relates its topic to what', json_decode($this->asks('You plan new articles')[0]['messages'][0]['content'], true)['leadsTo']['rule']);
        $this->assertStringContainsString('--- What the article leads to', $writes[0]['system']);
        $this->assertStringContainsString('<div class="cta"><p><strong>Get a fixed price for your website</strong></p>', $html);
        $this->assertStringContainsString('<a class="cta-button" href="/services">See the rates</a>', $html);
        $this->assertLessThan(strpos($html, '<h2 id="faq">'), strpos($html, 'class="cta"'));
        $this->assertSame('pass', collect($c->checks)->firstWhere('key', 'leads')['state']);
        $this->assertSame(['BlogPosting', 'FAQPage', 'HowTo', 'BreadcrumbList'], array_column($c->page['jsonld'], '@type'));
        $this->assertStringContainsString('<meta property="og:title"', $c->page['head']);
        $this->assertSame(['/blog/freelance-web-developer-philippines', 'https://johntugare.com/blog/freelance-web-developer-philippines'], [$c->page['path'], $c->page['url']]);
        $this->assertSame(ContentRules::score($c->checks), $c->score);
        $this->assertSame(['https://www.dti.gov.ph/rates', 'https://psa.gov.ph/stats'], array_column($c->sources, 'url'));

        // the action plan: a batch of its own, a "New article" thing, the keyword tracked
        $b = SeoPlanBatch::find($run->batchId);
        $this->assertSame([Growth::WHO, 'Content growth: johntugare.com, week of 14 Dec 2026'], [$b->madeBy, $b->label]);
        $i = SeoPlanItem::where('batchId', $b->id)->sole();
        $this->assertSame(['New article: Freelance web developer philippines: Rates and How to Hire One', 'new', 'growth', 'new_page', 'freelance web developer philippines', 'high'],
            [$i->title, $i->taskGroup, $i->writtenBy, $i->checkRule['type'], $i->keyword, $i->impact]);
        $this->assertStringContainsString('Everything is ready in "article"', $i->what);
        $this->assertSame([$i->id, $b->id], [$c->fresh()->itemId, $c->fresh()->batchId]);
        $this->assertSame(['growth', 20], [SeoKeyword::where('keyword', 'freelance web developer philippines')->value('source'), (int) SeoKeyword::where('keyword', 'freelance web developer philippines')->value('difficulty')]);
        $this->assertSame(['done', 'done', 'done', 'done', 'done', 'done'], array_column($run->steps, 'state'));
        $this->assertSame('No new questions to answer.', $run->steps['answers']['note'], 'the article took every question');

        // the plan page shows it as a growth batch, with the article to read
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=johntugare')->assertOk()->json('data');
        $this->assertSame([true, false], [$d['batches'][0]['growth'], $d['batches'][0]['own']]);
        $this->assertSame(['id' => $c->id, 'status' => SeoContent::WRITTEN, 'format' => 'article'], array_intersect_key($d['items'][0]['growth'], array_flip(['id', 'status', 'format'])));

        // the desktop app gets the whole article with the thing, and marks it on the website when it is done
        $this->assertSame([], Growth::held(SeoPlanItem::where('id', $i->id)->get()));
        $pack = Growth::package($i);
        $this->assertSame([$html, '/blog/freelance-web-developer-philippines', 'A developer at a laptop'], [$pack['html'], $pack['path'], $pack['pictures'][0]['shows']]);
        $b->update(['readyToFix' => true, 'readyAt' => now()]);
        $code = $this->actingAs($this->admin())->postJson('/seo-app-key')->json('data.code');
        $token = json_decode(base64_decode(strtr(substr($code, 8), '-_', '+/')), true)['k'];
        $job = $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-App-Version' => '1.1.0', 'X-App-Machine' => 'OFFICE-PC'])->postJson('/api/seo-app/v1/start')
            ->assertOk()->json('data.sites.0.code.0');
        $this->assertSame([$i->id, $html], [$job['itemId'], $job['article']['html']]);
        $i->update(['resultUrl' => 'https://johntugare.com/blog/freelance-web-developer-philippines']);
        Growth::placed($i->fresh());
        $this->assertSame([SeoContent::PLACED, 'https://johntugare.com/blog/freelance-web-developer-philippines'], [$c->fresh()->status, $c->fresh()->target]);
    }

    public function test_the_research_stops_on_its_rounds_and_searches_and_says_when_ubersuggest_or_claude_is_missing(): void
    {
        $this->settings(['keywords' => 50, 'rounds' => 2, 'lookups' => 3]);
        $site = $this->site('johntugare', 'https://johntugare.com');

        // no Claude key: the run stops at once and says where to put it
        $run = $this->tick(Growth::start($site));
        $this->assertSame(SeoGrowthRun::FAILED, $run->status);
        $this->assertStringContainsString('Settings', $run->error);
        $this->assertSame('failed', $run->steps['research']['state']);

        // Ubersuggest signed out: the same
        $this->withClaude();
        SeoSetting::for($this->admin()->id)->forceFill(['ubConnectedAt' => null])->save();
        $s = SeoSetting::for($this->admin()->id);
        $s->setUb(null);
        $s->save();
        $run = $this->tick(Growth::start($site));
        $this->assertSame(SeoGrowthRun::FAILED, $run->status);
        $this->assertStringContainsString('Connect Ubersuggest', $run->error);

        // the searches of the week run out before there are enough keywords
        $this->connectUbersuggest();
        $this->ubAnswers['match_keywords'] = fn (array $a) => ['searched_keywords' => [], 'suggestions' => [['keyword' => $a['keywords'][0] . ' tips', 'volume' => 500, 'sd' => 10]]];
        $this->claude = [
            'You do keyword research' => fn ($b, $n) => ['seeds' => ['seo ' . $n . 'a', 'seo ' . $n . 'b', 'seo ' . $n . 'c', 'seo ' . $n . 'd'], 'enough' => false, 'note' => ''],
            'You check keyword ideas' => ['keywords' => []],   // no verdict: "maybe", so weak
        ];
        $run = Growth::start($site);
        Growth::tick($run);
        $run->refresh();
        $this->assertSame(['questions', 1, 3], [$run->step, $run->rounds, $run->lookups], 'three searches allowed: the fourth seed waits');
        $this->assertStringContainsString('Ubersuggest searches of the week are used', $run->log['researchEnd']);
        $this->assertSame(3, SeoGrowthKeyword::where('runId', $run->id)->where('status', SeoGrowthKeyword::WEAK)->count());

        // Ubersuggest is busy: the round is tried again a minute later, nothing is lost
        $run2 = Growth::start($this->site('johntugare', 'https://blog.johntugare.com'));
        $this->ubAnswers['match_keywords'] = 'Error: The report is still preparing. Try again in a few minutes.';
        Growth::tick($run2);
        $run2->refresh();
        $this->assertSame(['research', SeoGrowthRun::RUNNING], [$run2->step, $run2->status]);
        $this->assertSame(0, (int) $run2->rounds);
    }

    public function test_googles_suggestions_are_read_as_questions_and_comparisons(): void
    {
        $out = GrowthQuestions::suggestions(['keywords' => ['Rice Farming' => [
            'questions' => ['how to start rice farming', ' '],
            'comparisons' => ['rice farming vs corn farming'],
            'prepositions' => ['rice farming for beginners', 'rice farming or fishing'],
            'suggestions' => ['rice farming tips', 'magkano ang puhunan sa palay'],
        ]]]);
        $this->assertSame([
            ['how to start rice farming', 'question', 'rice farming'],
            ['rice farming vs corn farming', 'comparison', 'rice farming'],
            ['rice farming or fishing', 'comparison', 'rice farming'],
            ['magkano ang puhunan sa palay', 'question', 'rice farming'],
        ], $out);
        $this->assertSame(0.0, GrowthResearch::score(1000, 100));
        $this->assertSame(500.0, GrowthResearch::score(1000, null), 'no difficulty: counted as 50');
    }

    public function test_the_checks_follow_yoast_and_what_ai_answers_quote(): void
    {
        $good = ContentRules::check(ContentRules::fromArticle(self::article('rice farming tips', [
            'sections' => array_map(fn ($n) => ['heading' => $n % 2 ? 'What are the best rice farming tips?' : 'How do you plant on time?', 'level' => 2,
                'body' => 'First, plant 25 days after the rains start, because the soil holds water then. Also use 40 kg of seed per hectare. So the rice farming tips here save money. '
                    . 'Then check the field every 7 days. Finally, harvest at 85 percent ripe grain. See [our guide](/crops/palay) and [PhilRice](https://www.philrice.gov.ph/).'], range(1, 9)),
        ]) + ['schemaTypes' => ['BlogPosting', 'FAQPage']]));
        $state = array_column($good, 'state', 'key');
        foreach (['keyphrase', 'title_keyphrase', 'desc_keyphrase', 'slug', 'intro', 'single_h1', 'internal_links', 'competing_links', 'schema', 'faq', 'question_headings', 'faq_schema', 'sources', 'answer_first'] as $key) {
            $this->assertSame('pass', $state[$key], $key . ': ' . collect($good)->firstWhere('key', $key)['note']);
        }

        $bad = ContentRules::check(ContentRules::fromArticle([
            'title' => 'Tips', 'metaTitle' => 'All about farming in the Philippines and why you should read this very long title', 'metaDescription' => 'Short.',
            'slug' => 'tips', 'focusKeyword' => 'rice farming tips for small farms in luzon visayas mindanao this rainy year', 'excerpt' => 'Hello.',
            'sections' => [['heading' => 'Intro', 'level' => 2, 'body' => 'See [rice farming tips for small farms in luzon visayas mindanao this rainy year](/x).']],
            'images' => [['alt' => 'image of rice', 'src' => '/a.jpg'], ['alt' => '', 'src' => '/b.jpg']], 'faq' => [], 'sources' => [],
        ]));
        $state = array_column($bad, 'state', 'key');
        foreach (['keyphrase', 'title_keyphrase', 'title_length', 'desc_length', 'desc_keyphrase', 'intro', 'length', 'competing_links', 'alt_text', 'faq', 'faq_schema', 'schema', 'sources'] as $key) {
            $this->assertSame('fail', $state[$key], $key);
        }
        $this->assertLessThan(ContentRules::score($good), ContentRules::score($bad));
        $this->assertStringContainsString('Keyphrase length:', implode("\n", ContentRules::problems($bad, false)));
        $this->assertStringContainsString('Flesch reading ease 60 or more', ContentRules::rules());
    }

    // ------------------------------------------------------------------ anee.io

    private function aneeSite(): SeoSite
    {
        config(['anisystem.url' => 'https://anee.io', 'services.anisystem_media.token' => 'writer-token-for-tests']);
        DB::table('as_site_pages')->insert([
            'section' => 'crops', 'slug' => 'palay', 'title' => 'Palay', 'metaTitle' => 'Palay', 'metaDescription' => 'Palay.', 'focusKeyword' => 'palay', 'excerpt' => 'Palay.',
            'heroImage' => json_encode(['src' => '/images/site/rice-field.jpg', 'alt' => 'A rice farming field in Nueva Ecija', 'credit' => 'anee.io']),
            'blocks' => json_encode([['type' => 'text', 'text' => 'Palay.']]), 'status' => 'published', 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('as_site_pages')->insert([
            'section' => 'features', 'slug' => 'npk-plus-calculator', 'title' => 'NPK Plus Calculator', 'focusKeyword' => 'npk calculator', 'excerpt' => 'Counts every bag.',
            'blocks' => json_encode([['type' => 'text', 'text' => 'Counts every bag.']]), 'status' => 'published', 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->site('anee', 'https://anee.io');
    }

    private static function aneePage(): array
    {
        return [
            'title' => 'Rice Farming Tips for Small Farms', 'slug' => 'rice-farming-tips', 'metaTitle' => 'Rice farming tips: a guide for small farms in the Philippines',
            'metaDescription' => 'Rice farming tips for small farms: when to plant, how much seed, and how to harvest on time, from PhilRice data and farmers in Nueva Ecija this year.',
            'focusKeyword' => 'rice farming tips', 'mainKeywords' => ['rice farming tips', 'palay tips (high)'], 'excerpt' => 'These rice farming tips help a small farm plant on time. See [palay](/crops/palay).',
            'category' => 'Rice', 'lang' => 'en',
            'blocks' => [
                ['type' => 'text', 'text' => 'Plant 25 days after the rains. Read [palay](/crops/palay) and [a page that is gone](/blog/gone).'],
                ['type' => 'heading', 'level' => 2, 'text' => 'When should you plant?'],
                ['type' => 'list', 'ordered' => false, 'items' => ['40 kg of seed per hectare', 'Water 5 cm deep']],
                ['type' => 'image', 'src' => '/images/new-picture.jpg', 'alt' => 'New', 'caption' => ''],
                ['type' => 'text', 'text' => 'How much fertilizer each lot needs depends on its soil and your target yield: the [NPK Plus Calculator](/features/npk-plus-calculator) works it out.'],
                ['type' => 'cta', 'title' => 'Count your fertilizer with the NPK Plus Calculator', 'text' => 'A guess costs sacks you did not need.', 'label' => 'Start now', 'url' => '/signup'],
                ['type' => 'faq', 'items' => [['q' => 'When do I plant?', 'a' => 'After the rains.']]],
                ['type' => 'sources', 'items' => [['label' => 'PhilRice', 'url' => 'https://www.philrice.gov.ph/']]],
            ],
        ];
    }

    public function test_anee_articles_come_from_anees_own_writer_and_go_live_with_publish_and_undo(): void
    {
        $this->withClaude();
        $site = $this->aneeSite();
        $run = $this->run_($site);
        $c = $this->content($site, $run, ['format' => 'anee', 'focusKeyword' => 'rice farming tips', 'title' => 'Rice farming tips', 'keywords' => [['keyword' => 'palay tips', 'volume' => 90, 'sd' => 9]]]);
        $this->aneeAnswers = [
            [200, ['success' => true, 'data' => ['id' => 41, 'status' => 'pending']]],
            [200, ['success' => true, 'data' => ['id' => 41, 'status' => 'pending']]],
            [200, ['success' => true, 'data' => ['id' => 41, 'status' => 'ready', 'page' => self::aneePage()]]],
        ];
        $ai = new SeoAi(SeoSetting::for($site->usersId));

        Growth::write($c, $site, $ai);
        $this->assertSame(['POST', '/mother-api/writer'], [$this->anee[0][0], $this->anee[0][1]]);
        $sent = $this->anee[0][2];
        $this->assertSame(['blog', 'rice farming tips', ['rice farming tips', 'palay tips'], true], [$sent['section'], $sent['focusKeyword'], $sent['keywords'], $sent['research']]);
        $this->assertStringContainsString('How much does a freelance web developer charge?', $sent['notes']);
        $this->assertSame(41, $c->fresh()->job['id']);
        Growth::write($c->fresh(), $site, $ai);
        $this->assertSame([SeoContent::WRITING, 1], [$c->fresh()->status, $c->fresh()->job['polls']]);
        Growth::write($c->fresh(), $site, $ai);
        $c->refresh();
        $this->assertSame(SeoContent::WRITTEN, $c->status, (string) $c->error);
        $page = $c->page['anee'];
        $this->assertSame(['/images/site/rice-field.jpg', 'rice-farming-tips', ['rice farming tips', 'palay tips']], [$page['heroImage']['src'], $page['slug'], $page['keywords']]);
        $this->assertSame(['text', 'heading', 'list', 'text', 'cta', 'faq', 'sources'], array_column($page['blocks'], 'type'), 'a picture anee.io does not have is left out');
        $this->assertSame('Plant 25 days after the rains. Read [palay](/crops/palay) and a page that is gone.', $page['blocks'][0]['text']);
        $this->assertStringContainsString('[NPK Plus Calculator](/features/npk-plus-calculator)', $page['blocks'][3]['text'], 'the tool\'s page may always be linked');
        $this->assertSame('pass', collect($c->checks)->firstWhere('key', 'leads')['state']);
        $this->assertSame(['POST', 'GET', 'GET'], array_column($this->anee, 0), 'it leads to anee.io: not sent back');
        $this->assertStringContainsString('anee.io is the answer: no ready amounts', $sent['notes']);
        $this->assertSame([['title' => 'PhilRice', 'url' => 'https://www.philrice.gov.ph/']], $c->sources);
        $this->assertSame([], $this->claudeCalls, 'anee.io wrote it: no Claude');

        // in the plan, held from the desktop app; Publish puts it on anee.io
        $this->assertSame(1, GrowthPlacer::place($run, $site));
        $i = SeoPlanItem::find($c->fresh()->itemId);
        $this->assertSame([$i->id], Growth::held(SeoPlanItem::where('id', $i->id)->get()));
        $this->assertNull(Growth::package($i));
        $this->assertStringContainsString('Publish in SEO Manager > Content growth', $i->what);
        $res = $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $c->id])->assertOk();
        $this->assertSame('Published on anee.io: https://anee.io/blog/rice-farming-tips', $res->json('message'));
        $row = DB::table('as_site_pages')->where('slug', 'rice-farming-tips')->first();
        $this->assertSame(['blog', 'published', 'rice farming tips'], [$row->section, $row->status, $row->focusKeyword]);
        $c->refresh();
        $change = SeoPageChange::find($c->changeId);
        $this->assertSame([SeoContent::PUBLISHED, 'anee', true, [$i->id]], [$c->status, $change->store, (bool) $change->isNew, $change->itemIds]);
        $this->assertSame([SeoPlanItem::DONE, 'https://anee.io/blog/rice-farming-tips'], [$i->fresh()->status, $i->fresh()->resultUrl]);
        $this->assertNotNull($site->fresh()->sitemapDueAt);
        $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $c->id])->assertStatus(422)->assertJsonPath('message', 'It is on the website already.');

        // Undo: a draft again, and not published again by itself
        $this->actingAs($this->admin())->postJson('/seo-growth-undo', ['id' => $c->id])->assertOk()->assertJsonPath('data.content.status', SeoContent::UNDONE);
        $this->assertSame('draft', DB::table('as_site_pages')->where('slug', 'rice-farming-tips')->value('status'));
        SeoPlanBatch::find($i->batchId)->update(['readyToFix' => true]);
        $this->assertSame(0, GrowthPlacer::publishReady());
    }

    /** A written anee.io page with what anee.io refused on the live database (2026-12-24): its own fields, others' pictures, a dead link. */
    private static function refusedPage(string $focus, string $slug): array
    {
        return [
            'section' => 'blog', 'slug' => $slug, 'lang' => 'en', 'category' => 'Rice', 'title' => 'Growing Rice in Pots', 'metaTitle' => 'Growing rice in pots at home',
            'metaDescription' => 'How to grow rice in pots at home: the soil, the water and the days, and what decides how much it gives you.', 'focusKeyword' => $focus,
            'keywords' => [$focus], 'excerpt' => 'Rice grows in a pot when the soil stays wet. See [palay](/crops/palay).',
            'heroImage' => ['src' => 'https://media.example-news.ph/photos/2026/12/08/3.jpg', 'alt' => 'A rice field', 'credit' => 'News'],
            'blocks' => [
                ['type' => 'text', 'text' => 'Keep 5 cm of water. Read [palay](/crops/palay) and [an old page](/blog/gone).'],
                ['type' => 'image', 'src' => 'https://media.example-news.ph/photos/2026/12/19/9.jpg', 'alt' => 'Rice', 'caption' => ''],
                ['type' => 'callout', 'tone' => 'tip', 'title' => 'Tip', 'heading' => 'A tip', 'text' => 'Use clay soil.'],
                ['type' => 'cta', 'title' => 'Count your fertilizer with the NPK Plus Calculator', 'text' => 'A guess costs sacks.', 'label' => 'Start now', 'url' => '/signup', 'path' => '/features/npk-plus-calculator'],
                ['type' => 'faq', 'items' => [['id' => 'q1', 'q' => 'How deep is the pot?', 'a' => 'About 30 cm.', 'question' => 'How deep is the pot?']]],
            ],
        ];
    }

    public function test_what_anee_and_touristguide_refused_is_put_right_before_publishing_a_second_page_on_one_search_is_left_out_and_a_refused_one_is_written_again(): void
    {
        // 2026-12-24, the user: "for the new pages to write if i click on publish i get an error, and that should be automatically be marked as done
        // and written if the fix runs": every written article on the live database had been refused, and was never tried again
        $site = $this->aneeSite();
        $run = $this->run_($site);
        $page = self::refusedPage('growing rice in pots', 'growing-rice-in-pots');
        $c = $this->content($site, $run, ['format' => 'anee', 'status' => SeoContent::WRITTEN, 'focusKeyword' => 'growing rice in pots', 'title' => $page['title'], 'page' => ['anee' => $page]]);
        // the same search as a page anee.io has (its focusKeyword), written before that page's search was known to the ideas
        $twin = $this->content($site, $run, ['format' => 'anee', 'status' => SeoContent::WRITTEN, 'focusKeyword' => 'palay', 'title' => 'Palay',
            'page' => ['anee' => ['focusKeyword' => 'palay', 'slug' => 'palay-guide'] + self::refusedPage('palay', 'palay-guide')]]);
        GrowthPlacer::place($run, $site);
        $i = SeoPlanItem::find($c->fresh()->itemId);
        $j = SeoPlanItem::find($twin->fresh()->itemId);

        // 1. Publish: what anee.io would refuse is put right first (its blocks' own fields only, no picture it does not have, a dead link as words)
        $res = $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $c->id])->assertOk();
        $this->assertStringContainsString('Published on anee.io (DS AXIS first put right: pictures anee.io does not have left out; blocks kept to what anee.io takes; links to pages that are not there left as words)', $res->json('message'));
        $row = DB::table('as_site_pages')->where('slug', 'growing-rice-in-pots')->first();
        $blocks = json_decode($row->blocks, true);
        $this->assertSame(['text', 'callout', 'cta', 'faq'], array_column($blocks, 'type'));
        $this->assertSame('Keep 5 cm of water. Read [palay](/crops/palay) and an old page.', $blocks[0]['text']);
        $this->assertSame([['q' => 'How deep is the pot?', 'a' => 'About 30 cm.']], $blocks[3]['items']);
        $this->assertArrayNotHasKey('path', $blocks[2]);
        $this->assertNull(json_decode((string) $row->heroImage, true));
        $this->assertSame([SeoContent::PUBLISHED, SeoPlanItem::DONE, 'https://anee.io/blog/growing-rice-in-pots'], [$c->fresh()->status, $i->fresh()->status, $i->fresh()->resultUrl]);
        $this->assertSame(['text', 'callout', 'cta', 'faq'], array_column($c->fresh()->page['anee']['blocks'], 'type'), 'what went up is what the article shows');

        // 2. a second page on one search is not put up: its thing is skipped with where anee.io's page is, its keyword not suggested again
        $res = $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $twin->id])->assertOk();
        $this->assertSame('Not put up: anee.io has a page for "palay" already (https://anee.io/crops/palay). A second page would compete with it on Google, so DS AXIS did not put this one up.', $res->json('message'));
        $this->assertSame([SeoContent::SKIPPED, SeoPlanItem::SKIPPED], [$twin->fresh()->status, $j->fresh()->status]);
        $this->assertStringContainsString('https://anee.io/crops/palay', (string) $j->fresh()->note);
        $this->assertNull(DB::table('as_site_pages')->where('slug', 'palay-guide')->first());

        // 3. one the website still refuses, in a batch "Ready to be fixed": written again by itself with what it said, twice at most
        $badPage = ['anee' => ['blocks' => [], 'focusKeyword' => 'rice seedlings', 'slug' => 'rice-seedlings'] + self::refusedPage('rice seedlings', 'rice-seedlings')];
        $bad = $this->content($site, $run, ['format' => 'anee', 'status' => SeoContent::WRITTEN, 'focusKeyword' => 'rice seedlings', 'title' => 'Rice seedlings', 'page' => $badPage]);
        GrowthPlacer::place($run, $site);
        SeoPlanBatch::find($bad->fresh()->batchId)->update(['readyToFix' => true]);
        for ($n = 1; $n <= 3; $n++) {
            $this->assertSame(0, GrowthPlacer::publishReady());
            $bad->refresh();
            if ($n <= 2) {
                $this->assertSame([SeoContent::WRITING, null], [$bad->status, $bad->error], 'try ' . $n);
                $this->assertStringContainsString('It could not be published as it was: blog/rice-seedlings.json: There are no blocks.', (string) $bad->angle);
                $this->assertNull($bad->page, 'written again from the start');
                $bad->update(['status' => SeoContent::WRITTEN, 'page' => $badPage]);   // (written again the same way)
            }
        }
        $this->assertSame(SeoContent::WRITTEN, $bad->status, 'after two it waits for you');
        $this->assertStringContainsString('There are no blocks.', (string) $bad->error);

        // 4. the migration clears what kept the written ones from being tried again
        $bad->update(['error' => 'blog/x.json did not read back as it was written. Nothing was added.']);
        (require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_24_100000_seo_manager_publish_again.php'))->up();
        $this->assertNull($bad->fresh()->error);

        // TouristGuide.ph: its post's JSON column read back the way MySQL keeps it ("did not read back" before) is the same post
        $v = new \ReflectionMethod(\App\Modules\SeoManager\Services\Desktop\Content\TgBlogPosts::class, 'version');
        $this->assertSame($v->invoke(null, ['title' => 'A', 'wwww_json' => '{"why":"To pay a fair price.","when":"Before you build a site.","list":[1,2]}']),
            $v->invoke(null, ['title' => 'A', 'wwww_json' => '{"why": "To pay a fair price.", "list": [1, 2], "when": "Before you build a site."}']));
        $this->assertNotSame($v->invoke(null, ['wwww_json' => '{"why":"A"}']), $v->invoke(null, ['wwww_json' => '{"why":"B"}']));
    }

    public function test_when_anees_writer_fails_twice_claude_writes_it_in_anees_blocks_and_a_ready_batch_publishes_it(): void
    {
        $this->withClaude();
        $site = $this->aneeSite();
        $run = $this->run_($site);
        $c = $this->content($site, $run, ['format' => 'anee', 'focusKeyword' => 'rice farming tips', 'title' => 'Rice farming tips']);
        // a draft has the address already: the article takes the next one
        DB::table('as_site_pages')->insert(['section' => 'blog', 'slug' => 'rice-farming-tips', 'title' => 'Old', 'status' => 'draft', 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->aneeAnswers = [[500, ['success' => false, 'message' => 'The writer is down.']], [503, []]];
        $this->claude = [
            'You research one article' => self::researched('PhilRice: 40 kg of seed per hectare.'),
            'You write one article' => self::article('rice farming tips', [
                'sections' => [
                    ['heading' => 'When should you plant rice?', 'level' => 2, 'body' => "Plant 25 days after the rains. See [palay](/crops/palay).\n\n1. Soak the seed\n2. Sow it"],
                    ['heading' => 'Rice farming tips on seed', 'level' => 2, 'body' => "| Seed | kg |\n|---|---|\n| Inbred | 40 |"],
                ],
                'images' => [['after' => 0, 'src' => '/images/site/rice-field.jpg', 'shows' => 'A field', 'alt' => 'A rice farming field at planting time', 'title' => 'Field', 'caption' => 'Planting time.']],
            ]),
        ];
        $ai = new SeoAi(SeoSetting::for($site->usersId));

        Growth::write($c, $site, $ai);
        $this->assertSame([1, SeoContent::WRITING], [$c->fresh()->job['fails'], $c->fresh()->status]);
        Growth::write($c->fresh(), $site, $ai);
        $this->assertSame('claude', $c->fresh()->job['writer']);
        Growth::write($c->fresh(), $site, $ai);   // the research
        for ($n = 0; $n < 2 && $c->fresh()->status === SeoContent::WRITING; $n++) {
            Growth::write($c->fresh(), $site, $ai);   // the article (sent back once when the checks find much)
        }
        $c->refresh();
        $this->assertSame(SeoContent::WRITTEN, $c->status, (string) $c->error);
        $page = $c->page['anee'];
        $this->assertSame(['rice-farming-tips-2', '/images/site/rice-field.jpg'], [$page['slug'], $page['heroImage']['src']]);
        $this->assertSame(['callout', 'heading', 'text', 'list', 'heading', 'table', 'steps', 'cta', 'heading', 'faq', 'sources'], array_column($page['blocks'], 'type'));
        $this->assertSame(['Get a fixed price for your website', 'See the rates', '/signup'], [$page['blocks'][7]['title'], $page['blocks'][7]['label'], $page['blocks'][7]['url']], 'anee.io\'s call to action goes to sign up');
        $system = $this->asks('You write one article')[0]['system'];
        $this->assertStringContainsString('--- anee.io is the answer (test) ---', $system);
        $this->assertStringContainsString('cta: the call to action. title: names the anee.io tool', $system);
        $this->assertStringContainsString('"/features/npk-plus-calculator","NPK Plus Calculator"', $this->asks('You write one article')[0]['messages'][0]['content']);

        // the week's batch switched "Ready to be fixed": seo:grow publishes it, and anee.io's checks take the blocks as they are
        GrowthPlacer::place($run, $site);
        SeoPlanBatch::find($c->fresh()->batchId)->update(['readyToFix' => true]);
        $this->assertSame(1, GrowthPlacer::publishReady(), (string) $c->fresh()->error);
        $this->assertSame(SeoContent::PUBLISHED, $c->fresh()->status);
        $this->assertSame('published', DB::table('as_site_pages')->where('slug', 'rice-farming-tips-2')->value('status'));
    }

    public function test_an_anee_page_that_gives_a_ready_answer_goes_back_to_anees_writer_once_to_lead_to_anee(): void
    {
        $this->withClaude();
        $site = $this->aneeSite();
        $run = $this->run_($site);
        $c = $this->content($site, $run, ['format' => 'anee', 'focusKeyword' => 'rice farming tips', 'title' => 'Rice farming tips']);
        $ready = self::aneePage();
        $ready['blocks'] = array_values(array_filter($ready['blocks'], fn ($b) => !in_array($b['type'], ['cta'], true) && !str_contains((string) ($b['text'] ?? ''), 'NPK')));
        $ready['blocks'][] = ['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare.'];
        $this->aneeAnswers = [
            [200, ['success' => true, 'data' => ['id' => 41, 'status' => 'ready', 'page' => $ready]]],
            [200, ['success' => true, 'data' => ['id' => 42, 'status' => 'pending']]],
            [200, ['success' => true, 'data' => ['id' => 42, 'status' => 'ready', 'page' => self::aneePage()]]],
        ];
        $ai = new SeoAi(SeoSetting::for($site->usersId));

        Growth::write($c, $site, $ai);
        $c->refresh();
        $this->assertSame([SeoContent::WRITING, 42], [$c->status, $c->job['id']]);
        $this->assertSame(["It never names the anee.io tool that works this out for the farmer's own lot.", 'It has no call to action for anee.io.'], $c->job['leadsAsked']);
        $again = $this->anee[1];
        $this->assertSame(['POST', '/mother-api/writer', false, 'blog', 'Use 4 bags of 16-20-0 per hectare.'], [$again[0], $again[1], $again[2]['research'], $again[2]['section'], end($again[2]['current']['blocks'])['text']]);
        $this->assertStringContainsString('Improve this page so it follows the rule "anee.io is the answer": It never names the anee.io tool', $again[2]['notes']);
        $this->assertStringContainsString('remove any ready amount', $again[2]['notes']);

        Growth::write($c->fresh(), $site, $ai);
        $c->refresh();
        $this->assertSame(SeoContent::WRITTEN, $c->status, (string) $c->error);
        $this->assertSame(['GET', '/mother-api/writer/42'], [$this->anee[2][0], $this->anee[2][1]]);
        $this->assertContains('cta', array_column($c->page['anee']['blocks'], 'type'));
        $this->assertSame('pass', collect($c->checks)->firstWhere('key', 'leads')['state']);

        // sent back only once: a page that still does not lead there is kept, and its check says so
        $c2 = $this->content($site, $run, ['format' => 'anee', 'focusKeyword' => 'palay tips', 'title' => 'Palay tips']);
        $this->aneeAnswers = [
            [200, ['success' => true, 'data' => ['id' => 43, 'status' => 'ready', 'page' => ['slug' => 'palay-tips'] + $ready]]],
            [200, ['success' => true, 'data' => ['id' => 44, 'status' => 'ready', 'page' => ['slug' => 'palay-tips'] + $ready]]],
        ];
        Growth::write($c2, $site, $ai);
        $c2->refresh();
        $this->assertSame([SeoContent::WRITTEN, 44, 5], [$c2->status, $c2->job['id'], count($this->anee)]);
        $leads = collect($c2->checks)->firstWhere('key', 'leads');
        $this->assertSame(['fail', 'Leads to anee.io'], [$leads['state'], $leads['label']]);
        $this->assertStringContainsString('never names the anee.io tool', $leads['note']);
    }

    public function test_anees_rule_and_tools_come_from_anee_io_kept_and_the_checks_say_what_is_missing(): void
    {
        $site = $this->aneeSite();
        Promote::$fake = null;
        $this->pitch = [200, ['success' => true, 'data' => ['rules' => '--- anee.io is the answer (from anee.io) ---', 'names' => ['npk plus calculator', 'npk plus'],
            'tools' => [['key' => 'npk', 'name' => 'NPK Plus Calculator', 'benefit' => 'Counts every bag.', 'path' => 'features/npk-plus-calculator'], ['name' => '']]]]];

        $a = Promote::anee();
        $this->assertSame(['--- anee.io is the answer (from anee.io) ---', [['key' => 'npk', 'name' => 'NPK Plus Calculator', 'benefit' => 'Counts every bag.',
            'path' => '/features/npk-plus-calculator', 'url' => 'https://anee.io/features/npk-plus-calculator']]], [$a['rules'], $a['tools']]);
        $this->assertSame([['NPK Plus Calculator', 'Counts every bag.', 'https://anee.io/features/npk-plus-calculator']], Promote::tools());
        Promote::anee();
        $this->assertSame(1, $this->pitchAsked, 'kept 12 hours');

        // anee.io cannot be reached: the last good copy; never read: the short copy of the same rule
        \Illuminate\Support\Facades\Cache::forget(Promote::CACHE);
        $this->pitch = [500, ['success' => false]];
        $this->assertSame('--- anee.io is the answer (from anee.io) ---', Promote::anee()['rules']);
        \Illuminate\Support\Facades\Cache::forget(Promote::CACHE);
        \Illuminate\Support\Facades\Cache::forget(Promote::KEEP);
        $this->assertSame([Promote::FALLBACK, Promote::NAMES], [Promote::anee()['rules'], Promote::anee()['names']]);
        $this->assertStringContainsString('NPK Plus Calculator', Promote::FALLBACK);

        // every other site: the article leads to what the business offers, still answered fully
        $other = $this->site('johntugare', 'https://johntugare.com');
        $this->assertStringContainsString('(https://johntugare.com) offers and leads the reader there', Promote::rule($other, 'article'));
        $this->assertStringContainsString('never an advertisement', Promote::leadsTo($other, 'article')['rule']);
        Promote::$fake = self::PITCH;
        $this->assertSame([['NPK Plus Calculator', 'Counts every bag each lot needs to reach the target yield.', 'https://anee.io/features/npk-plus-calculator'],
            ['Chat with Anee', 'Send a photo and Anee names the pest.', 'https://anee.io/features']], Promote::leadsTo($site, 'anee')['tools']);
        $this->assertStringNotContainsString('The anee.io tools', Promote::rule($site, 'anee', false));

        // what the check finds on an anee.io page
        $page = ['excerpt' => 'How much depends on your soil.', 'blocks' => [['type' => 'text', 'text' => 'Use 4 bags per hectare.'], ['type' => 'sources', 'items' => [['label' => 'NPK Plus Calculator', 'url' => 'https://x.test']]]]];
        $this->assertSame(["It never names the anee.io tool that works this out for the farmer's own lot.", 'It has no call to action for anee.io.'], Promote::aneeProblems($page), 'a tool named only in the sources does not count');
        $page['blocks'][] = ['type' => 'cta', 'title' => 'Plant better', 'text' => 'Sign up today.', 'label' => 'Start now', 'url' => '/signup'];
        $page['excerpt'] = 'How much depends on your soil: the [NPK Plus](/features/npk-plus-calculator) app counts it.';
        $this->assertSame(['Its call to action does not name anee.io or the tool.'], Promote::aneeProblems($page));
        $page['blocks'][2]['text'] = 'Sign up to anee.io today.';
        $this->assertSame([], Promote::aneeProblems($page));
        $page['excerpt'] = 'Chat with Anee names the pest from a photo.';
        $this->assertSame([], Promote::aneeProblems($page), 'Chat with Anee is a tool too');

        // the checks: a must on anee.io, a warning elsewhere
        $facts = ContentRules::fromAnee(['title' => 'Corn', 'focusKeyword' => 'corn fertilizer', 'excerpt' => 'Use 4 bags.', 'blocks' => [['type' => 'text', 'text' => 'Use 4 bags.']]]) + ['kind' => 'answer'];
        $leads = collect(ContentRules::check($facts))->firstWhere('key', 'leads');
        $this->assertSame(['fail', 'answers', 'Leads to anee.io'], [$leads['state'], $leads['group'], $leads['label']]);
        $art = self::article('freelance web developer philippines');
        unset($art['cta']);
        $leads = collect(ContentRules::check(ContentRules::fromArticle($art + ['schemaTypes' => ['BlogPosting']]) + ['kind' => 'guide']))->firstWhere('key', 'leads');
        $this->assertSame(['warn', 'Leads to what the business offers'], [$leads['state'], $leads['label']]);
    }

    // ------------------------------------------------------------------ what people ask, answered

    public function test_what_people_ask_becomes_answer_pages_and_sections_on_the_sites_pages_in_the_weeks_batch(): void
    {
        $this->withClaude();
        $this->settings(['articles' => 1, 'answers' => 1]);
        $site = $this->aneeSite();
        $run = $this->run_($site, 'answers');
        $idea = SeoContent::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'status' => SeoContent::IDEA, 'format' => 'anee', 'kind' => 'guide', 'focusKeyword' => 'rice farming tips',
            'questions' => ['What are rice farming tips?'], 'title' => 'Rice farming tips', 'priority' => 5, 'delete_status' => 'active']);
        $texts = ['when to plant palay in nueva ecija', 'best time to plant rice in the philippines', 'how much fertilizer per hectare of palay', 'how to water palay',
            'what are good rice farming tips', 'minecraft rice farm', 'palay price today'];
        $q = [];
        foreach ($texts as $t) {
            $q[] = SeoGrowthQuestion::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'runId' => $run->id, 'hash' => SeoGrowthQuestion::hashOf($t), 'text' => $t,
                'kind' => 'question', 'source' => 'google', 'delete_status' => 'active'])->id;
        }
        $this->claude['You decide where'] = ['answers' => [
            ['questionIds' => [$q[0], $q[1]], 'focusKeyword' => 'When to plant palay?', 'title' => 'When should you plant palay?', 'angle' => 'Farmers who plant by the rains.', 'priority' => 8],
            ['questionIds' => [$q[2]], 'focusKeyword' => 'rice farming tips', 'title' => 'Taken', 'angle' => '', 'priority' => 9],   // an idea has that search already
        ], 'pages' => [['path' => '/crops/palay/', 'questionIds' => [$q[2], $q[3]]], ['path' => '/made-up', 'questionIds' => [$q[6]]]],
            'ideas' => [['id' => $idea->id, 'questionIds' => [$q[4]]]], 'skip' => [$q[5]]];
        $this->aneeAnswers = [[200, ['success' => true, 'data' => ['id' => 51, 'status' => 'ready', 'page' => [
            'title' => 'When Should You Plant Palay?', 'slug' => 'when-to-plant-palay', 'metaTitle' => 'When to plant palay: the best months in the Philippines',
            'metaDescription' => 'When to plant palay in the Philippines: at the start of the rains, June to July in Luzon, with PhilRice\'s planting calendar for each region this year.',
            'focusKeyword' => 'when to plant palay', 'mainKeywords' => ['when to plant palay'], 'excerpt' => 'Plant palay when the rains start, June to July in Luzon. See [palay](/crops/palay).',
            'category' => 'Rice', 'lang' => 'en', 'blocks' => [
                ['type' => 'text', 'text' => 'Plant 25 days after the rains start.'], ['type' => 'heading', 'level' => 2, 'text' => 'Is it the same in Nueva Ecija?'],
                ['type' => 'text', 'text' => 'The NPK Plus Calculator counts the fertilizer for your own lot.'],
                ['type' => 'cta', 'title' => 'Plan your palay with the NPK Plus Calculator', 'text' => 'Right on time, right on the bags.', 'label' => 'Start now', 'url' => '/signup'],
                ['type' => 'faq', 'items' => [['q' => 'Can I plant in the dry season?', 'a' => 'Yes, with water from an irrigation canal.']]],
                ['type' => 'sources', 'items' => [['label' => 'PhilRice', 'url' => 'https://www.philrice.gov.ph/']]],
            ],
        ]]]]];

        $run = $this->tick($run);

        // Claude saw every open question, the site's pages, the ideas and the searches taken
        $in = json_decode($this->asks('You decide where')[0]['messages'][0]['content'], true);
        $this->assertSame([7, 3, 2], [count($in['questions']), $in['pagesWanted'], $in['answerPagesWanted']]);
        $this->assertContains(['/crops/palay', 'Palay'], $in['pagesItHas']);
        $this->assertContains('rice farming tips', $in['keywordsTaken']);
        $this->assertSame([SeoGrowthRun::DONE, 'done'], [$run->status, $run->steps['answers']['state']], (string) $run->error);
        $this->assertStringContainsString('1 new answer page (1 written this week); 1 page of the site gets a section of answers; 1 question goes with article ideas; 1 left out; 1 for next week', $run->steps['answers']['note']);

        // where each one went
        $use = SeoGrowthQuestion::whereIn('id', $q)->orderBy('id')->get();
        $this->assertSame(['answer', 'answer', 'page', 'page', 'article', 'skip', null], $use->pluck('useAs')->all());
        $this->assertSame('https://anee.io/crops/palay', $use[2]->pageUrl);
        $this->assertSame(['What are rice farming tips?', 'what are good rice farming tips'], $idea->fresh()->questions);
        $this->assertSame($idea->id, $use[4]->contentId);

        // the answer page: written by anee.io's writer for its Farmers' questions
        $a = SeoContent::where('kind', 'answer')->sole();
        $this->assertSame(['when to plant palay', [$texts[0], $texts[1]], $a->id, $a->id], [$a->focusKeyword, $a->questions, $use[0]->contentId, $use[1]->contentId]);
        $sent = $this->anee[0][2];
        $this->assertSame('questions', $sent['section']);
        $this->assertStringContainsString('This is a page of Farmers\' questions: it answers "when to plant palay in nueva ecija"', $sent['notes']);
        $this->assertSame([SeoContent::WRITTEN, 'questions', 'when-to-plant-palay'], [$a->fresh()->status, $a->fresh()->page['anee']['section'], $a->fresh()->slug]);
        $this->assertSame(SeoContent::IDEA, $idea->fresh()->status, 'not this week\'s idea: the week plans its own (one from before goes in by itself, below)');

        // the week's batch: the answer page, and the section of answers for /crops/palay
        $items = SeoPlanItem::where('batchId', $run->batchId)->orderBy('itemOrder')->get();
        $this->assertSame(['New answer: When Should You Plant Palay?', 'Answer what people ask on /crops/palay'], $items->pluck('title')->all());
        $this->assertStringContainsString("It answers what people ask:\n- when to plant palay in nueva ecija", $items[0]->what);
        $this->assertStringContainsString('anee.io\'s Farmers\' questions', $items[0]->what);
        $sec = $items[1];
        $this->assertSame(['pages', 'https://anee.io/crops/palay', 'answers', [$texts[2], $texts[3]]], [$sec->taskGroup, $sec->url, $sec->checkRule['type'], $sec->checkRule['questions']]);
        $this->assertStringContainsString("The questions:\n- how much fertilizer per hectare of palay\n- how to water palay", $sec->what);
        $this->assertSame([$sec->id, $sec->id], [$use[2]->fresh()->itemId, $use[3]->fresh()->itemId]);
        $this->assertSame([], Growth::held(SeoPlanItem::where('id', $sec->id)->get()), 'the section is the desktop app\'s');

        // the batch is ready by itself (DS AXIS publishes anee.io's pages): the answer goes live in its section
        $this->assertTrue((bool) SeoPlanBatch::find($run->batchId)->readyToFix);
        $this->assertSame(1, GrowthPlacer::publishReady(), (string) $a->fresh()->error);
        $this->assertSame(['questions', 'published'], [DB::table('as_site_pages')->where('slug', 'when-to-plant-palay')->value('section'), DB::table('as_site_pages')->where('slug', 'when-to-plant-palay')->value('status')]);
        $this->assertSame('https://anee.io/question/when-to-plant-palay', $a->fresh()->target);

        // the section is looked at on the live page: done once half the questions are there
        $this->aneeHtml['/crops/palay'] = '<html><head><title>Palay</title></head><body><h1>Palay</h1><p>Palay grows well in Nueva Ecija.</p></body></html>';
        $this->assertSame(SeoPlanItem::MISSING, (new \App\Modules\SeoManager\Services\Plans\PlanChecks())->judge($sec, $site)['state']);
        $this->aneeHtml['/crops/palay'] = '<html><head><title>Palay</title></head><body><h1>Palay</h1><h2>Frequently asked questions</h2><h3>How to water your palay?</h3><p>Keep 5 cm of water.</p></body></html>';
        $r = (new \App\Modules\SeoManager\Services\Plans\PlanChecks())->judge($sec, $site);
        $this->assertSame([SeoPlanItem::OK, 'The page answers 1 of the 2 questions now.'], [$r['state'], $r['note']]);

        // the page says where each question is answered
        $d = collect($this->actingAs($this->admin())->getJson('/seo-growth-data?siteId=' . $site->id)->assertOk()->json('data.questions'))->keyBy('id');
        $this->assertSame(['answer', 'published', 'answer'], [$d[$q[0]]['useAs'], $d[$q[0]]['content']['status'], $d[$q[0]]['content']['kind']]);
        $this->assertSame(['page', '/crops/palay', $sec->id], [$d[$q[3]]['useAs'], $d[$q[3]]['page'], $d[$q[3]]['itemId']]);
        $this->assertSame(['skip', null], [$d[$q[5]]['useAs'], $d[$q[6]]['useAs']]);

        // an idea from before this week goes into the action plan by itself (seo:grow): the week's batch, while it is open
        $this->assertSame(1, Growth::planWaiting());
        $this->assertSame([SeoContent::WRITING, (int) $run->batchId, 'New article: Rice farming tips'], [$idea->fresh()->status, (int) $idea->fresh()->batchId, SeoPlanItem::find($idea->fresh()->itemId)->title]);
        $this->assertSame(0, Growth::planWaiting(), 'once');
    }

    // ------------------------------------------------------------------ TouristGuide.ph

    private function tgTables(): void
    {
        RgDb::schema()->table('rg_blog_posts', function (Blueprint $t) {
            foreach (['subtitle', 'cover_path', 'tags'] as $c) {
                $t->string($c, 500)->nullable();
            }
            foreach (['excerpt', 'tldr', 'content_html', 'wwww_json'] as $c) {
                $t->text($c)->nullable();
            }
            $t->string('status', 20)->default('draft');
            $t->dateTime('published_at')->nullable();
            $t->unsignedBigInteger('author_id')->nullable();
        });
        RgDb::schema()->create('rg_media', function (Blueprint $t) {
            $t->id();
            $t->string('path');
            $t->string('kind', 20)->nullable();
            $t->string('alt')->nullable();
            $t->string('caption')->nullable();
            $t->string('credit')->nullable();
        });
        RgDb::table('rg_media')->insert([
            ['path' => 'media/siargao-cloud9.jpg', 'kind' => 'image', 'alt' => 'Cloud 9 surfing boardwalk in Siargao', 'caption' => null, 'credit' => 'TG'],
            ['path' => 'media/boracay.jpg', 'kind' => 'image', 'alt' => 'White Beach in Boracay', 'caption' => null, 'credit' => 'TG'],
        ]);
        RgDb::table('rg_blog_posts')->insert(['slug' => 'siargao-travel-guide', 'title' => 'Old guide', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_touristguide_articles_become_blog_posts_live_after_the_sync_with_undo_to_a_draft(): void
    {
        $this->withClaude();
        $this->tgTables();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $run = $this->run_($site);
        $c = $this->content($site, $run, ['format' => 'tg', 'focusKeyword' => 'siargao travel guide', 'title' => 'Siargao travel guide']);
        $this->claude = [
            'You research one article' => self::researched('Cloud 9 is in General Luna.'),
            'You write one article' => self::article('siargao travel guide', [
                'images' => [['after' => 0, 'src' => 'media/siargao-cloud9.jpg', 'shows' => 'Cloud 9', 'alt' => 'Cloud 9 boardwalk, a stop in any siargao travel guide', 'title' => 'Cloud 9', 'caption' => 'The boardwalk.']],
                'sections' => [['heading' => 'How do you get to Siargao?', 'level' => 2, 'body' => 'Fly to Sayak, about 45 minutes. Read [the old guide](/blog/siargao-travel-guide).']],
            ]),
        ];
        $ai = new SeoAi(SeoSetting::for($site->usersId));
        Growth::write($c, $site, $ai);
        for ($n = 0; $n < 2 && $c->fresh()->status === SeoContent::WRITING; $n++) {
            Growth::write($c->fresh(), $site, $ai);
        }
        $c->refresh();
        $this->assertSame(SeoContent::WRITTEN, $c->status, (string) $c->error);
        $this->assertStringContainsString('media/siargao-cloud9.jpg', $this->asks('You write one article')[0]['messages'][0]['content'], 'the site\'s own pictures, nearest first');
        $post = $c->page['post'];
        $this->assertSame(['siargao-travel-guide-2', 'media/siargao-cloud9.jpg'], [$post['slug'], $post['cover_path']]);
        $this->assertStringContainsString('<img src="/storage/media/siargao-cloud9.jpg"', $post['content_html']);
        $this->assertStringContainsString('<a href="/blog/siargao-travel-guide">the old guide</a>', $post['content_html']);
        $this->assertStringNotContainsString('Key points', $post['content_html'], 'the post shows its own TL;DR box');
        $this->assertStringStartsWith('- ', $post['tldr']);
        $this->assertSame(['BlogPosting', 'BreadcrumbList'], array_column($c->page['jsonld'], '@type'), 'what the site sends itself');

        // the plan: the article, and once a thing for the desktop app to send FAQ data with blog posts
        GrowthPlacer::place($run, $site);
        $items = SeoPlanItem::where('batchId', $c->fresh()->batchId)->orderBy('id')->get();
        $this->assertSame(['New article: Siargao travel guide: Rates and How to Hire One', GrowthPlacer::TG_FAQ], $items->pluck('title')->all());
        $this->assertSame([[$items[0]->id], null], [Growth::held($items), Growth::package($items[1])]);

        $res = $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $c->id])->assertOk();
        $this->assertStringContainsString('after its next database sync: https://touristguide.ph/blog/siargao-travel-guide-2', $res->json('message'));
        $row = RgDb::table('rg_blog_posts')->where('slug', 'siargao-travel-guide-2')->first();
        $this->assertSame(['published', (int) $this->admin()->id, 'media/siargao-cloud9.jpg'], [$row->status, (int) $row->author_id, $row->cover_path]);
        $this->assertSame(['why' => 'To pay a fair price.', 'when' => 'Before you build a site.', 'where' => 'The Philippines.', 'whom' => 'Small business owners.'], json_decode($row->wwww_json, true));
        $this->assertSame($post['content_html'], $row->content_html);
        $i = $items[0]->fresh();
        $this->assertSame(SeoPlanItem::DONE, $i->status);
        $this->assertSame(Carbon::now()->addHours(12)->toDateTimeString(), $i->nextCheckAt->toDateTimeString(), 'checked on the live site after its sync');

        $this->actingAs($this->admin())->postJson('/seo-growth-undo', ['id' => $c->id])->assertOk()->assertJsonPath('message', 'Taken down: it is a draft in TouristGuide.ph > Blog now.');
        $this->assertSame('draft', RgDb::table('rg_blog_posts')->where('id', $row->id)->value('status'));
        $this->assertSame(SeoContent::UNDONE, $c->fresh()->status);

        // a post with a script is refused, and the reason kept on the article
        $d = $this->content($site, $run, ['format' => 'tg', 'focusKeyword' => 'boracay', 'status' => SeoContent::WRITTEN,
            'page' => ['post' => ['slug' => 'boracay', 'content_html' => '<p>Hi</p><script>alert(1)</script>'] + $post]]);
        $this->actingAs($this->admin())->postJson('/seo-growth-publish', ['id' => $d->id])->assertStatus(422);
        $this->assertStringContainsString('may not have (<script)', $d->fresh()->error);
        $this->assertNull(RgDb::table('rg_blog_posts')->where('slug', 'boracay')->first());
    }

    // ------------------------------------------------------------------ the week, the page

    public function test_the_week_starts_by_itself_once_per_site_on_the_day_and_time_set(): void
    {
        $this->settings(['day' => 5, 'time' => '11:00']);
        $a = $this->site('anee', 'https://anee.io');
        $b = $this->site('johntugare', 'https://johntugare.com');
        $this->site('meetly', 'https://meetly.ph', ['growthOn' => false]);
        $this->assertSame('2026-12-14', Growth::week());
        $this->assertSame('2026-12-18 11:00', Growth::dueAt(SeoSetting::for($a->usersId)->growth())->format('Y-m-d H:i'));

        $this->assertSame(0, Growth::schedule(), 'not yet');
        $this->travelTo(Carbon::parse('2026-12-18 11:01', 'Asia/Manila'));
        $this->assertSame(2, Growth::schedule());
        $this->assertSame(0, Growth::schedule(), 'once a week');
        $runs = SeoGrowthRun::orderBy('siteId')->get();
        $this->assertSame([[$a->id, $b->id], ['auto', 'auto'], ['2026-12-14', '2026-12-14']], [$runs->pluck('siteId')->all(), $runs->pluck('trigger')->all(), $runs->map(fn ($r) => $r->week->toDateString())->all()]);
        $this->assertSame($runs[0]->id, Growth::start($a)->id, 'one open run per site');

        // the next week
        SeoGrowthRun::query()->update(['status' => SeoGrowthRun::DONE]);
        $this->travelTo(Carbon::parse('2026-12-25 11:30', 'Asia/Manila'));
        $this->assertSame(2, Growth::schedule());
        $this->settings(['on' => false, 'day' => 5, 'time' => '11:00']);
        $this->travelTo(Carbon::parse('2027-01-01 12:00', 'Asia/Manila'));
        $this->assertSame(0, Growth::schedule(), 'switched off');
    }

    public function test_the_page_its_settings_and_what_can_be_done_to_an_article(): void
    {
        $admin = $this->admin();
        $site = $this->site('johntugare', 'https://johntugare.com');
        $other = $this->site('anee', 'https://anee.io');
        $run = $this->run_($site, 'place');
        $idea = $this->content($site, $run, ['status' => SeoContent::IDEA]);
        SeoGrowthKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'runId' => $run->id, 'keyword' => $idea->focusKeyword, 'status' => SeoGrowthKeyword::USED, 'contentId' => $idea->id, 'delete_status' => 'active']);

        $html = $this->actingAs($admin)->get('/seo-growth?content=' . $idea->id)->assertOk()->getContent();
        $this->assertStringContainsString('value="' . $site->id . '" selected', $html);
        $d = $this->actingAs($admin)->getJson('/seo-growth-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertSame(['article', [$idea->id]], [$d['format'], array_column($d['contents'], 'id')]);
        $this->actingAs($admin)->getJson('/seo-growth-content?id=' . $idea->id)->assertOk()->assertJsonPath('data.focusKeyword', 'freelance web developer philippines');

        // another admin sees none of it
        $this->actingAs($this->admin('other@example.test'))->getJson('/seo-growth-content?id=' . $idea->id)->assertStatus(404);
        $this->actingAs($this->admin('other@example.test'))->getJson('/seo-growth-data?siteId=' . $site->id)->assertStatus(404);

        // settings
        $this->actingAs($admin)->postJson('/seo-growth-settings', ['on' => 1, 'day' => 3, 'time' => '7:00', 'keywords' => 30, 'articles' => 2, 'minVolume' => 50, 'maxSd' => 40, 'lookups' => 12, 'rounds' => 4])
            ->assertStatus(422)->assertJsonPath('message', 'Give the time as HH:MM, for example 07:00.');
        $this->actingAs($admin)->postJson('/seo-growth-settings', ['on' => 1, 'day' => 3, 'time' => '06:30', 'keywords' => 40, 'articles' => 3, 'answers' => 4, 'minVolume' => 100, 'maxSd' => 30, 'lookups' => 20, 'rounds' => 5, 'sites' => [$site->id]])
            ->assertOk();
        $this->assertSame(['on' => true, 'day' => 3, 'time' => '06:30', 'keywords' => 40, 'articles' => 3, 'answers' => 4, 'minVolume' => 100, 'maxSd' => 30, 'lookups' => 20, 'rounds' => 5, 'refits' => 10], SeoSetting::for($admin->id)->growth(),
            'anee.io posts a day: its default when the form does not send it');
        $this->actingAs($admin)->postJson('/seo-growth-settings', ['on' => 1, 'day' => 3, 'time' => '06:30', 'keywords' => 40, 'articles' => 3, 'answers' => 4, 'minVolume' => 100, 'maxSd' => 30, 'lookups' => 20, 'rounds' => 5, 'refits' => 0, 'sites' => [$site->id]])
            ->assertOk();
        $this->assertSame(0, SeoSetting::for($admin->id)->growth()['refits']);
        $this->actingAs($admin)->postJson('/seo-growth-settings', ['on' => 1, 'day' => 3, 'time' => '06:30', 'keywords' => 40, 'articles' => 3, 'minVolume' => 100, 'maxSd' => 30, 'lookups' => 20, 'rounds' => 5, 'refits' => 51])
            ->assertStatus(422)->assertJsonPath('message', 'From 0 to 50 anee.io posts a day.');
        $this->assertSame([true, false], [$site->fresh()->growthOn, $other->fresh()->growthOn]);

        // Grow now needs Claude
        $this->actingAs($admin)->postJson('/seo-growth-now', ['siteId' => $site->id])->assertStatus(422);

        // no click for an idea any more (2026-12-23): the buttons' addresses are gone
        foreach (['/seo-growth-plan', '/seo-growth-write', '/seo-growth-skip'] as $gone) {
            $this->assertContains($this->actingAs($admin)->postJson($gone, ['id' => $idea->id, 'ids' => [$idea->id]])->status(), [404, 405], $gone);
        }
        // an idea of a week still running waits for its week; once the week is over it goes into the action plan by itself
        $this->assertSame(0, Growth::planWaiting());
        $this->withClaude();
        Growth::tick($run->fresh());
        $this->assertSame(SeoGrowthRun::DONE, $run->fresh()->status);
        $this->assertSame(1, Growth::planWaiting());
        $this->assertSame([SeoContent::WRITING, 'New article: Freelance Web Developer Philippines'], [$idea->fresh()->status, SeoPlanItem::find($idea->fresh()->itemId)->title]);

        // write again with a note (skipping is the action plan's: its own test)
        $idea->update(['status' => SeoContent::WRITTEN]);
        $this->actingAs($admin)->postJson('/seo-growth-rewrite', ['id' => $idea->id, 'note' => 'Shorter, please.'])->assertOk();
        $this->assertStringContainsString('The owner asks: Shorter, please.', $idea->fresh()->angle);
        $this->assertSame(SeoContent::WRITING, $idea->fresh()->status);

        // an article for the desktop app cannot be published from here (ideas: their own test)
        $art = $this->content($site, $run, ['status' => SeoContent::WRITTEN, 'focusKeyword' => 'web design cebu']);
        $this->actingAs($admin)->postJson('/seo-growth-publish', ['id' => $art->id])->assertStatus(422)->assertJsonPath('message', 'The desktop app adds this article to the website\'s code. Switch its batch to "Ready to be fixed" in the Action plan.');
    }

    public function test_every_idea_goes_into_the_action_plan_by_itself_where_ds_axis_writes_it(): void
    {
        $this->withClaude();
        $admin = $this->admin();
        $site = $this->site('johntugare', 'https://johntugare.com');
        SeoPage::create(['siteId' => $site->id, 'url' => 'https://johntugare.com/services', 'urlHash' => sha1('services'), 'httpStatus' => 200, 'title' => 'Services', 'checkedAt' => now()]);
        $week = $this->run_($site, 'done');
        $week->forceFill(['status' => SeoGrowthRun::DONE, 'finishedAt' => now()])->save();
        $one = $this->content($site, $week, ['status' => SeoContent::IDEA]);
        $two = $this->content($site, $week, ['status' => SeoContent::IDEA, 'focusKeyword' => 'website cost philippines', 'title' => 'Website Cost in the Philippines']);
        $three = $this->content($site, $week, ['status' => SeoContent::IDEA, 'focusKeyword' => 'web design cebu', 'title' => 'Web Design in Cebu', 'priority' => 5]);
        $written = $this->content($site, $week, ['status' => SeoContent::WRITTEN, 'focusKeyword' => 'seo cebu']);

        // no click (2026-12-23): seo:grow puts every idea waiting into the action plan, the best first, a "New article" thing each, being written
        $this->assertSame(3, Growth::planWaiting());
        foreach ([$one, $two, $three] as $c) {
            $c->refresh();
        }
        $b = SeoPlanBatch::find($one->batchId);
        $this->assertSame([Growth::WHO, 'johntugare', SeoPlanBatch::OPEN], [$b->madeBy, $b->businessKey, $b->status]);
        $this->assertStringStartsWith('Content growth: johntugare.com, more articles ', $b->label);
        $items = SeoPlanItem::where('batchId', $b->id)->orderBy('itemOrder')->get();
        $this->assertSame(['New article: Freelance Web Developer Philippines', 'New article: Website Cost in the Philippines', 'New article: Web Design in Cebu'], $items->pluck('title')->all());
        $this->assertSame([['new', 'growth', 'new_page', SeoPlanItem::TODO]], $items->map(fn ($i) => [$i->taskGroup, $i->writtenBy, $i->checkRule['type'], $i->status])->unique()->values()->all());
        $this->assertSame([SeoContent::WRITING, 'article', $items[0]->id, $week->id], [$one->status, $one->format, $one->itemId, $one->runId]);
        $this->assertSame([$b->id, $b->id], [(int) $two->batchId, (int) $three->batchId]);
        $this->assertNull($written->fresh()->itemId, 'only ideas');
        $this->assertSame('growth', SeoKeyword::where('siteId', $site->id)->where('keyword', 'website cost philippines')->value('source'), 'its keyword is tracked');
        $this->assertSame(0, Growth::planWaiting(), 'once');
        // the action plan shows them being written; the desktop app leaves them until they are written
        $p = $this->actingAs($admin)->getJson('/seo-plans-data?business=johntugare')->assertOk()->json('data');
        $this->assertSame(SeoContent::WRITING, collect($p['items'])->firstWhere('id', $items[0]->id)['growth']['status']);
        $this->assertSame([$items[0]->id, $items[1]->id], Growth::held($items->take(2)));
        $this->assertNull(Growth::package($items[0]));
        // Content growth has no ideas to tick or add any more
        $html = $this->actingAs($admin)->get('/seo-growth?siteId=' . $site->id)->assertOk()->getContent();
        foreach (['Ideas waiting', 'id="grArticles"', 'Add to the action plan', 'seo-growth-plan'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertStringContainsString('</a> by itself, the best ones first.', $html);

        // skipped in the action plan: never written
        Plans::skip($items[1]);
        Plans::skip($items[2]);
        // DS AXIS writes them (seo:grow), with no weekly run open
        $this->claude = ['You research one article' => self::researched(), 'You write one article' => fn ($b, $n) => self::article('freelance web developer philippines')];
        for ($n = 0; $n < 12 && $one->fresh()->status === SeoContent::WRITING; $n++) {
            Growth::writePlanned(microtime(true) + 50);
        }
        $this->assertSame(SeoContent::WRITTEN, $one->fresh()->status, (string) $one->fresh()->error);
        $this->assertSame([SeoContent::SKIPPED, SeoContent::SKIPPED], [$two->fresh()->status, $three->fresh()->status]);
        $this->assertNotEmpty($this->asks('You write one article'));
        // written: the desktop app gets the whole article with its thing
        $this->assertSame([], Growth::held(SeoPlanItem::where('id', $items[0]->id)->get()));
        $this->assertStringContainsString('<h2 id="faq">', Growth::package($items[0]->fresh())['html']);

        // a new idea later: the same open batch; without Claude it is not written, and it says why
        $set = SeoSetting::for($admin->id);
        $set->setAiKey('');
        $set->save();
        $four = $this->content($site, $week, ['status' => SeoContent::IDEA, 'focusKeyword' => 'wordpress developer', 'title' => 'WordPress Developer']);
        $this->assertSame(1, Growth::planWaiting());
        Growth::writePlanned(microtime(true) + 50);
        $this->assertSame([$b->id, SeoContent::WRITING, 'Add your Claude API key in SEO Manager > Settings: Claude writes the articles.'], [(int) $four->fresh()->batchId, $four->fresh()->status, $four->fresh()->error]);
    }

    public function test_the_articles_are_read_and_acted_on_in_the_action_plan_not_on_content_growth(): void
    {
        $this->withClaude();
        $admin = $this->admin();
        $site = $this->site('johntugare', 'https://johntugare.com');
        $week = $this->run_($site, 'done');
        $week->forceFill(['status' => SeoGrowthRun::DONE, 'finishedAt' => now()])->save();
        $one = $this->content($site, $week, ['status' => SeoContent::IDEA]);
        $two = $this->content($site, $week, ['status' => SeoContent::IDEA, 'focusKeyword' => 'website cost philippines', 'title' => 'Website Cost in the Philippines']);
        SeoGrowthKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'runId' => $week->id, 'keyword' => $one->focusKeyword, 'status' => SeoGrowthKeyword::USED, 'contentId' => $one->id, 'delete_status' => 'active']);

        // Content growth: what is in the action plan; no ideas waiting, no article list or reader of its own
        $html = $this->actingAs($admin)->get('/seo-growth?siteId=' . $site->id)->assertOk()->getContent();
        foreach (['In the action plan', 'id="grInPlan"'] as $see) {
            $this->assertStringContainsString($see, $html);
        }
        $this->assertStringNotContainsString('id="grRead"', $html);
        $this->assertStringNotContainsString('Ideas waiting', $html);
        $this->assertSame(0, $this->actingAs($admin)->getJson('/seo-growth-data?siteId=' . $site->id)->assertOk()->json('data.inPlan.total'));
        // an idea not in the plan opens on Content growth
        $this->actingAs($admin)->get('/seo-growth?content=' . $one->id)->assertOk();

        $this->assertSame(2, Growth::planWaiting());
        $one->refresh();
        $two->refresh();
        $one->update(['status' => SeoContent::WRITTEN, 'page' => ['html' => '<p>Rates.</p>'], 'title' => 'Freelance Web Developer Philippines: Rates']);
        $d = $this->actingAs($admin)->getJson('/seo-growth-data?siteId=' . $site->id)->assertOk()->json('data.inPlan');
        $this->assertSame([2, ['writing' => 1, 'written' => 1, 'live' => 0, 'failed' => 0], 'johntugare'], [$d['total'], $d['counts'], $d['business']]);
        $this->assertSame([$one->batchId, true], [$d['batches'][0]['id'], $d['batches'][0]['open']]);
        $this->assertStringStartsWith('Batch ', $d['batches'][0]['name']);

        // an old link to the article opens it in the action plan, on its thing
        $this->actingAs($admin)->get('/seo-growth?content=' . $one->id)
            ->assertRedirect(route('seo.plans', ['business' => 'johntugare', 'batch' => $one->batchId, 'item' => $one->itemId, 'article' => $one->id]));
        $page = $this->actingAs($admin)->get(route('seo.plans', ['business' => 'johntugare', 'batch' => $one->batchId, 'item' => $one->itemId, 'article' => $one->id]))->assertOk();
        $this->assertSame($one->id, $page->viewData('articleId'));
        $page->assertSee('id="saRead"', false)->assertSee('id="saAgain"', false)->assertSee('seo-growth-content', false);
        // another admin's link opens nothing of it
        $this->actingAs($this->admin('other@example.test'))->get('/seo-growth?content=' . $one->id)->assertOk();

        // the action plan has what the buttons need
        $g = collect($this->actingAs($admin)->getJson('/seo-plans-data?business=johntugare&batchId=' . $one->batchId)->assertOk()->json('data.items'))->firstWhere('id', $one->itemId)['growth'];
        $this->assertSame(['id' => $one->id, 'status' => SeoContent::WRITTEN, 'format' => 'article', 'kind' => 'guide', 'error' => null], array_intersect_key($g, array_flip(['id', 'status', 'format', 'kind', 'error'])));
        $this->actingAs($admin)->getJson('/seo-growth-content?id=' . $one->id)->assertOk()->assertJsonPath('data.html', '<p>Rates.</p>');
        $this->actingAs($admin)->postJson('/seo-growth-rewrite', ['id' => $one->id, 'note' => 'Shorter.'])->assertOk();
        $this->assertSame(SeoContent::WRITING, $one->fresh()->status);
        $one->refresh()->update(['status' => SeoContent::WRITTEN, 'page' => ['html' => '<p>Shorter rates.</p>']]);   // written again

        // Skip in the action plan: the article is not written or published, its keyword not suggested again
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $one->itemId, 'act' => 'skip'])->assertOk()
            ->assertJsonPath('message', 'Skipped. The article is not written or published, and its keyword is not suggested again.');
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $two->itemId, 'act' => 'skip'])->assertOk();
        $this->assertSame([SeoContent::SKIPPED, SeoContent::SKIPPED, SeoGrowthKeyword::OFF], [$one->fresh()->status, $two->fresh()->status, SeoGrowthKeyword::where('contentId', $one->id)->value('status')]);
        $this->assertSame(0, GrowthPlacer::publishReady(), 'a skipped article is never published');
        // To do again: back as it was (written: to read; not written yet: DS AXIS writes it)
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $one->itemId, 'act' => 'reopen'])->assertOk();
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $two->itemId, 'act' => 'reopen'])->assertOk();
        $this->assertSame([SeoContent::WRITTEN, SeoContent::WRITING, SeoGrowthKeyword::USED], [$one->fresh()->status, $two->fresh()->status, SeoGrowthKeyword::where('contentId', $one->id)->value('status')]);
        $this->assertSame([SeoPlanItem::TODO, SeoPlanItem::TODO], [SeoPlanItem::find($one->itemId)->status, SeoPlanItem::find($two->itemId)->status]);
    }
}
