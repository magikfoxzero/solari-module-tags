<?php

namespace Tests\Property\Support;

use Firebase\JWT\JWT;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Two partitions and five signed-in actors for this service's own property tests (TIER3, 2026-12-02),
 * authenticated as production is: an RS256 JWT through core's AuthenticationMiddleware, never the
 * test-only X-Test-User-Id. It is the world of the generic CRUD harness (core
 * tests/Property/Support/Crud/CrudPropertyTestCase: buildWorld(), send(), token()), copied so that a
 * property about this module's own routes can send its requests; the same file is in each tier-3
 * service that uses it (places, people, entities, reference-materials, hypotheses, motives,
 * inventory-objects).
 *
 * Actors: a_owner, a_member and a_admin (partitions.admin) of A, b_member of B, and sys, a system
 * user whose home is A and who selects B with the partition header. Every named limiter of the
 * service and the global one are lifted (no property here is about rate limits; WAVE.md).
 */
trait SignedInWorld
{
    /** @var array<string, array{id: string, home: string, system: bool, admin_of: list<string>}> */
    protected array $actors = [];

    private string $worldPrivateKey = '';

    /** @var array<string, string> */
    private array $worldTokens = [];

    private int $worldRequests = 0;

    protected static function partitionA(): string
    {
        return 't3-partition-a';
    }

    protected static function partitionB(): string
    {
        return 't3-partition-b';
    }

