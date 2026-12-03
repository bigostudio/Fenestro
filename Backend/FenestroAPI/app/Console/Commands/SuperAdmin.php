<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Choose the Super Admin (the only account that can use Invoice & Quotation → Calculation). There is one Super Admin:
 * granting the flag to an admin takes it from any other account. It can never be set from the web portal.
 */
class SuperAdmin extends Command
{
    protected $signature = 'admin:super-admin {id? : User id of an active admin} {--revoke : Remove the Super Admin flag from this account} {--show : Show which account is the Super Admin}';

    protected $description = 'Make an active admin the Super Admin (Calculation module), revoke it, or show who has it';

    public function handle(): int
    {
        if ($this->option('show') || $this->argument('id') === null) {
            $current = User::where('is_super_admin', true)->get(['id', 'name', 'role', 'is_active']);
            if ($current->isEmpty()) {
                $this->info('No account is the Super Admin.');
            }
            foreach ($current as $u) {
                $this->info("Super Admin: #{$u->id} {$u->name}".($u->isAdmin() ? '' : ' (not an active admin: no access)'));
            }

            return self::SUCCESS;
        }

        $user = User::find((int) $this->argument('id'));
        if (! $user) {
            $this->error('No account with that id.');

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $user->forceFill(['is_super_admin' => false])->save();
            $this->info("#{$user->id} {$user->name} is no longer the Super Admin.");

            return self::SUCCESS;
        }

        if (! $user->isAdmin()) {
            $this->error('Only an active admin can be the Super Admin.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user) {
            User::where('is_super_admin', true)->where('id', '!=', $user->id)->update(['is_super_admin' => false]);
            $user->forceFill(['is_super_admin' => true])->save();
        });
        $this->info("#{$user->id} {$user->name} is now the Super Admin.");

        return self::SUCCESS;
    }
}
