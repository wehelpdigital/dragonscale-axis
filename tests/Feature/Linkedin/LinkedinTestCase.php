<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinSetting;
use App\Models\LinkedinTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the LinkedIn module's tests (a copy of StreamrTestCase's harness).
 *
 * .env points at the PRODUCTION database. These tests make sure they can never
 * reach it: the database settings are replaced with an in-memory SQLite one
 * before anything connects, the MySQL connection is aimed at an address that
 * does not exist, and setUp refuses to go on unless the connection really is
 * SQLite in memory. LinkedIn and the AI providers are faked with Http::fake.
 *
 * Run with: vendor/bin/phpunit -c phpunit.linkedin.xml
 */
abstract class LinkedinTestCase extends TestCase
{
    /** A Wednesday, 10:00 in Manila: inside the default active hours. */
    public const NOW = '2026-11-25 10:00:00';

    protected string $agentKey = '';

    /** The extension version the fake extension says it is (X-Agent-Version). */
    protected string $agentVersion = '1.0.0';

    public function createApplication()
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $config->set('database.default', 'sqlite');
        $config->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'url' => null,
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        foreach (['mysql', 'mariadb', 'pgsql', 'sqlsrv'] as $connection) {
            if ($config->has('database.connections.' . $connection)) {
                $config->set('database.connections.' . $connection . '.url', null);
                $config->set('database.connections.' . $connection . '.host', 'no-database.invalid');
                $config->set('database.connections.' . $connection . '.port', '1');
                $config->set('database.connections.' . $connection . '.username', 'nobody');
                $config->set('database.connections.' . $connection . '.password', 'none');
            }
        }
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
        $config->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/public'),
            'url' => 'http://localhost/storage',
            'visibility' => 'public',
            'throw' => false,
        ]);

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('LinkedIn tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }

        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->createTables();
    }

    protected function admin(string $email = 'admin@example.test'): User
    {
        $existing = User::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }
        $user = new User();
        $user->forceFill([
            'name' => 'Test Admin',
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
        ])->save();

        return $user;
    }

    /** The admin's settings with the extension key made (in $this->agentKey) and both switches on. */
    protected function settings(array $over = []): LinkedinSetting
    {
        $s = LinkedinSetting::forAdmin($this->admin()->id);
        $this->agentKey = $s->issueAgentToken();
        $s->forceFill(array_merge([
            'outreachEnabled' => true,
            'commentsEnabled' => true,
            'commentsEnabledAt' => Carbon::parse('2026-11-01 00:00:00', 'Asia/Manila'),
            'meProfileId' => 'ACoAAMeMeMeMeMe1',
            'mePublicId' => 'test-admin',
            'meFirstName' => 'Rey',
            'meLastName' => 'Admin',
            'meSyncedAt' => LinkedinSetting::now(),
        ], $over))->save();
        $this->openPlan();

        return $s->fresh();
    }

    /**
     * Today's random plan replaced by one where every connect request and
     * comment is already due (the random plan itself is tested on its own).
     */
    protected function openPlan(int $invites = 40, int $comments = 20): void
    {
        $s = LinkedinSetting::forAdmin($this->admin()->id);
        // Due a minute ago: come, but not yet "missed" (LinkedinDailyPlan::MISSED_AFTER_MINUTES).
        $due = LinkedinSetting::now()->subMinute()->format('H:i');
        $s->forceFill(['dailyPlan' => [
            'date' => LinkedinSetting::now()->toDateString(),
            'basis' => \App\Services\Linkedin\LinkedinDailyPlan::basis($s),
            'rest' => false, 'reason' => null, 'start' => '00:00', 'end' => '23:59', 'made' => '00:00',
            'invites' => array_fill(0, $invites, $due),
            'comments' => array_fill(0, $comments, $due),
        ]])->save();
    }

    protected function template(string $kind, string $body, string $name = 'Template'): LinkedinTemplate
    {
        return LinkedinTemplate::create(['usersId' => $this->admin()->id, 'name' => $name, 'kind' => $kind, 'body' => $body, 'delete_status' => 'active']);
    }

    protected function campaign(array $over = []): LinkedinCampaign
    {
        return LinkedinCampaign::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => 'Restaurant owners',
            'status' => 'active',
            'searchUrl' => 'https://www.linkedin.com/search/results/people/?keywords=restaurant%20owner&origin=FACETED_SEARCH',
            'searchNetwork' => 'S,O',
            'maxProspects' => 300,
            'nextSearchPage' => 1,
            'messageDelayHours' => 4,
            'followupDelayDays' => 5,
            'sendWithoutNote' => true,
            'delete_status' => 'active',
        ], $over));
    }

    /**
     * A campaign as it was set up before 2026-12-15, moved into Flows the way the migration
     * moves every campaign (LinkedinFlowConversion): a people flow with a LinkedIn search,
     * on when the campaign runs and Outreach is on. Returns the flow.
     */
    protected function searchFlow(array $over = []): LinkedinFlow
    {
        $campaign = $this->campaign($over);
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $flow = LinkedinFlow::findOrFail((int) $campaign->fresh()->flowId);
        $this->openPlan();

        return $flow;
    }

    /** The admin's comment flow (Engage before 2026-12-15), made from the settings as they are. */
    protected function postsFlow(?bool $on = null): LinkedinFlow
    {
        return \App\Services\Linkedin\Flows\LinkedinPostsFlow::make(LinkedinSetting::forAdmin($this->admin()->id), $on);
    }

    /** The comment flow's page (Engage's page before 2026-12-15). */
    protected function postsFlowUrl(?bool $on = null): string
    {
        return route('linkedin-flows.edit', ['id' => $this->postsFlow($on)->id]);
    }

    /** The flows' engine, as linkedin:run runs it every minute. */
    protected function runFlows(): void
    {
        \App\Services\Linkedin\Flows\LinkedinFlowEngine::tickAll();
    }

    /**
     * The next step of this type the extension gets, the flows ticking between asks (as
     * linkedin:run does every minute); other steps on the way are answered "nothing found".
     */
    protected function taskOf(string $type, int $tries = 8): ?array
    {
        for ($i = 0; $i < $tries; $i++) {
            $this->runFlows();
            $this->skipPause();
            $task = $this->nextTask();
            if (! $task) {
                return null;
            }
            if ($task['type'] === $type) {
                return $task;
            }
            $this->report($task['id'], true, $task['type'] === 'whoami'
                ? ['profileId' => 'ACoAAMeMeMeMeMe1', 'publicId' => 'test-admin', 'firstName' => 'Rey', 'lastName' => 'Admin']
                : ['items' => []]);
        }

        return null;
    }

    protected function agent(string $method, string $uri, array $body = []): TestResponse
    {
        $headers = ['Authorization' => 'Bearer ' . $this->agentKey, 'Accept' => 'application/json', 'X-Agent-Version' => $this->agentVersion];

        return $method === 'GET' ? $this->getJson($uri, $headers) : $this->postJson($uri, $body, $headers);
    }

    /** Asks for the next step; returns the task (or null). */
    protected function nextTask(): ?array
    {
        $res = $this->agent('POST', '/api/linkedin/v1/next')->assertOk();

        return $res->json('data.task');
    }

    protected function report(int $taskId, bool $ok, array $result = [], ?array $error = null): TestResponse
    {
        return $this->agent('POST', '/api/linkedin/v1/report', array_filter(['taskId' => $taskId, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== null))->assertOk();
    }

    /** Moves past the pause the last step set. */
    protected function skipPause(): void
    {
        LinkedinSetting::query()->update(['nextActionAt' => null]);
    }

    // ------------------------------------------------------------------

    private function createTables(): void
    {
        (require base_path('database/migrations/2026_11_28_100000_create_linkedin_module_tables.php'))->up();
        (require base_path('database/migrations/2026_12_02_100000_add_linkedin_engage_services.php'))->up();
        (require base_path('database/migrations/2026_12_02_300000_create_linkedin_contacts.php'))->up();
        (require base_path('database/migrations/2026_12_02_500000_add_invite_ai_to_linkedin_campaigns.php'))->up();
        (require base_path('database/migrations/2026_12_02_600000_add_agent_comment_seen_to_linkedin_settings.php'))->up();
        (require base_path('database/migrations/2026_12_02_700000_add_message_ai_to_linkedin_campaigns.php'))->up();
        (require base_path('database/migrations/2026_12_03_100000_add_messages_enabled_to_linkedin_settings.php'))->up();
        (require base_path('database/migrations/2026_12_08_100000_create_linkedin_engage_replies.php'))->up();
        (require base_path('database/migrations/2026_12_09_200000_linkedin_engage_replies_ten_days.php'))->up();
        (require base_path('database/migrations/2026_12_14_170000_create_linkedin_flows.php'))->up();
        (require base_path('database/migrations/2026_12_14_170100_create_linkedin_my_stats.php'))->up();
        (require base_path('database/migrations/2026_12_14_170200_fold_linkedin_campaigns_and_engage_into_flows.php'))->up();
        (require base_path('database/migrations/2026_12_31_200000_linkedin_comments_manager.php'))->up();
        \App\Models\LinkedinComment::forgetManagerReady();
        \App\Models\StudioBrand::forgetOwners();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->date('dob')->nullable();
            $table->text('avatar')->nullable();
            $table->text('delete_status')->nullable();
            $table->string('api_key')->nullable();
            $table->string('session_id')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip')->nullable();
            $table->boolean('allow_multiple_logins')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
    }
}
