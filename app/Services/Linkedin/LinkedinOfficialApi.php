<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinPost;
use App\Models\LinkedinSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * LinkedIn's official API, used only to publish the admin's posts:
 * "Sign In with LinkedIn using OpenID Connect" (who they are) and
 * "Share on LinkedIn" (w_member_social), both self-serve products of a
 * developer app at https://www.linkedin.com/developers/apps.
 *
 * The access token lasts 60 days and cannot be refreshed by a self-serve app,
 * so the Settings page asks to reconnect when it runs low.
 */
class LinkedinOfficialApi
{
    public const AUTHORIZE_URL = 'https://www.linkedin.com/oauth/v2/authorization';

    public const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';

    public const API = 'https://api.linkedin.com';

    public const SCOPES = 'openid profile w_member_social';

    private const TIMEOUT = 45;

    public function __construct(private LinkedinSetting $s)
    {
    }

    public function authorizeUrl(string $state, string $redirect): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => (string) $this->s->liClientId,
            'redirect_uri' => $redirect,
            'state' => $state,
            'scope' => self::SCOPES,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Trades the code LinkedIn sent back for a token, and reads who signed in. */
    public function connect(string $code, string $redirect): void
    {
        $res = Http::asForm()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirect,
            'client_id' => (string) $this->s->liClientId,
            'client_secret' => (string) $this->s->liClientSecret,
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw new RuntimeException('LinkedIn did not give a token: ' . $this->problem($res));
        }
        $token = (string) $res->json('access_token');
        $expires = max(3600, (int) $res->json('expires_in', 5184000));

        $me = Http::withToken($token)->timeout(self::TIMEOUT)->get(self::API . '/v2/userinfo');
        if (! $me->successful() || ! $me->json('sub')) {
            throw new RuntimeException('LinkedIn did not say who signed in: ' . $this->problem($me));
        }

