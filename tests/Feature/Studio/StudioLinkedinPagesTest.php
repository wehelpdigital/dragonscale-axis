<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\LinkedinPagesPlatform;
use App\Services\Studio\Platforms\LinkedinPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioPublisher;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 2026-12-09: anee.io and Dragon Scale Games post on their own LinkedIn
 * Pages (LinkedinPagesPlatform: a Community Management API app), while John
 * Tugare's personal profile stays on LinkedinPlatform. One sign-in brings
 * one candidate per Page the member may post for; posts carry the Page's urn;
 * the token is renewed with LinkedIn's refresh token; Page growth and
 * Results read LinkedIn's share statistics.
 *
 * Later on 2026-12-09 LinkedIn Pages were turned off ("it should be posted
 * for linkedin in my own profile account regardless of the company"): these
 * tests turn them back on, as one would to use them again.
 */
class StudioLinkedinPagesTest extends StudioTestCase
{
    private const REDIRECT = 'https://axis.test/studio-oauth-callback';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pagesOn(); // turned off since 2026-12-09: the driver is kept, as X's is
    }

    private function page(array $over = []): StudioAccount
    {
        return $this->account('linkedin_page', array_merge([
            'externalId' => '111',
            'name' => 'anee.io',
            'accessToken' => 'page-token',
            'tokenExpiresAt' => now('Asia/Manila')->addDays(30),
            'meta' => ['role' => 'ADMINISTRATOR'],
        ], $over));
    }

    private function schedule(StudioMedia $media, StudioAccount $account, array $options = []): StudioPost
    {
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $media->id, 'caption' => 'Grow with #anee',
            'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $account->platform, 'status' => 'scheduled',
            'options' => $options, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);

        return $post;
    }

    private function target(StudioPost $post): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->firstOrFail();
    }

    /** A post on the Page that went out 30 hours ago. */
    private function live(StudioAccount $page, string $urn): StudioPostTarget
    {
        $p = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media()->id, 'caption' => 'A Page post',
            'scheduledAt' => now('Asia/Manila')->subHours(30), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subHours(30), 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $p->id, 'accountId' => $page->id, 'platform' => 'linkedin_page', 'status' => 'published', 'externalId' => $urn,
            'externalUrl' => 'https://www.linkedin.com/feed/update/' . $urn . '/', 'publishedAt' => $p->publishedAt, 'delete_status' => 'active']);
    }

    // ------------------------------------------------------------------
    // Sign-in

    public function test_the_registry_and_the_sign_in_ask_for_the_page_permissions(): void
    {
        $this->app('linkedin_pages', 'lp-id', 'lp-secret');
        $this->assertInstanceOf(LinkedinPagesPlatform::class, StudioPlatforms::forPlatform('linkedin_page'));
        $this->assertInstanceOf(LinkedinPagesPlatform::class, StudioPlatforms::forAccount($this->page()));
        $this->assertNotInstanceOf(LinkedinPagesPlatform::class, StudioPlatforms::forPlatform('linkedin'), 'the profile stays on the member class');

        $url = StudioPlatforms::forApp('linkedin_pages')->authorizeUrl('st', self::REDIRECT);
        $this->assertStringStartsWith('https://www.linkedin.com/oauth/v2/authorization?', $url);
        $this->assertStringContainsString('client_id=lp-id', $url);
        $this->assertStringContainsString('scope=r_organization_social%20w_organization_social%20rw_organization_admin', $url);
        $this->app('linkedin', 'li-id', 'li-secret');
        $this->assertStringContainsString('scope=openid%20profile%20w_member_social', StudioPlatforms::forApp('linkedin')->authorizeUrl('st', self::REDIRECT));
    }

    public function test_sign_in_gives_one_candidate_per_page_the_member_may_post_for(): void
    {
        $this->app('linkedin_pages', 'lp-id', 'lp-secret');
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'org-token', 'expires_in' => 5184000, 'refresh_token' => 'org-refresh',
                'refresh_token_expires_in' => 31536000, 'scope' => 'r_organization_social,rw_organization_admin,w_organization_social']),
            'api.linkedin.com/rest/organizationAcls*' => Http::response(['elements' => [
                ['role' => 'ADMINISTRATOR', 'organization' => 'urn:li:organization:111', 'roleAssignee' => 'urn:li:person:abc', 'state' => 'APPROVED'],
                ['role' => 'DIRECT_SPONSORED_CONTENT_POSTER', 'organization' => 'urn:li:organization:111', 'roleAssignee' => 'urn:li:person:abc', 'state' => 'APPROVED'],
                ['role' => 'CONTENT_ADMINISTRATOR', 'organizationTarget' => 'urn:li:organization:222', 'roleAssignee' => 'urn:li:person:abc', 'state' => 'APPROVED'],
                ['role' => 'ANALYST', 'organization' => 'urn:li:organization:333', 'roleAssignee' => 'urn:li:person:abc', 'state' => 'APPROVED'],
                ['role' => 'ADMINISTRATOR', 'organization' => 'urn:li:organization:444', 'roleAssignee' => 'urn:li:person:abc', 'state' => 'REQUESTED'],
            ], 'paging' => ['count' => 100, 'start' => 0]]),
            'api.linkedin.com/rest/organizations/111' => Http::response(['id' => 111, 'localizedName' => 'anee.io', 'vanityName' => 'aneeio',
                'logoV2' => ['original' => 'urn:li:digitalmediaAsset:C4D0LOGO', 'cropped' => 'urn:li:digitalmediaAsset:C4D0LOGO']]),
            'api.linkedin.com/rest/organizations/222' => Http::response(['status' => 403, 'message' => "Viewer don't have permission to the ADMIN_ONLY VisibilityReduction"], 403),
            'api.linkedin.com/rest/organizationsLookup*' => Http::response(['results' => ['222' => ['id' => 222, 'localizedName' => 'Dragon Scale Games', 'vanityName' => 'dragon-scale-games']],
                'statuses' => ['222' => 200], 'errors' => []]),
            'api.linkedin.com/rest/images/*' => Http::response(['id' => 'urn:li:image:C4D0LOGO', 'downloadUrl' => 'https://media.licdn.com/dms/image/C4D0LOGO/logo.png', 'status' => 'AVAILABLE']),
        ]);

        $candidates = StudioPlatforms::forApp('linkedin_pages')->connect('code', self::REDIRECT);

        $this->assertCount(2, $candidates, 'the analyst role and the role still requested are left out');
        [$anee, $dsg] = $candidates;
        $this->assertSame(['linkedin_page', '111', 'anee.io', 'aneeio', 'https://www.linkedin.com/company/aneeio/', 'https://media.licdn.com/dms/image/C4D0LOGO/logo.png', 'org-token', 'org-refresh'],
            [$anee['platform'], $anee['externalId'], $anee['name'], $anee['username'], $anee['profileUrl'], $anee['avatarUrl'], $anee['accessToken'], $anee['refreshToken']]);
        $this->assertSame('ADMINISTRATOR', $anee['meta']['role']);
        $this->assertSame(['ADMINISTRATOR', 'DIRECT_SPONSORED_CONTENT_POSTER'], $anee['meta']['roles']);
        $this->assertSame(['urn:li:organization:111', 'urn:li:person:abc'], [$anee['meta']['organizationUrn'], $anee['meta']['memberUrn']]);
        $this->assertSame(60, (int) round(now('Asia/Manila')->diffInDays($anee['tokenExpiresAt'])));
        $this->assertSame(365, (int) round(now('Asia/Manila')->diffInDays($anee['refreshExpiresAt'])));
        $this->assertSame(['222', 'Dragon Scale Games', 'https://www.linkedin.com/company/dragon-scale-games/', null, 'CONTENT_ADMINISTRATOR'],
            [$dsg['externalId'], $dsg['name'], $dsg['profileUrl'], $dsg['avatarUrl'], $dsg['meta']['role']]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rest/organizationAcls') && $r['q'] === 'roleAssignee' && $r['state'] === 'APPROVED'
            && $r->hasHeader('X-Restli-Protocol-Version', '2.0.0') && $r->hasHeader('LinkedIn-Version', LinkedinPlatform::VERSION) && $r->hasHeader('Authorization', 'Bearer org-token'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rest/images/' . rawurlencode('urn:li:image:C4D0LOGO')));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/organizationsLookup?ids=List(222)'));

        $saved = StudioPlatforms::saveAccount($this->brand(), $anee, $this->admin()->id)->fresh();
        $this->assertSame(['org-token', 'org-refresh', 'linkedin_page'], [$saved->accessToken, $saved->refreshToken, $saved->platform]);
        $this->assertSame(365, (int) round(now('Asia/Manila')->diffInDays($saved->signInEndsAt())), 'the sign-in ends with the refresh token, in a year');
    }

    public function test_a_page_whose_details_cannot_be_read_is_still_offered_by_its_id(): void
    {
        $this->app('linkedin_pages');
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'org-token', 'expires_in' => 5184000]),
            'api.linkedin.com/rest/organizationAcls*' => Http::response(['elements' => [['role' => 'CONTENT_ADMIN', 'organization' => 'urn:li:organization:555', 'state' => 'APPROVED']]]),
            // the Development tier refuses every BATCH_GET
            'api.linkedin.com/rest/organizations*' => Http::response(['status' => 403, 'message' => 'Not enough permissions'], 403),
        ]);

        [$c] = StudioPlatforms::forApp('linkedin_pages')->connect('code', self::REDIRECT);

        $this->assertSame(['555', 'LinkedIn Page 555', 'https://www.linkedin.com/company/555/', null, null],
            [$c['externalId'], $c['name'], $c['profileUrl'], $c['refreshToken'], $c['refreshExpiresAt']]);
    }

    public function test_a_member_who_is_not_a_page_admin_is_told_what_to_do(): void
    {
        $this->app('linkedin_pages');
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'org-token', 'expires_in' => 5184000]),
            'api.linkedin.com/rest/organizationAcls*' => Http::response(['elements' => [['role' => 'ANALYST', 'organization' => 'urn:li:organization:333', 'state' => 'APPROVED']]]),
        ]);

        try {
            StudioPlatforms::forApp('linkedin_pages')->connect('code', self::REDIRECT);
            $this->fail('connected without a Page role that can post');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is not an admin of a LinkedIn Page', $e->getMessage());
            $this->assertStringContainsString('analyst', $e->getMessage());
            $this->assertStringContainsString('Manage admins', $e->getMessage());
        }
    }

    public function test_an_app_without_the_community_management_api_says_so(): void
    {
        $this->app('linkedin_pages');
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'org-token', 'expires_in' => 5184000]),
            'api.linkedin.com/rest/organizationAcls*' => Http::response(['status' => 403, 'serviceErrorCode' => 100, 'message' => 'Not enough permissions to access: organizationAcls.FINDER-roleAssignee'], 403),
        ]);

        $this->expectExceptionMessage('must have the Community Management API');
        StudioPlatforms::forApp('linkedin_pages')->connect('code', self::REDIRECT);
    }

    // ------------------------------------------------------------------
    // Posting

    public function test_a_photo_goes_out_as_the_page(): void
    {
        $page = $this->page();
        $post = $this->schedule($this->media('image', 600), $page, ['title' => 'Our new course']);
        Http::fake([
            'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/img', 'image' => 'urn:li:image:D1']]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:9']),
        ]);

        StudioPublisher::publishDue();

        $target = $this->target($post);
        $this->assertSame(['published', 'urn:li:share:9', 'https://www.linkedin.com/feed/update/urn:li:share:9/'], [$target->status, $target->externalId, $target->externalUrl]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'images?action=initializeUpload') && data_get($r->data(), 'initializeUploadRequest.owner') === 'urn:li:organization:111');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['author'] === 'urn:li:organization:111'
            && $r['commentary'] === 'Grow with {hashtag|\\#|anee}' && $r['content']['media'] === ['title' => 'Our new course', 'id' => 'urn:li:image:D1']
            && $r['visibility'] === 'PUBLIC' && $r['lifecycleState'] === 'PUBLISHED' && $r->hasHeader('Authorization', 'Bearer page-token'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'urn:li:person:'));
    }

    public function test_a_video_is_uploaded_for_the_page_and_posted_once_processed(): void
    {
        $page = $this->page();
        $post = $this->schedule($this->media('video', 2500), $page);
        Http::fake([
            'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
                'video' => 'urn:li:video:C5', 'uploadToken' => 'tok',
                'uploadInstructions' => [
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part1', 'firstByte' => 0, 'lastByte' => 999],
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part2', 'firstByte' => 1000, 'lastByte' => 2499],
                ],
            ]]),
            'www.linkedin.com/dms-uploads/*' => fn (Request $r) => Http::response('', 200, ['etag' => str_ends_with($r->url(), 'part1') ? 'etag-1' : 'etag-2']),
            'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
            'api.linkedin.com/rest/videos/*' => Http::sequence()->push(['status' => 'PROCESSING', 'id' => 'urn:li:video:C5'])->push(['status' => 'AVAILABLE', 'id' => 'urn:li:video:C5']),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:ugcPost:42']),
        ]);

        StudioPublisher::publishDue();
        $target = $this->target($post);
        $this->assertSame(['processing', 'urn:li:organization:111'], [$target->status, $target->processing['author']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'videos?action=initializeUpload') && data_get($r->data(), 'initializeUploadRequest.owner') === 'urn:li:organization:111'
            && data_get($r->data(), 'initializeUploadRequest.fileSizeBytes') === 2500);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'part2') && strlen($r->body()) === 1500 && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'finalizeUpload') && data_get($r->data(), 'finalizeUploadRequest.uploadedPartIds') === ['etag-1', 'etag-2']);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $this->target($post)->status);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $target = $this->target($post);
        $this->assertSame(['published', 'urn:li:ugcPost:42'], [$target->status, $target->externalId]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['author'] === 'urn:li:organization:111' && $r['content']['media']['id'] === 'urn:li:video:C5');
    }

    public function test_errors_say_whether_to_reconnect_retry_or_fix_the_page_role(): void
    {
        $page = $this->page();
        $media = $this->media('image', 600);
        $p = $this->schedule($media, $page);
        $t = $this->target($p);
        $platform = StudioPlatforms::forAccount($page);

        $status = 0;
        Http::fake(['api.linkedin.com/*' => function () use (&$status) {
            return Http::response(['status' => $status, 'message' => $status === 429 ? 'Too many requests' : ($status === 503 ? 'Service down' : 'Refused')], $status);
        }]);
        foreach ([[401, StudioPlatform::SIGNED_OUT, 'reconnect the account'], [429, StudioPlatform::RETRY, 'Too many'], [503, StudioPlatform::RETRY, 'down'],
            [403, 0, 'Super admin or Content admin']] as [$status, $kind, $words]) {
            try {
                $platform->publish($t, $media);
                $this->fail('published through a ' . $status);
            } catch (RuntimeException $e) {
                $this->assertSame($kind, $e->getCode(), 'status ' . $status);
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
    }

    public function test_a_refused_token_marks_the_page_expired(): void
    {
        $page = $this->page();
        $post = $this->schedule($this->media('image', 600), $page);
        Http::fake(['api.linkedin.com/rest/images*' => Http::response(['message' => 'Invalid access token', 'status' => 401], 401)]);

        StudioPublisher::publishDue();

        $this->assertSame('failed', $this->target($post)->status);
        $this->assertSame('expired', $page->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Renewing the sign-in

    public function test_the_token_is_renewed_with_the_refresh_token_before_it_runs_out(): void
    {
        $this->app('linkedin_pages', 'lp-id', 'lp-secret');
        $page = $this->page(['refreshToken' => 'org-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addDays(2), 'refreshExpiresAt' => now('Asia/Manila')->addDays(300)]);
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'org-token-2', 'expires_in' => 5184000,
            'refresh_token' => 'org-refresh', 'refresh_token_expires_in' => 25920000])]);

        StudioPlatforms::forAccount($page)->refreshIfNeeded($page);

        $page = $page->fresh();
        $this->assertSame(['org-token-2', 'org-refresh', 'connected'], [$page->accessToken, $page->refreshToken, $page->status]);
        $this->assertSame(60, (int) round(now('Asia/Manila')->diffInDays($page->tokenExpiresAt)));
        $this->assertSame(300, (int) round(now('Asia/Manila')->diffInDays($page->refreshExpiresAt)), 'the refresh token keeps its first end date');
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'org-refresh' && $r['client_id'] === 'lp-id' && $r['client_secret'] === 'lp-secret');
    }

    public function test_a_token_far_from_running_out_is_left_alone(): void
    {
        $this->app('linkedin_pages');
        $page = $this->page(['refreshToken' => 'org-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addDays(20), 'refreshExpiresAt' => now('Asia/Manila')->addDays(300)]);
        Http::fake();

        StudioPlatforms::forAccount($page)->refreshIfNeeded($page);

        Http::assertNothingSent();
        $this->assertSame('page-token', $page->fresh()->accessToken);
    }

    public function test_a_refused_renewal_ends_the_sign_in(): void
    {
        $this->app('linkedin_pages');
        $page = $this->page(['refreshToken' => 'org-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addDay(), 'refreshExpiresAt' => now('Asia/Manila')->addDays(300)]);
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => 'invalid_request',
            'error_description' => 'The provided authorization grant or refresh token is invalid, expired or revoked'], 400)]);

        try {
            StudioPlatforms::forAccount($page)->refreshIfNeeded($page);
            $this->fail('renewed with a refused refresh token');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('invalid, expired or revoked', $e->getMessage());
            $this->assertStringContainsString('Reconnect the Page', $e->getMessage());
        }
        $this->assertSame('expired', $page->fresh()->status);
    }

    public function test_linkedin_being_busy_does_not_end_a_sign_in_that_still_works(): void
    {
        $this->app('linkedin_pages');
        $page = $this->page(['refreshToken' => 'org-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addDay(), 'refreshExpiresAt' => now('Asia/Manila')->addDays(300)]);
        Http::fake(['www.linkedin.com/oauth/v2/accessToken' => Http::response('busy', 503)]);

        StudioPlatforms::forAccount($page)->refreshIfNeeded($page);

        $this->assertSame(['connected', 'page-token'], [$page->fresh()->status, $page->fresh()->accessToken]);
    }

    public function test_without_a_refresh_token_a_running_out_sign_in_is_expired(): void
    {
        $page = $this->page(['tokenExpiresAt' => now('Asia/Manila')->addMinutes(5)]);
        Http::fake();

        try {
            StudioPlatforms::forAccount($page)->refreshIfNeeded($page);
            $this->fail('kept a sign-in that runs out');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('60 days', $e->getMessage());
        }
        $this->assertSame('expired', $page->fresh()->status);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Numbers

    public function test_page_growth_reads_followers_and_the_last_full_days_numbers(): void
    {
        $page = $this->page();
        Http::fake([
            'api.linkedin.com/rest/networkSizes/*' => Http::response(['firstDegreeSize' => 1520]),
            'api.linkedin.com/rest/organizationalEntityShareStatistics*' => Http::response(['elements' => [[
                'timeRange' => ['start' => 1, 'end' => 2],
                'totalShareStatistics' => ['impressionCount' => 4100, 'uniqueImpressionsCount' => 2300, 'clickCount' => 40, 'likeCount' => 25, 'commentCount' => 6, 'shareCount' => 3, 'engagement' => 0.018],
                'organizationalEntity' => 'urn:li:organization:111',
            ]]]),
        ]);

        $row = StudioAccountStats::snapshot($page);

        $this->assertInstanceOf(StudioAccountStat::class, $row);
        // 10:00 in Manila is 02:00 UTC: the last full UTC day is the 24th
        $this->assertSame([1520, '2026-11-24', 4100, 2300, 74, null], [$row->followers, $row->insightsDate->toDateString(), $row->dayViews, $row->dayReach, $row->dayEngagements, $row->note]);
        $start = Carbon::parse('2026-11-24 00:00:00', 'UTC')->getTimestamp() * 1000;
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rest/networkSizes/urn%3Ali%3Aorganization%3A111') && $r['edgeType'] === 'COMPANY_FOLLOWED_BY_MEMBER');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'organizationalEntity=urn%3Ali%3Aorganization%3A111')
            && str_contains($r->url(), '&timeIntervals=(timeRange:(start:' . $start . ',end:' . ($start + 86400000) . '),timeGranularityType:DAY)'));
    }

    public function test_without_the_admin_role_the_numbers_are_left_out_with_a_note(): void
    {
        $page = $this->page(['meta' => ['role' => 'CONTENT_ADMINISTRATOR']]);
        Http::fake(['api.linkedin.com/*' => Http::response(['status' => 403, 'message' => 'Not enough permissions'], 403)]);

        [$values, $note] = StudioPlatforms::forAccount($page)->accountStats($page);

        $this->assertSame([], $values);
        $this->assertStringContainsString('Super admin', $note);
        $target = $this->live($page, 'urn:li:share:77');
        [$metrics, $why] = StudioPlatforms::forAccount($page)->postMetrics($target);
        $this->assertSame([], $metrics);
        $this->assertStringContainsString('Super admin', $why);
    }

    public function test_a_sign_in_that_ended_or_linkedin_being_busy_is_an_error_not_a_note(): void
    {
        $page = $this->page();
        $platform = StudioPlatforms::forAccount($page);
        $status = 401;
        Http::fake(['api.linkedin.com/*' => function () use (&$status) {
            return Http::response(['status' => $status, 'message' => $status === 401 ? 'Invalid access token' : 'Too many requests'], $status);
        }]);
        try {
            $platform->accountStats($page);
            $this->fail('read numbers with a refused token');
        } catch (RuntimeException $e) {
            $this->assertSame(StudioPlatform::SIGNED_OUT, $e->getCode());
        }

        $status = 429;
        try {
            $platform->postMetrics($this->live($page, 'urn:li:share:78'));
            $this->fail('read numbers while LinkedIn was busy');
        } catch (RuntimeException $e) {
            $this->assertSame(StudioPlatform::RETRY, $e->getCode());
        }
    }

    public function test_results_read_each_posts_share_statistics(): void
    {
        $page = $this->page();
        $share = $this->live($page, 'urn:li:share:9');
        $ugc = $this->live($page, 'urn:li:ugcPost:42');
        $quiet = $this->live($page, 'urn:li:share:10');
        Http::fake(['api.linkedin.com/rest/organizationalEntityShareStatistics*' => function (Request $r) {
            if (str_contains($r->url(), 'shares=List(urn%3Ali%3Ashare%3A9)')) {
                return Http::response(['elements' => [['organizationalEntity' => 'urn:li:organization:111', 'share' => 'urn:li:share:9',
                    'totalShareStatistics' => ['impressionCount' => 5287, 'uniqueImpressionsCount' => 3100, 'clickCount' => 78, 'likeCount' => 14, 'commentCount' => 24, 'shareCount' => 5]]]]);
            }
            if (str_contains($r->url(), 'ugcPosts=List(urn%3Ali%3AugcPost%3A42)')) {
                return Http::response(['elements' => [['organizationalEntity' => 'urn:li:organization:111', 'ugcPost' => 'urn:li:ugcPost:42',
                    'totalShareStatistics' => ['impressionCount' => 900, 'clickCount' => 1, 'likeCount' => 9, 'commentCount' => 2, 'shareCount' => 0]]]]);
            }

            // a post nobody has seen yet is left out
            return Http::response(['elements' => []]);
        }]);

        StudioInsights::refresh($share);
        StudioInsights::refresh($ugc);
        StudioInsights::refresh($quiet);

        $this->assertSame(['views' => 5287, 'reach' => 3100, 'likes' => 14, 'comments' => 24, 'shares' => 5], $share->fresh()->metrics);
        $this->assertSame('78 clicks on the post (LinkedIn).', $share->fresh()->metricsNote);
        $this->assertSame(['views' => 900, 'likes' => 9, 'comments' => 2, 'shares' => 0], $ugc->fresh()->metrics);
        $this->assertSame('1 click on the post (LinkedIn).', $ugc->fresh()->metricsNote);
        $this->assertSame(['views' => 0, 'likes' => 0, 'comments' => 0, 'shares' => 0], $quiet->fresh()->metrics);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'organizationalEntity=urn%3Ali%3Aorganization%3A111&shares=List('));
    }
}
