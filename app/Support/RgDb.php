<?php

namespace App\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The database of the Resort Guru tables (rg_*).
 *
 * The Resort Guru site (resortguruph) reads its content from the shared database that its
 * `php artisan rg:cloud-sync-db` publishes to the live site. The Resort Guru screens here read and
 * write that same database through the "resortguru" connection (config/database.php), set with
 * RG_DB_HOST, RG_DB_PORT, RG_DB_DATABASE, RG_DB_USERNAME, RG_DB_PASSWORD and the optional RG_DB_SSL_CA.
 * Without RG_DB_HOST they use the main connection, as before. The rest of this app is not affected.
 *
 * In Resort Guru code use RgDb::table('rg_x') instead of DB::table(), RgDb::schema() instead of
 * Schema::, RgDb::transaction() around rg_* writes, RgDb::ref('rg_x') in exists: / unique: rules,
 * and the OnRgConnection trait on the Rg* models.
 */
final class RgDb
{
    public const CONNECTION = 'resortguru';

    /** The connection name the Resort Guru tables live on. */
    public static function name(): string
    {
        return config('database.connections.' . self::CONNECTION . '.host')
            ? self::CONNECTION
            : (string) config('database.default');
    }

    public static function conn(): ConnectionInterface
    {
        return DB::connection(self::name());
    }

    public static function table(string $table, ?string $as = null): Builder
    {
        return self::conn()->table($table, $as);
    }

    public static function schema(): SchemaBuilder
    {
        return Schema::connection(self::name());
    }

    public static function transaction(\Closure $callback, int $attempts = 1): mixed
    {
        return self::conn()->transaction($callback, $attempts);
    }

    /** "connection.table" for exists: and unique: validation rules. */
    public static function ref(string $table): string
    {
        return self::name() . '.' . $table;
    }
}
