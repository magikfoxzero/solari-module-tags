<?php

namespace Tests;

use Illuminate\Support\Str;
use NewSolari\Identity\Models\Group;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\Identity\Models\Permission;

/**
 * A partition whose members hold every tags permission (a group's), for the tags tests of
 * MUT8-KNOW (wave 8): members() makes it and its users; a member is no partition admin.
 */
trait TagMembers
{
    protected string $partition = '';

    /**
     * @param  list<string>  $names  the members' names (usernames are made unique)
     * @return array<string, IdentityUser> name => member
     */
    protected function members(array $names, string $label = 'Tags members'): array
    {
        $suffix = substr(str_replace('-', '', (string) Str::uuid()), 0, 10);
        $this->partition = "part-tags-{$suffix}";
        IdentityPartition::create(['record_id' => $this->partition, 'name' => $label]);
        $group = Group::create(['record_id' => (string) Str::uuid(), 'name' => 'Members', 'partition_id' => $this->partition, 'is_active' => true]);
        foreach (['read', 'create', 'update', 'delete', 'export'] as $action) {
            $group->assignPermission(Permission::create([
                'record_id' => (string) Str::uuid(), 'name' => "tags.{$action}",
                'permission_type' => ucfirst($action), 'entity_type' => 'Tag', 'plugin_id' => 'tags-mini-app',
            ])->record_id);
        }
        $users = [];
        foreach ($names as $name) {
            $user = IdentityUser::create([
                'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition, 'username' => "{$name}{$suffix}",
                'email' => "{$name}-{$suffix}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            $user->partitions()->attach($this->partition);
            $group->addUser($user->record_id);
            $users[$name] = $user;
        }

        return $users;
    }

    /** A system user whose home is the members' partition. */
    protected function systemUser(string $name = 'tagsystem'): IdentityUser
    {
        $user = IdentityUser::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $this->partition, 'username' => $name.substr((string) Str::uuid(), 0, 6),
            'email' => $name.'-'.substr((string) Str::uuid(), 0, 6).'@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $user->setSystemUser(true);
        $user->partitions()->attach($this->partition);

        return $user;
    }

    protected function as(IdentityUser $user)
    {
        return $this->authenticateAs($user, $this->partition);
    }

    /** A tag made through the API by $user: its id. */
    protected function tagBy(IdentityUser $user, array $fields): string
    {
        return (string) $this->as($user)->postJson('/api/tags', $fields + ['name' => 'A tag '.substr((string) Str::uuid(), 0, 8)])
            ->assertCreated()->json('result.tag.record_id');
    }
}
