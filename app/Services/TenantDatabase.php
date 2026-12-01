<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Shop;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Creates, connects, migrates and drops a shop's own database.
 * Driver from config('tenancy.driver'): "sqlite" (one file per shop) or "mysql" (one schema per shop).
 */
class TenantDatabase
{
    public function name(Shop $shop): string
    {
        return 'tenant_'.str_replace('-', '_', $shop->slug); // slug is validated to [a-z0-9-]
    }

    public function exists(Shop $shop): bool
    {
        return $this->isMysql()
            ? $this->server()->selectOne('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->name($shop)]) !== null
            : is_file($this->sqlitePath($shop));
    }

    /** Idempotent: true only if this call created the database. */
    public function create(Shop $shop): bool
    {
        if ($this->exists($shop)) {
            return false;
        }
        if ($this->isMysql()) {
            $this->server()->statement("CREATE DATABASE `{$this->name($shop)}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } else {
            @mkdir(dirname($this->sqlitePath($shop)), 0775, true);
            touch($this->sqlitePath($shop));
        }

        return true;
    }

    public function connect(Shop $shop): void
    {
        $config = $this->isMysql()
            ? ['database' => $this->name($shop)] + Config::array('database.connections.'.Config::string('tenancy.server_connection'))
            : ['driver' => 'sqlite', 'database' => $this->sqlitePath($shop), 'prefix' => '', 'foreign_key_constraints' => true];
        config(['database.connections.tenant' => $config]);
        DB::purge('tenant');
    }

    public function migrate(Shop $shop): void
    {
        $this->connect($shop);
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => Config::string('tenancy.migrations'), '--realpath' => true, '--force' => true]);
    }

    public function drop(Shop $shop): void
    {
        DB::purge('tenant');
        if ($this->isMysql()) {
            $this->server()->statement("DROP DATABASE IF EXISTS `{$this->name($shop)}`");
        } elseif ($this->exists($shop)) {
            unlink($this->sqlitePath($shop));
        }
    }

    private function isMysql(): bool
    {
        return Config::string('tenancy.driver') === 'mysql';
    }

    private function server(): Connection
    {
        return DB::connection(Config::string('tenancy.server_connection'));
    }

    private function sqlitePath(Shop $shop): string
    {
        return rtrim(Config::string('tenancy.path'), '/').'/'.$this->name($shop).'.sqlite';
    }
}
