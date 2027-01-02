<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportSetting;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\Support\SupportMailReader;
use App\Modules\VetDentistry\Services\Support\SupportMailSender;
use App\Modules\VetDentistry\Services\Support\SupportSettings;

/**
 * Email support's tests share this: a fake mailbox (emails fed in, sent emails kept), a Keap key and
 * a connected course site (made-up names). Keap, the course site and the AI are faked with Http::fake
 * in each test.
 */
abstract class SupportTestCase extends VetDentistryTestCase
{
    public const KEAP = 'https://api.infusionsoft.com/crm/rest/v2/';

    public const COURSE = 'https://learn.example.test/wp-json/dsaxis/v1/';

    protected object $mail;

    protected object $outbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mail = new class implements SupportMailReader {
            public array $messages = [];

            public array $calls = [];

            public ?string $error = null;

            public function fetch(int $limit, int $sinceDays, array $known): array
            {
                $this->calls[] = compact('limit', 'sinceDays', 'known');
                if ($this->error) {
                    return ['ok' => false, 'error' => $this->error, 'messages' => []];
                }
                $out = array_values(array_filter($this->messages, fn ($m) => ! in_array($m['uid'] . '@' . $m['uidValidity'], $known, true)));

                return ['ok' => true, 'error' => null, 'messages' => array_slice($out, -$limit)];
            }

            public function test(): array
            {
                return ['success' => true, 'error' => null];
            }
        };
        $this->outbox = new class implements SupportMailSender {
            public array $sent = [];

            public ?string $refuse = null;

            public bool $explode = false;

            public function send(string $to, string $toName, string $subject, string $html, ?string $inReplyTo, array $references, array $cc = []): array
            {
                if ($this->explode) {
                    throw new \RuntimeException('socket closed');
                }
                if ($this->refuse) {
                    return ['success' => false, 'messageId' => null, 'error' => $this->refuse];
                }
                $id = '<out' . (count($this->sent) + 1) . '.1767585600@support.example.test>';
                $this->sent[] = compact('to', 'toName', 'subject', 'html', 'inReplyTo', 'references', 'cc') + ['messageId' => $id];

                return ['success' => true, 'messageId' => $id, 'error' => null];
            }

            public function test(): array
            {
                return ['success' => true, 'error' => null];
            }
        };
        $this->app->instance(SupportMailReader::class, $this->mail);
        $this->app->instance(SupportMailSender::class, $this->outbox);
        SupportSettings::put('mail.from.email', 'help@vetdent.example.test');
        SupportSettings::put('mail.from.name', 'VetDent Support');
        SupportSettings::put('mail.on', true);
    }

    /** An email as ImapClientService::parseRaw gives it. */
    protected function email(int $uid, string $from, string $subject, string $text, array $extra = []): array
    {
        return $extra + [
            'uid' => (string) $uid, 'uidValidity' => '77', 'messageId' => 'm' . $uid . '@mail.example.test', 'inReplyTo' => null, 'references' => null,
            'from' => $from, 'fromName' => 'Rhea Santos', 'subject' => $subject, 'text' => $text, 'html' => null,
            'date' => '2027-01-05 09:' . str_pad((string) ($uid % 60), 2, '0', STR_PAD_LEFT) . ':00', 'isBounce' => false, 'reports' => [],
        ];
    }

    protected function withKeap(): void
    {
        SupportSettings::put('keap.key', 'KeapAK-test-0000-secret-key-value');
    }

    protected function withCourseSite(): VdWpSite
    {
        $site = VdWpSite::make('course', 'Learn', 'https://learn.example.test');
        $site->forceFill(['status' => 'connected'])->save();

        return $site;
    }

    /** The course site's user_lookup answer for the made-up customer. */
    protected function lookupAnswer(bool $access = false): array
    {
        return ['found' => true,
            'user' => ['id' => 44, 'login' => 'rhea', 'email' => 'rhea@clinic.example.test', 'name' => 'Rhea Santos', 'registered' => '2026-11-01T00:00:00Z', 'last_login' => '2027-01-02T03:00:00Z', 'roles' => ['subscriber']],
            'keap' => ['bridge' => 'wpfusion', 'contact_id' => '321', 'tags' => [['id' => '55', 'name' => 'Newsletter']]],
            'courses' => [['id' => 501, 'title' => 'Canine Dental Basics', 'url' => 'https://learn.example.test/courses/canine/', 'access' => $access, 'access_from' => null,
                'status' => 'not_started', 'steps_done' => 0, 'steps_total' => 20, 'percent' => 0, 'completed_at' => null, 'last_activity' => null, 'tags_needed' => ['101']]],
            'groups' => []];
    }

    protected function keapContact(): array
    {
        return ['id' => '321', 'given_name' => 'Rhea', 'family_name' => 'Santos', 'email_addresses' => [['email' => 'rhea@clinic.example.test', 'field' => 'EMAIL1']],
            'phone_numbers' => [], 'addresses' => [], 'tag_ids' => ['55'], 'custom_fields' => [['id' => '7', 'content' => 'Manila Vet Clinic']]];
    }

    protected function secretNeverShown(string $html): void
    {
        $this->assertStringNotContainsString('KeapAK-test-0000-secret-key-value', $html);
        $this->assertStringNotContainsString('mail-password', $html);
    }

    protected function settingRaw(string $key): ?string
    {
        return VdSupportSetting::query()->where('settingKey', $key)->value('settingValue');
    }
}
