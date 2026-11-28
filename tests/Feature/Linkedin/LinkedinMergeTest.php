<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinProspect;
use App\Services\Linkedin\LinkedinMerge;
use App\Services\Linkedin\LinkedinOfficialApi;

class LinkedinMergeTest extends LinkedinTestCase
{
    public function test_fields_fallbacks_and_tidying(): void
    {
        $vars = ['first_name' => 'Maria', 'company' => '', 'my_first_name' => 'Rey'];

        $this->assertSame('Hi Maria, from Rey', LinkedinMerge::render('Hi {first_name}, from {my_first_name}', $vars));
        $this->assertSame('How is your team?', LinkedinMerge::render('How is {company|your team}?', $vars));
        // An empty field with no fallback closes up the space before the comma.
        $this->assertSame('Hi, thanks', LinkedinMerge::render('Hi {last_name}, thanks', $vars));
        // A typo is left visible.
        $this->assertSame('Hi {frist_name}', LinkedinMerge::render('Hi {frist_name}', $vars));
        // Case does not matter.
        $this->assertSame('Maria', LinkedinMerge::render('{First_Name}', $vars));
    }

    public function test_variations_pick_one_option(): void
    {
        $seen = [];
        for ($i = 0; $i < 60; $i++) {
            $seen[LinkedinMerge::render('{Hi|Hello|Hey} {first_name}', ['first_name' => 'Ana'])] = true;
        }
        $this->assertEqualsCanonicalizing(['Hi Ana', 'Hello Ana', 'Hey Ana'], array_keys($seen));
    }

    public function test_prospect_values_come_from_the_profile(): void
    {
        $s = $this->settings();
        $p = new LinkedinProspect(['fullName' => 'JUAN DELA CRUZ, MBA 🚀', 'headline' => 'Owner at Juan\'s Bakery | Baking since 1999', 'location' => 'Cebu City']);
        $vars = LinkedinMerge::forProspect($p, $s);

        $this->assertSame('Juan', $vars['first_name']);
        $this->assertSame('Owner', $vars['job_title']);
        $this->assertSame('Juan\'s Bakery', $vars['company']);
        $this->assertSame('Rey', $vars['my_first_name']);
        $this->assertSame('Cebu City', $vars['location']);
    }

    public function test_fit_cuts_at_a_word(): void
    {
        $text = str_repeat('word ', 80);
        $fitted = LinkedinMerge::fit($text, 300);
        $this->assertLessThanOrEqual(300, mb_strlen($fitted));
        $this->assertStringEndsWith('word', $fitted);
    }

    public function test_post_text_is_escaped_for_linkedin(): void
    {
        $this->assertSame('Big news \(really\) \@team {hashtag|\#|Farming} and {hashtag|\#|AgriTech}',
            LinkedinOfficialApi::littleText('Big news (really) @team #Farming and #AgriTech'));
        $this->assertSame("Line one\n{hashtag|\\#|PH}", LinkedinOfficialApi::littleText("Line one\n#PH"));
    }
}