        $this->s->forceFill([
            'liAccessToken' => $token,
            'liTokenExpiresAt' => LinkedinSetting::now()->addSeconds($expires),
            'liMemberId' => (string) $me->json('sub'),
            'liMemberName' => mb_substr((string) ($me->json('name') ?: trim($me->json('given_name') . ' ' . $me->json('family_name'))), 0, 150),
            'liConnectedAt' => LinkedinSetting::now(),
        ])->save();
    }

    public function disconnect(): void
    {
        $this->s->forceFill(['liAccessToken' => null, 'liTokenExpiresAt' => null, 'liMemberId' => null, 'liMemberName' => null, 'liConnectedAt' => null])->save();
    }

    /** Publishes one post; returns its urn (urn:li:share:... or urn:li:ugcPost:...). */
    public function publish(LinkedinPost $post): string
    {
        if (! $this->s->officialConnected()) {
            throw new RuntimeException('LinkedIn is not connected for posting (or the 60-day sign-in ran out). Connect it again in LinkedIn > Settings.');
        }
        $author = 'urn:li:person:' . $this->s->liMemberId;
        $body = [
            'author' => $author,
            'commentary' => self::littleText((string) $post->body),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ];

        $images = [];
        foreach (array_slice((array) $post->media, 0, LinkedinPost::MAX_IMAGES) as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path === '' || ! Storage::disk('public')->exists($path)) {
                throw new RuntimeException('A picture of this post is missing from storage: ' . ($file['name'] ?? $path));
            }
            $images[] = ['id' => $this->uploadImage($author, (string) Storage::disk('public')->get($path), (string) ($file['mime'] ?? 'image/jpeg')), 'altText' => ''];
        }
        if (count($images) === 1) {
            $body['content'] = ['media' => $images[0]];
        } elseif (count($images) > 1) {
            $body['content'] = ['multiImage' => ['images' => $images]];
        }

        $res = $this->rest()->post(self::API . '/rest/posts', $body);
        if ($res->status() !== 201 && ! $res->successful()) {
            // Code 1: LinkedIn's side was down or busy, worth another try.
            throw new RuntimeException('LinkedIn refused the post: ' . $this->problem($res), ($res->status() >= 500 || $res->status() === 429) ? 1 : 0);
        }
        $urn = (string) ($res->header('x-restli-id') ?: $res->header('x-linkedin-id') ?: $res->json('id'));
        if ($urn === '') {
            throw new RuntimeException('LinkedIn accepted the post but did not say its id.');
        }

        return $urn;
    }

    /** Uploads a picture for a post; returns its urn:li:image. */
    private function uploadImage(string $owner, string $bytes, string $mime): string
    {
        $init = $this->rest()->post(self::API . '/rest/images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $owner]]);
        $upload = (string) $init->json('value.uploadUrl');
        $image = (string) $init->json('value.image');
        if (! $init->successful() || $upload === '' || $image === '') {
            throw new RuntimeException('LinkedIn would not take a picture: ' . $this->problem($init));
        }
        $put = Http::withToken((string) $this->s->liAccessToken)->timeout(120)->withBody($bytes, $mime)->put($upload);
        if (! $put->successful()) {
            throw new RuntimeException('A picture failed to upload to LinkedIn: ' . $this->problem($put));
        }

        return $image;
    }

    private function rest()
    {
        return Http::withToken((string) $this->s->liAccessToken)
            ->withHeaders(['LinkedIn-Version' => (string) ($this->s->liApiVersion ?: '202608'), 'X-Restli-Protocol-Version' => '2.0.0'])
            ->acceptJson()->asJson()->timeout(self::TIMEOUT);
    }

    private function problem(Response $res): string
    {
        $message = (string) ($res->json('message') ?: $res->json('error_description') ?: $res->json('error') ?: mb_substr((string) $res->body(), 0, 200));
        if (str_contains($message, 'NONEXISTENT_VERSION') || str_contains($message, 'VERSION_MISSING')) {
            $message .= ' (change "LinkedIn API version" in Settings to a month from the past year, e.g. ' . LinkedinSetting::now()->subMonths(3)->format('Ym') . ')';
        }

        return $res->status() . ($message !== '' ? ' ' . $message : '');
    }

    /**
     * LinkedIn's "little text format": these characters must be escaped or the
     * post is cut short there. Hashtags become LinkedIn hashtags.
     */
    public static function littleText(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $escaped = preg_replace('/([\\\\|{}@\[\]()<>#*_~])/u', '\\\\$1', $text);

        return (string) preg_replace_callback('/(^|[\s(])\\\\#([\p{L}\p{N}_]+)/u', fn ($m) => $m[1] . '{hashtag|\\#|' . $m[2] . '}', (string) $escaped);
    }

    // ------------------------------------------------------------------

    /**
     * Publishes every scheduled post whose time has come (linkedin:run, every
     * minute). A post is claimed with one conditional update, so two runs
     * can never publish it twice. Returns how many went out.
     */
    public static function publishDue(): int
    {
        $now = LinkedinSetting::now();
        $sent = 0;

        // A post left "publishing" for 15 minutes: the run died mid-way. Nobody knows if it went out.
        LinkedinPost::active()->where('status', 'publishing')->where('updated_at', '<', $now->copy()->subMinutes(15))
            ->update(['status' => 'failed', 'lastError' => 'Publishing stopped half-way; check LinkedIn before trying again.']);

        $due = LinkedinPost::active()->where('status', 'scheduled')->where('scheduledAt', '<=', $now)->orderBy('scheduledAt')->limit(10)->get();
        foreach ($due as $post) {
            $claimed = LinkedinPost::where('id', $post->id)->where('status', 'scheduled')->update(['status' => 'publishing', 'updated_at' => $now]);
            if ($claimed !== 1) {
                continue;
            }
            $post->refresh();
            if (self::publishOne($post)) {
                $sent++;
            }
        }

        return $sent;
    }

    /** Publishes a post now (claimed by the caller); true when it went out. */
    public static function publishOne(LinkedinPost $post): bool
    {
        $settings = LinkedinSetting::active()->forUser($post->usersId)->first();
        $now = LinkedinSetting::now();
        try {
            if (! $settings) {
                throw new RuntimeException('The LinkedIn settings are missing.');
            }
            $urn = (new self($settings))->publish($post);
            $post->update([
                'status' => 'published',
                'publishedAt' => $now,
                'postUrn' => $urn,
                'shareUrl' => 'https://www.linkedin.com/feed/update/' . $urn . '/',
                'lastError' => null,
                'attempts' => (int) $post->attempts + 1,
            ]);
            LinkedinActivity::log($post->usersId, 'post_published', 'Post published: "' . $post->excerpt(70) . '"', ['postId' => $post->id]);

            return true;
        } catch (\Throwable $e) {
            $attempts = (int) $post->attempts + 1;
            $retry = $attempts < 3 && ($e->getCode() === 1 || $e instanceof \Illuminate\Http\Client\ConnectionException);
            $post->update([
                'status' => $retry ? 'scheduled' : 'failed',
                'scheduledAt' => $retry ? $now->copy()->addMinutes(5 * $attempts) : $post->scheduledAt,
                'attempts' => $attempts,
                'lastError' => mb_substr($e->getMessage(), 0, 480),
            ]);
            if (! $retry) {
                LinkedinActivity::log($post->usersId, 'post_failed', 'Post failed: "' . $post->excerpt(60) . '" (' . mb_substr($e->getMessage(), 0, 120) . ')', ['postId' => $post->id]);
            }

            return false;
        }
    }
}
