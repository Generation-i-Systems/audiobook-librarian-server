<?php

declare(strict_types=1);

namespace App\Services\Cluster;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserLinker
{
    /**
     * Make local accounts adopt the peer's sync UUID when the email matches (case-insensitive), carrying the local
     * outbox and clocks over to the new UUID. Run before the first pull so accounts are not duplicated.
     *
     * @param array<int, array{uuid: string, email: string}> $remoteUsers
     * @return array{linked: int, already: int, unmatched: int}
     */
    public function link(array $remoteUsers, bool $dryRun): array
    {
        $result = ['linked' => 0, 'already' => 0, 'unmatched' => 0];
        $locals = User::withTrashed()->get()->keyBy(fn (User $user): string => mb_strtolower((string) $user->email));

        foreach ($remoteUsers as $remote) {
            /** @var User|null $local */
            $local = $locals->get(mb_strtolower($remote['email']));
            if ($local === null) {
                $result['unmatched']++;
            } elseif ($local->sync_uuid === $remote['uuid']) {
                $result['already']++;
            } else {
                $result['linked']++;
                if (! $dryRun) {
                    $this->adopt((string) $local->sync_uuid, $remote['uuid'], (int) $local->getKey());
                }
            }
        }

        return $result;
    }

    private function adopt(string $oldUuid, string $newUuid, int $userId): void
    {
        DB::transaction(function () use ($oldUuid, $newUuid, $userId): void {
            DB::table('users')->where('id', $userId)->update(['sync_uuid' => $newUuid]);
            DB::table('sync_field_clocks')->where(['entity' => 'users', 'record_uuid' => $oldUuid])
                ->update(['record_uuid' => $newUuid]);
            DB::table('sync_changes')->where(['entity' => 'users', 'record_uuid' => $oldUuid])
                ->update(['record_uuid' => $newUuid]);
        });
    }
}
