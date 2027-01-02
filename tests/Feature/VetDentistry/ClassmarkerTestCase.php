<?php

namespace Tests\Feature\VetDentistry;

use App\Models\StudioSetting;
use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmSetting;
use App\Modules\VetDentistry\Services\Classmarker\ClassmarkerFetch;
use Carbon\Carbon;
use ZipArchive;

/**
 * What the ClassMarker tests share: the key, a course, results as ClassMarker sends them, ClassMarker's
 * pages, a throwaway service account and reading an .xlsx / .zip back. Made-up people only.
 */
abstract class ClassmarkerTestCase extends VetDentistryTestCase
{
    protected static ?string $pem = null;

    private static bool $warned = false;

    private int $nextResultId = 9000001;

    protected function setUp(): void
    {
        parent::setUp();
        StudioSetting::forget(); // its memo outlives a test's database
    }

    /**
     * Every module migration, as the base does; when another sub-module's migration fails (one being
     * written), ClassMarker's own (2027_01_02_2*) still run, so these tests test ClassMarker.
     */
    protected function createTables(): void
    {
        try {
            parent::createTables();
        } catch (\Throwable $e) {
            if (! self::$warned) {
                self::$warned = true;
                fwrite(STDERR, "\n[ClassMarker tests] another migration failed; ClassMarker's own tables are made anyway: " . $e->getMessage() . "\n");
            }
        }
        $files = glob(base_path('app/Modules/VetDentistry/Database/Migrations/2027_01_02_2*.php')) ?: [];
        sort($files, SORT_NATURAL);
        foreach ($files as $file) {
            (require $file)->up(); // each is guarded by Schema::hasTable / exists
        }
    }

    protected function keys(): void
    {
        VdCmSetting::put('api.key', 'cm-test-key-0001', true);
        VdCmSetting::put('api.secret', 'cm-test-secret-0002', true);
    }

    protected function course(string $name = 'Canine'): VdCmCourse
    {
        return VdCmCourse::active()->where('name', $name)->firstOrFail();
    }

    /** Unix seconds of a wall-clock time in $tz (New York by default, the report's zone). */
    protected function at(string $when, string $tz = 'America/New_York'): int
    {
        return Carbon::parse($when, $tz)->timestamp;
    }

    /** A result as ClassMarker's recent_results gives it (inside "result"). */
    protected function cmResult(array $over = []): array
    {
        return array_merge([
            'first' => 'Pat', 'last' => 'Example', 'email' => 'pat@example.test',
            'test_id' => 522025, 'link_id' => 189947, 'link_result_id' => $this->nextResultId++, 'cm_user_id' => null,
            'percentage' => 85, 'points_scored' => 17, 'points_available' => 20, 'percentage_passmark' => 70, 'passed' => true,
            'time_started' => $this->at('2026-12-05 14:00'), 'time_finished' => $this->at('2026-12-05 15:00'),
            'status' => 'f', 'duration' => '00:60:00',
            'extra_info' => 'Texas', 'extra_info2' => '12345', 'extra_info3' => 'Veterinarian', 'extra_info4' => null, 'extra_info5' => null,
        ], $over);
    }

    /** Keeps a result as a fetch would. */
    protected function keep(array $over = []): array
    {
        $r = $this->cmResult($over);
        ClassmarkerFetch::save($r);

        return $r;
    }

    /** One page of GET /v1/links/recent_results.json. */
    protected function cmPage(array $results, bool $more = false, ?int $next = null, ?int $server = null): array
    {
        $page = [
            'status' => $results ? 'ok' : 'no_results',
            'request_path' => 'v1/links/recent_results',
            'server_timestamp' => $server ?? Carbon::now()->timestamp,
            'finished_after_timestamp_used' => 0,
            'links' => [], 'tests' => [],
            'results' => array_map(fn ($r) => ['result' => $r], $results),
            'num_results_available' => count($results), 'num_results_returned' => count($results),
            'more_results_exist' => $more,
        ];
        if ($next !== null) {
            $page['next_finished_after_timestamp'] = $next;
        }

        return $page;
    }

    protected function cmError(string $code, string $message = 'Something', array $extra = []): array
    {
        return ['status' => 'error', 'request_path' => 'v1', 'server_timestamp' => Carbon::now()->timestamp,
            'error' => array_merge(['error_code' => $code, 'error_message' => $message], $extra)];
    }

    /** @return array<string, string> each part of a zip (an .xlsx or the .zip of them) by name */
    protected function unzip(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vdt');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'the file is a zip');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        @unlink($path);

        return $out;
    }

    /** The cells of an .xlsx's first sheet: ['A1' => '27209', ...]. */
    protected function cells(string $xlsx): array
    {
        $sheet = $this->unzip($xlsx)['xl/worksheets/sheet1.xml'];
        preg_match_all('~<c r="([A-Z]+\d+)" t="inlineStr"><is><t(?: xml:space="preserve")?>(.*?)</t></is></c>~', $sheet, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $cell) {
            $out[$cell[1]] = html_entity_decode($cell[2], ENT_QUOTES | ENT_XML1);
        }

        return $out;
    }

    /** A real (throwaway) RSA key, so the service account's JWT is really signed. */
    protected static function pem(): string
    {
        if (self::$pem) {
            return self::$pem;
        }
        $opts = ['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = @openssl_pkey_new($opts);
        $cnf = null;
        if (! $key) {
            foreach (['C:/xampp/php/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $try) {
                if (is_file($try) && ($key = @openssl_pkey_new($opts + ['config' => $try]))) {
                    $cnf = $try;
                    break;
                }
            }
        }
        if (! $key) {
            $cnf = tempnam(sys_get_temp_dir(), 'cnf');
            file_put_contents($cnf, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
            $key = openssl_pkey_new($opts + ['config' => $cnf]);
        }
        openssl_pkey_export($key, $out, null, $cnf ? ['config' => $cnf] : []);

        return self::$pem = $out;
    }

    protected function serviceAccount(): array
    {
        return [
            'type' => 'service_account',
            'project_id' => 'vd-reports-test',
            'private_key_id' => 'abc123',
            'private_key' => self::pem(),
            'client_email' => 'reports@vd-reports-test.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }
}
