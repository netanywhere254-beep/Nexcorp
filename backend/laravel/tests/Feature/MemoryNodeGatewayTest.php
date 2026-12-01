<?php

namespace Tests\Feature;

use App\Models\AiFeatureEntitlement;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\MemoryNodeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class MemoryNodeGatewayTest extends TestCase
{
    use RefreshDatabase;

    public function test_memory_operations_use_server_derived_tenant_and_product_banks(): void
    {
        [$organization, $user] = $this->makeContext('owner');
        $this->grant($organization, $user, 'nexisp', 'memory.retain');
        $this->grant($organization, $user, 'nexisp', 'memory.recall');
        $this->grant($organization, $user, 'loopza', 'memory.recall');

        config([
            'nexora_memory.base_url' => 'https://memory-node.test',
            'nexora_memory.api_key' => 'memory-test-secret',
            'nexora_memory.timeout' => 5,
        ]);
        Http::fake([
            'memory-node.test/*' => Http::response([
                'success' => true,
                'results' => [['text' => 'Approved network design']],
            ]),
        ]);

        $gateway = app(MemoryNodeGateway::class);
        $retained = $gateway->retain($organization, $user, 'nexisp', 'Approved network design', 'design:42');
        $recalled = $gateway->recall($organization, $user, 'nexisp', 'What network design was approved?');

        $bank = "nexora-org-{$organization->id}-nexisp";
        $this->assertSame('retained', $retained['status']);
        $this->assertSame('nexisp', $recalled['product']);
        $this->assertSame('Approved network design', $recalled['results'][0]['text']);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), "/v1/default/banks/{$bank}/memories")
            && $request->hasHeader('Authorization', 'Bearer memory-test-secret')
        );
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.memory.retain']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ai.memory.recall']);
        $this->assertDatabaseHas('ai_feature_entitlements', [
            'organization_id' => $organization->id,
            'product_key' => 'loopza',
            'feature_key' => 'memory.recall',
            'is_enabled' => true,
        ]);
    }

    public function test_memory_gateway_denies_non_privileged_members_and_audits_the_attempt(): void
    {
        [$organization, $user] = $this->makeContext('member');

        try {
            app(MemoryNodeGateway::class)->recall($organization, $user, 'nexisp', 'Find the approved design');
            $this->fail('Expected memory access to be denied.');
        } catch (RuntimeException $exception) {
            $this->assertSame('You are not authorized to use organization memory.', $exception->getMessage());
        }

        $this->assertDatabaseHas('audit_logs', [
            'organization_id' => $organization->id,
            'actor_user_id' => $user->id,
            'action' => 'ai.memory.denied',
        ]);
        Http::assertNothingSent();
    }

    public function test_product_specific_memory_entitlements_can_coexist_for_one_organization(): void
    {
        [$organization, $user] = $this->makeContext('it_manager');
        $this->grant($organization, $user, 'nexisp', 'memory.recall');
        $this->grant($organization, $user, 'loopza', 'memory.recall');

        $this->assertDatabaseCount('ai_feature_entitlements', 2);
    }

    private function makeContext(string $role): array
    {
        $suffix = bin2hex(random_bytes(5));
        $organization = Organization::create([
            'name' => 'Memory Test '.$suffix,
            'slug' => 'memory-test-'.$suffix,
            'type' => 'business',
            'status' => 'active',
            'country_code' => 'KE',
            'timezone' => 'Africa/Nairobi',
        ]);
        $user = User::create([
            'name' => 'Memory Test User',
            'email' => 'memory-'.$suffix.'@example.test',
            'password' => 'A-Strong-Test-Password-123!',
            'status' => 'active',
        ]);
        $user->organizations()->attach($organization->id, [
            'role' => $role,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return [$organization, $user];
    }

    private function grant(Organization $organization, User $user, string $product, string $feature): void
    {
        AiFeatureEntitlement::create([
            'organization_id' => $organization->id,
            'product_key' => $product,
            'feature_key' => $feature,
            'is_enabled' => true,
            'granted_by_user_id' => $user->id,
            'enabled_at' => now(),
        ]);
    }
}
