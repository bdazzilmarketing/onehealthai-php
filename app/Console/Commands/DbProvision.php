<?php

namespace App\Console\Commands;

use App\Database\DbRoles;
use App\Database\Provisioning;
use Illuminate\Console\Command;

class DbProvision extends Command
{
    protected $signature = 'onehealth:db-provision
        {--owner= : The migration login (the user in MIGRATION_DATABASE_URL)}
        {--owner-host=% : Host part of the migration login, as the server lists it}
        {--database= : Database name (default: DB_DATABASE)}
        {--mysql : Write MySQL 8 syntax instead of MariaDB}';

    protected $description = 'Print the one-time SQL a database administrator runs to create the roles and the runtime login';

    public function handle(): int
    {
        $roles = DbRoles::fromConfig();
        $database = $this->option('database') ?: (string) config('database.connections.onehealth.database');
        $owner = (string) $this->option('owner');
        if ($owner === '') {
            $this->error('--owner is required (the migration login).');

            return self::FAILURE;
        }
        $statements = Provisioning::statements(! $this->option('mysql'), $database, $roles, $owner, (string) $this->option('owner-host'), 'CHANGE_ME_APP_PASSWORD');
        $this->line('-- Run once as the database administrator. Replace CHANGE_ME_APP_PASSWORD with');
        $this->line('-- DB_PASSWORD from the environment\'s secret store (never commit it).');
        if ($this->option('mysql')) {
            $this->line('-- MySQL: activate_all_roles_on_login must be OFF (the default) and');
            $this->line('-- mandatory_roles must not name these roles.');
        }
        foreach ($statements as $statement) {
            $this->line($statement.';');
        }

        return self::SUCCESS;
    }
}
