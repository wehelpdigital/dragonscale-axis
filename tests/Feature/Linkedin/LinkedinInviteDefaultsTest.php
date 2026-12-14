<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinDailyPlan;

/**
 * 2026-11-29: more connect requests a day at the same pace. Rows still on the
 * old defaults (15 a day, 80 a week) move to 25 / 120; limits the admin set
 * stay; the daily plan uses 80-100% of what the limits allow.
 */
class LinkedinInviteDefaultsTest extends LinkedinTestCase
{
    public function test_old_defaults_move_up_and_hand_set_limits_stay(): void
    {
        $old = LinkedinSetting::forAdmin($this->admin()->id);
        $this->assertSame([15, 80], [(int) $old->dailyInviteLimit, (int) $old->weeklyInviteLimit]);
        $custom = LinkedinSetting::forAdmin($this->admin('other@example.test')->id);
        $custom->forceFill(['dailyInviteLimit' => 12, 'weeklyInviteLimit' => 60])->save();

        (require base_path('database/migrations/2026_11_29_300000_raise_linkedin_invite_defaults.php'))->up();

        $this->assertSame([25, 120], [(int) $old->fresh()->dailyInviteLimit, (int) $old->fresh()->weeklyInviteLimit]);
        $this->assertSame([12, 60], [(int) $custom->fresh()->dailyInviteLimit, (int) $custom->fresh()->weeklyInviteLimit]);
        $fresh = LinkedinSetting::forAdmin($this->admin('third@example.test')->id);
        $this->assertSame([25, 120], [(int) $fresh->dailyInviteLimit, (int) $fresh->weeklyInviteLimit]);
    }

    public function test_the_daily_plan_uses_at_least_80_percent_of_the_limit(): void
    {
        $s = $this->settings(['dailyInviteLimit' => 25, 'weeklyInviteLimit' => 120]);
        $this->searchFlow(); // a flow that sends connect requests is on (none on: no connect requests are planned)
        $this->travelTo(\Carbon\Carbon::parse('2026-11-25 06:00:00', 'Asia/Manila'));
        for ($i = 0; $i < 25; $i++) {
            LinkedinSetting::query()->update(['dailyPlan' => null]);
            $plan = LinkedinDailyPlan::today($s->fresh());
            $n = count($plan['invites']);
            $this->assertGreaterThanOrEqual(20, $n);
            $this->assertLessThanOrEqual(25, $n);
        }
    }
}