    /**
     * @param  string  $permissionPrefix  e.g. 'places' (its create, read, update, delete, export, manage and $extra)
     * @param  list<string>  $extra  further actions every member gets ('verify', 'import')
     */
    protected function buildSignedInWorld(string $permissionPrefix, string $entityType, array $extra = []): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->worldPrivateKey = $privateKey;
        $publicKeyPath = (string) tempnam(sys_get_temp_dir(), 't3-oidc-');
        file_put_contents($publicKeyPath, openssl_pkey_get_details($key)['key']);
        config([
            'services.identity.endpoint' => null,
            'jwt.oidc.public_key_paths' => $publicKeyPath,
            'jwt.oidc.issuer' => 'https://auth.test.local',
            'security.naughty_words_list' => '',
            'services.anthropic.api_key' => null,
            'ratelimits.global.max_attempts' => 1000000,
            'ratelimits.global.max_attempts_limit' => 1000000,
        ]);
        foreach (array_keys((array) config('ratelimits', [])) as $name) {
            if (is_string($name) && $name !== 'global') {
                RateLimiter::for($name, static fn () => Limit::none());
            }
        }
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['value' => false, 'result' => 'tier3: upstream unavailable'], 503));
        Queue::fake();

        $a = self::partitionA();
        $b = self::partitionB();
        $partition = \NewSolari\Core\Support\IdentityModels::partition();
        $partition::create(['record_id' => $a, 'name' => 'Tier3 A', 'is_active' => true]);
        $partition::create(['record_id' => $b, 'name' => 'Tier3 B', 'is_active' => true]);

        $this->actors = [
            'a_owner' => ['id' => 't3-user-a-owner', 'home' => $a, 'system' => false, 'admin_of' => []],
            'a_member' => ['id' => 't3-user-a-member', 'home' => $a, 'system' => false, 'admin_of' => []],
            'a_admin' => ['id' => 't3-user-a-admin', 'home' => $a, 'system' => false, 'admin_of' => [$a]],
            'b_member' => ['id' => 't3-user-b-member', 'home' => $b, 'system' => false, 'admin_of' => []],
            'sys' => ['id' => 't3-user-system', 'home' => $a, 'system' => true, 'admin_of' => []],
        ];
        $userModel = \NewSolari\Core\Support\IdentityModels::user();
        foreach ($this->actors as $name => $actor) {
            $user = $userModel::create([
                'record_id' => $actor['id'], 'partition_id' => $actor['home'], 'username' => 't3_'.$name,
                'email' => 't3_'.$name.'@example.com', 'password_hash' => 'unused', 'is_active' => true,
            ]);
            $user->partitions()->attach($actor['home']);
            if ($actor['system']) {
                $user->setSystemUser(true);
            }
        }

        $groupModel = \NewSolari\Identity\Models\Group::class;
        $permissionModel = \NewSolari\Identity\Models\Permission::class;
        foreach ([$a => ['a_owner', 'a_member', 'a_admin'], $b => ['b_member']] as $pid => $members) {
            $group = $groupModel::create(['record_id' => "t3-group-{$pid}", 'name' => 'Tier3 members', 'partition_id' => $pid, 'is_active' => true]);
            foreach (['create', 'read', 'update', 'delete', 'export', 'manage', ...$extra] as $action) {
                $permission = $permissionModel::create([
                    'record_id' => "t3-perm-{$pid}-{$action}", 'name' => $permissionPrefix.'.'.$action,
                    'permission_type' => ucfirst($action), 'entity_type' => $entityType, 'partition_id' => $pid,
                ]);
                $group->assignPermission($permission->record_id);
            }
            foreach ($members as $member) {
                $group->addUser($this->actors[$member]['id']);
            }
        }
        $admins = $groupModel::create(['record_id' => 't3-group-admins', 'name' => 'Tier3 admins', 'partition_id' => $a, 'is_active' => true]);
        $adminPermission = $permissionModel::create([
            'record_id' => 't3-perm-partitions-admin', 'name' => 'partitions.admin', 'permission_type' => 'Admin',
            'entity_type' => 'Partition', 'partition_id' => $a,
        ]);
        $admins->assignPermission($adminPermission->record_id);
        $admins->addUser($this->actors['a_admin']['id']);
    }

    /**
     * One request as $actor through the service's HTTP kernel; [status, decoded JSON (or []), body].
     *
     * @param  array<string, mixed>|null  $body
     * @return array{0: int, 1: array<string, mixed>, 2: string}
     */
    protected function send(string $actor, ?string $partitionHeader, string $method, string $uri, ?array $body = null): array
    {
        Cache::flush();
        $guard = Auth::guard();
        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
        $this->worldRequests++;
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->worldToken($actor),
            'REMOTE_ADDR' => '10.78.'.intdiv($this->worldRequests % 60000, 250).'.'.($this->worldRequests % 250 + 1),
        ];
        if ($partitionHeader !== null) {
            $server['HTTP_X_PARTITION_ID'] = $partitionHeader;
        }
        $content = null;
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
            $content = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        $response = $this->call($method, '/'.ltrim($uri, '/'), [], [], [], $server, $content);
        $text = (string) $response->getContent();
        $json = json_decode($text, true);

        return [$response->getStatusCode(), is_array($json) ? $json : [], $text];
    }

    /** The partition $actor works in with this header (a system user may select another). */
    protected function workingPartition(string $actor, ?string $header): string
    {
        $a = $this->actors[$actor];

        return $a['system'] && $header !== null ? $header : $a['home'];
    }

    /**
     * Whether $actor (working in $partition) may read a record of $recordPartition owned by $owner:
     * MiniAppBase::checkDataAccess() / applyVisibilityScope() without shares (none are generated).
     */
    protected function mayRead(string $actor, string $partition, string $recordPartition, ?string $owner, bool $public): bool
    {
        $a = $this->actors[$actor];
        if ($recordPartition !== $partition) {
            return false;
        }

        return $a['system'] || in_array($partition, $a['admin_of'], true) || $owner === $a['id'] || $public;
    }

    /** Whether $actor may change a record (owner, partition admin, system user), in its working partition. */
    protected function mayWrite(string $actor, string $partition, string $recordPartition, ?string $owner): bool
    {
        $a = $this->actors[$actor];
        if ($recordPartition !== $partition) {
            return false;
        }

        return $a['system'] || in_array($partition, $a['admin_of'], true) || $owner === $a['id'];
    }

    protected static function masterSeed(): int
    {
        $seed = getenv('ERIS_SEED') ?: getenv('PBT_SEED') ?: 20261129;
        if ($seed === 'random') {
            $seed = (int) (microtime(true) * 1000000);
        }

        return abs((int) $seed);
    }

    /** $normal iterations, scaled by PBT_ITERATIONS / 100 in deep mode (never fewer). */
    protected static function iterationCount(int $normal): int
    {
        $deep = (int) (getenv('PBT_ITERATIONS') ?: 0);

        return $deep <= 0 ? $normal : max($normal, (int) ceil($normal * $deep / 100));
    }

    private function worldToken(string $actor): string
    {
        if (! isset($this->worldTokens[$actor])) {
            $a = $this->actors[$actor];
            $now = time();
            $this->worldTokens[$actor] = JWT::encode([
                'iss' => 'https://auth.test.local', 'aud' => 'solari', 'iat' => $now - 60, 'nbf' => $now - 60, 'exp' => $now + 86400,
                'jti' => (string) Str::uuid(), 'sid' => md5('t3|'.$actor), 'sub' => $a['id'], 'partition_id' => $a['home'],
                'username' => 't3_'.$actor, 'is_system_user' => $a['system'], 'is_active' => true,
            ], $this->worldPrivateKey, 'RS256', \NewSolari\Core\Crypto\TokenKey::fromPem($this->worldPrivateKey)->id);
        }

        return $this->worldTokens[$actor];
    }
}
