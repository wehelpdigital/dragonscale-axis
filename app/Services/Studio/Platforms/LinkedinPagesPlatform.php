<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioPostTarget;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A company's own LinkedIn Page (2026-12-09), through a second LinkedIn
 * developer app that has the Community Management API (LinkedIn vets it, and
 * it must be the only product on that app). Posts, photos and videos go out
 * exactly like LinkedinPlatform's member posts, with the Page
 * (urn:li:organization:<id>) as author and owner.
 *
 * One sign-in lists every Page the signed-in member may post for (an
 * approved ADMINISTRATOR, CONTENT_ADMINISTRATOR or
 * DIRECT_SPONSORED_CONTENT_POSTER role): one candidate per Page, and the
 * admin ticks the company's own.
 *
 * The access token lasts 60 days. An approved Community Management app also
 * gets a refresh token (a year, counted from the first sign-in, not renewed
 * by refreshing): the access token is renewed with it before it runs out,
 * and the Page has to be connected again when the year is up.
 *
 * Numbers (checked against LinkedIn's docs, version 202611, on 2026-12-09):
 *   Page growth  followers (networkSizes, COMPANY_FOLLOWED_BY_MEMBER); the
 *                day's impressions, unique impressions and clicks + likes +
 *                comments + shares of the Page's posts
 *                (organizationalEntityShareStatistics, DAY), for the last
 *                full UTC day (LinkedIn counts days in UTC)
 *   Results      a post's impressions (views), unique impressions (reach),
 *                likes, comments, shares; clicks in the note
 * Both statistics calls need rw_organization_admin and the ADMINISTRATOR
 * role; without them the numbers are left out with a note.
 *
 * Development tier (until LinkedIn upgrades the app to Standard): 500 calls
 * a day for the app, 100 per member, and no BATCH_GET calls at all, so Pages
 * are read one by one.
 *
 * Target options: `title` (the video or photo's title on the post).
 */
class LinkedinPagesPlatform extends LinkedinPlatform implements ReadsAccountStats, ReadsPostMetrics
{
    /**
     * Community Management API permissions: post as the Page, read its posts,
     * list the member's Page roles and read the Page's statistics.
     */
    public const PAGE_SCOPES = 'r_organization_social w_organization_social rw_organization_admin';

    /** The Page roles that may post (LinkedIn's Posts API; it writes CONTENT_ADMIN, its role list CONTENT_ADMINISTRATOR). */
    public const POSTING_ROLES = ['ADMINISTRATOR', 'CONTENT_ADMINISTRATOR', 'CONTENT_ADMIN', 'DIRECT_SPONSORED_CONTENT_POSTER'];

    /** Renew the access token when it has fewer than this many days left (the refresh token does not change). */
    public const RENEW_DAYS = 3;

    /** Pages of 100 roles read at most. */
    private const ROLE_PAGES = 5;

    public function __construct(string $app = 'linkedin_pages')
    {
        parent::__construct($app);
    }

    public function scopes(): string
    {
        return self::PAGE_SCOPES;
    }

    protected function owner(StudioAccount $a): string
    {
        return self::orgUrn((string) $a->externalId);
    }

    protected function place(): string
    {
        return 'Page';
    }

    public static function orgUrn(string $id): string
    {
        return str_starts_with($id, 'urn:li:') ? $id : 'urn:li:organization:' . $id;
    }

    // ------------------------------------------------------------------
    // Sign-in

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $res = $this->exchangeCode($code, $redirect);
        $token = (string) $res->json('access_token');
        $refresh = (string) $res->json('refresh_token', '');
        $scopes = (string) $res->json('scope', self::PAGE_SCOPES);

        [$pages, $otherRoles, $member] = $this->pageRoles($token);
        if ($pages === []) {
            throw new RuntimeException('The LinkedIn account that signed in is not an admin of a LinkedIn Page'
                . ($otherRoles !== [] ? ' (it only has the ' . implode(', ', array_map(fn ($r) => strtolower(str_replace('_', ' ', $r)), $otherRoles)) . ' role, which cannot post)' : '')
                . '. On LinkedIn, open the company Page > Admin tools > Manage admins and make that account a Super admin or Content admin'
                . ' (or sign out of LinkedIn and sign in as someone who is), then press Connect again.');
        }

        $out = [];
        foreach ($pages as $id => $roles) {
            $org = $this->organization($token, (string) $id);
            $vanity = trim((string) ($org['vanityName'] ?? ''));
            $name = trim((string) (($org['localizedName'] ?? '') ?: data_get($org, 'name.localized.en_US', '')));
            $out[] = $this->candidate('linkedin_page', [
                'externalId' => (string) $id,
                'name' => $name !== '' ? $name : 'LinkedIn Page ' . $id,
                'username' => $vanity !== '' ? $vanity : null,
                'avatarUrl' => $this->logoUrl($token, $org),
                'profileUrl' => 'https://www.linkedin.com/company/' . ($vanity !== '' ? rawurlencode($vanity) : $id) . '/',
                'accessToken' => $token,
                'refreshToken' => $refresh !== '' ? $refresh : null,
                'tokenExpiresAt' => self::expiresIn(max(3600, (int) $res->json('expires_in', 5184000))),
                'refreshExpiresAt' => $refresh !== '' ? self::expiresIn($res->json('refresh_token_expires_in')) : null,
                'scopes' => $scopes,
                'meta' => array_filter([
                    'role' => self::bestRole($roles),
                    'roles' => array_values($roles),
                    'organizationUrn' => self::orgUrn((string) $id),
                    'memberUrn' => $member,
                ]),
            ]);
        }

        return $out;
    }

    /**
     * The Pages the member may post for, {organization id: [roles]}, the
     * approved roles that cannot post, and the member's urn.
     *
     * @return array{0: array<string, list<string>>, 1: list<string>, 2: ?string}
     */
    private function pageRoles(string $token): array
    {
        $pages = [];
        $other = [];
        $member = null;
        for ($round = 0, $start = 0; $round < self::ROLE_PAGES; $round++) {
            $res = $this->rest($token)->get(self::API . '/rest/organizationAcls', ['q' => 'roleAssignee', 'state' => 'APPROVED', 'count' => 100, 'start' => $start]);
            if (! $res->successful()) {
                throw $this->linkedinError($res, 'LinkedIn did not list the Pages you manage');
            }
            $rows = (array) $res->json('elements', []);
            foreach ($rows as $row) {
                $role = strtoupper((string) data_get($row, 'role', ''));
                $state = strtoupper((string) data_get($row, 'state', 'APPROVED'));
                $org = (string) (data_get($row, 'organization') ?: data_get($row, 'organizationTarget') ?: '');
                $member = $member ?? (data_get($row, 'roleAssignee') ?: null);
                if ($state !== 'APPROVED' || ! preg_match('/^urn:li:organization(?:Brand)?:(\d+)$/', $org, $m)) {
                    continue;
                }
                if (! in_array($role, self::POSTING_ROLES, true)) {
                    $other[$role] = $role;

                    continue;
                }
                $pages[$m[1]][$role] = $role;
            }
            if (count($rows) < 100) {
                break;
            }
            $start += 100;
        }

        return [array_map('array_values', $pages), array_values($other), $member ? (string) $member : null];
    }

    private static function bestRole(array $roles): string
    {
        foreach (self::POSTING_ROLES as $role) {
            if (in_array($role, $roles, true)) {
                return $role;
            }
        }

        return (string) reset($roles);
    }

    /**
     * The Page's name, vanity name and logo: one GET (allowed for its
     * administrators), else the lookup that any member may use (a BATCH_GET:
     * refused in the Development tier). Nothing when both say no.
     */
    private function organization(string $token, string $id): array
    {
        try {
            $res = $this->rest($token)->get(self::API . '/rest/organizations/' . $id);
            if ($res->successful()) {
                return (array) $res->json();
            }
            $res = $this->rest($token)->get(self::API . '/rest/organizationsLookup?ids=List(' . $id . ')');
            if ($res->successful()) {
                return (array) $res->json('results.' . $id, []);
            }
        } catch (ConnectionException $e) {
            // the Page still connects, named by its id
        }

        return [];
    }

    /** A link to the Page's logo (logoV2 holds a digitalmediaAsset urn; the Images API turns it into a link). */
    private function logoUrl(string $token, array $org): ?string
    {
        $asset = (string) (data_get($org, 'logoV2.cropped') ?: data_get($org, 'logoV2.original') ?: '');
        if (! preg_match('/^urn:li:(?:digitalmediaAsset|image):(.+)$/', $asset, $m)) {
            return null;
        }
        try {
            $res = $this->rest($token)->get(self::API . '/rest/images/' . rawurlencode('urn:li:image:' . $m[1]));
        } catch (ConnectionException $e) {
            return null;
        }
        $url = (string) $res->json('downloadUrl', '');

        return $res->successful() && str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * With a refresh token: a new access token when this one has fewer than
     * RENEW_DAYS days left. Without one (or when the year is up): the sign-in
     * has to be done again, like a member's.
     */
    public function refreshIfNeeded(StudioAccount $a): void
    {
        $refresh = (string) $a->refreshToken;
        if ($refresh === '') {
            if ($a->tokenExpiring(10)) {
                $this->signInEnded($a, 'The LinkedIn Page sign-in ran out (LinkedIn makes it last 60 days). Reconnect the Page in Studio > Settings, then retry.');
            }

            return;
        }
        if (! $a->tokenExpiring(self::RENEW_DAYS * 24 * 60)) {
            return;
        }
        if ($a->refreshExpiresAt && $a->refreshExpiresAt->lte(self::now()->addMinutes(10))) {
            if ($a->tokenExpiring(10)) {
                $this->signInEnded($a, 'The LinkedIn Page sign-in ran out (LinkedIn lets it be renewed for a year). Reconnect the Page in Studio > Settings, then retry.');
            }

            return;
        }

        $this->requireConfigured();
        try {
            $res = $this->http()->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refresh,
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
            ]);
        } catch (ConnectionException $e) {
            if ($a->tokenExpiring(10)) {
                throw new RuntimeException('Could not reach LinkedIn to renew the Page sign-in; trying again shortly.', self::RETRY);
            }

            return;
        }
        if ($res->successful() && $res->json('access_token')) {
            $newRefresh = (string) $res->json('refresh_token', '');
            $fields = [
                'accessToken' => (string) $res->json('access_token'),
                'tokenExpiresAt' => self::expiresIn(max(3600, (int) $res->json('expires_in', 5184000))),
            ];
            if ($newRefresh !== '') {
                $fields['refreshToken'] = $newRefresh;
                if ($res->json('refresh_token_expires_in')) {
                    $fields['refreshExpiresAt'] = self::expiresIn($res->json('refresh_token_expires_in'));
                }
            }
            $this->saveTokens($a, $fields);

            return;
        }
        if ($res->status() >= 500 || $res->status() === 429) {
            if ($a->tokenExpiring(10)) {
                throw $this->linkedinError($res, 'LinkedIn could not renew the Page sign-in just now');
            }

            return;
        }
        $said = (string) ($res->json('error_description') ?: $res->json('message') ?: (is_string($res->json('error')) ? $res->json('error') : ''));
        $this->signInEnded($a, 'LinkedIn would not renew the Page sign-in (' . $res->status() . ($said !== '' ? ': ' . $said : '')
            . '). Reconnect the Page in Studio > Settings, then retry.');
    }

    protected function refusalHint(Response $res): string
    {
        if ($res->status() === 403) {
            return ' LinkedIn did not let the account that signed in act for this Page: it must still be a Super admin or Content admin of the Page,'
                . ' and the LinkedIn Pages app must have the Community Management API. Fix that, then reconnect the Page in Studio > Settings.';
        }

        return '';
    }

    // ------------------------------------------------------------------
    // Numbers

    public function accountStats(StudioAccount $a): array
    {
        $token = $this->token($a);
        $org = self::orgUrn((string) $a->externalId);
        $values = [];
        $notes = [];

        $size = $this->rest($token)->get(self::API . '/rest/networkSizes/' . rawurlencode($org), ['edgeType' => 'COMPANY_FOLLOWED_BY_MEMBER']);
        if ($size->successful()) {
            $values['followers'] = self::count($size->json('firstDegreeSize'));
        } elseif ($this->onlyRefused($size)) {
            $notes[] = 'LinkedIn would not give the follower count (' . $size->status() . ')';
        } else {
            throw $this->linkedinError($size, 'LinkedIn did not give the Page\'s followers');
        }

        // LinkedIn counts days in UTC: the last full one
        $day = Carbon::now('UTC')->startOfDay()->subDay();
        $start = $day->getTimestamp() * 1000;
        $end = $day->copy()->addDay()->getTimestamp() * 1000;
        $stats = $this->rest($token)->get(self::API . '/rest/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity=' . rawurlencode($org)
            . '&timeIntervals=(timeRange:(start:' . $start . ',end:' . $end . '),timeGranularityType:DAY)');
        if ($stats->successful()) {
            $s = (array) $stats->json('elements.0.totalShareStatistics', []);
            $values += [
                'insightsDate' => $day->toDateString(),
                'dayViews' => self::count($s['impressionCount'] ?? 0),
                'dayReach' => self::count($s['uniqueImpressionsCount'] ?? $s['uniqueImpressionsCounts'] ?? null),
                'dayEngagements' => self::count((int) ($s['clickCount'] ?? 0) + max(0, (int) ($s['likeCount'] ?? 0)) + (int) ($s['commentCount'] ?? 0) + (int) ($s['shareCount'] ?? 0)),
            ];
        } elseif ($this->onlyRefused($stats)) {
            $notes[] = 'LinkedIn would not give the day\'s impressions (' . $stats->status() . ')';
        } else {
            throw $this->linkedinError($stats, 'LinkedIn did not give the Page\'s daily numbers');
        }

        $values = array_filter($values, fn ($v) => $v !== null);
        $note = $notes === [] ? null : implode('; ', $notes)
            . '. LinkedIn gives Page numbers only to a Super admin of the Page with the Community Management API: reconnect the Page as its Super admin.';

        return [$values, $note];
    }

    public function postMetrics(StudioPostTarget $t): array
    {
        $a = $t->account;
        $urn = trim((string) $t->externalId);
        if (! preg_match('/^urn:li:(share|ugcPost):\d+$/', $urn, $m)) {
            return [[], 'LinkedIn gave no post id the Studio can read numbers for.'];
        }
        $token = $this->token($a);
        $org = self::orgUrn((string) $a->externalId);
        $param = $m[1] === 'share' ? 'shares' : 'ugcPosts';

        $res = $this->rest($token)->get(self::API . '/rest/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity=' . rawurlencode($org)
            . '&' . $param . '=List(' . rawurlencode($urn) . ')');
        if (! $res->successful()) {
            if ($this->onlyRefused($res)) {
                return [[], 'LinkedIn would not give this post\'s numbers (' . $res->status() . '). It gives them only to a Super admin of the Page with the Community Management API: reconnect the Page as its Super admin.'];
            }
            throw $this->linkedinError($res, 'LinkedIn did not give the post\'s numbers');
        }
        $s = [];
        foreach ((array) $res->json('elements', []) as $row) {
            if ((string) (data_get($row, 'share') ?: data_get($row, 'ugcPost') ?: $urn) === $urn) {
                $s = (array) data_get($row, 'totalShareStatistics', []);

                break;
            }
        }
        // LinkedIn leaves out a post nobody has seen or touched yet: all zeros
        $metrics = array_filter([
            'views' => self::count($s['impressionCount'] ?? 0),
            'reach' => self::count($s['uniqueImpressionsCount'] ?? null),
            'likes' => self::count($s['likeCount'] ?? 0),
            'comments' => self::count($s['commentCount'] ?? 0),
            'shares' => self::count($s['shareCount'] ?? 0),
        ], fn ($v) => $v !== null);
        $clicks = (int) ($s['clickCount'] ?? 0);

        return [$metrics, $clicks > 0 ? number_format($clicks) . ' click' . ($clicks === 1 ? '' : 's') . ' on the post (LinkedIn).' : null];
    }

    /** A refusal of the permission or the role (403), not a sign-in that ended (401) or LinkedIn being busy. */
    private function onlyRefused(Response $res): bool
    {
        return $res->status() === 403;
    }

    private static function count($v): ?int
    {
        return is_numeric($v) ? max(0, (int) $v) : null;
    }
}
