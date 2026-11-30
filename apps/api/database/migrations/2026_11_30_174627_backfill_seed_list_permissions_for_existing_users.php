<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('roles')->orderBy('id')->chunkById(100, function (Collection $users): void {
            foreach ($users as $user) {
                $roles = json_decode((string) $user->roles, true);
                if (! is_array($roles)) {
                    continue;
                }

                $permissions = [];
                if (in_array('warmups.view', $roles, true) || in_array('warmups.manage', $roles, true)) {
                    $permissions[] = 'seed_lists.view';
                }
                if (in_array('warmups.manage', $roles, true)) {
                    $permissions[] = 'seed_lists.manage';
                }
                if ($permissions === []) {
                    continue;
                }

                DB::table('users')->where('id', $user->id)->update([
                    'roles' => json_encode(array_values(array_unique([...$roles, ...$permissions])), JSON_THROW_ON_ERROR),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Keep grants that users may have edited after deployment.
    }
};
