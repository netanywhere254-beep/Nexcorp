<?php

namespace App\Services;

use App\Models\AiFeatureEntitlement;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class MemoryNodeGateway
{
    private const PRODUCTS = ['nexora', 'nexisp', 'loopza', 'nexbook'];

    public function retain(Organization $organization, User $user, string $product, string $content, string $sourceRef): array
    {
        $bank = $this->authorizeAndResolveBank($organization, $user, $product, 'retain');
        $requestId = (string) Str::uuid();
        $context = "Nexora product={$product}; organization_id={$organization->id}; source_ref={$sourceRef}; actor_id={$user->id}";

        $response = $this->client()->post($this->endpoint($bank, '/memories'), [
            'items' => [[
                'content' => $content,
                'context' => $context,
                'document_id' => 'nx-' . hash('sha256', $organization->id . '|' . $product . '|' . $sourceRef),
            ]],
        ]);
        $response->throw();

        $this->audit($organization, $user, 'ai.memory.retain', $bank, $product, $requestId, $sourceRef);

        return [
            'request_id' => $requestId,
            'status' => 'retained',
            'product' => $product,
        ];
    }

    public function recall(Organization $organization, User $user, string $product, string $query): array
    {
        $bank = $this->authorizeAndResolveBank($organization, $user, $product, 'recall');
        $requestId = (string) Str::uuid();

        $response = $this->client()->post($this->endpoint($bank, '/memories/recall'), [
            'query' => $query,
        ]);
        $response->throw();

        $this->audit($organization, $user, 'ai.memory.recall', $bank, $product, $requestId, null);

        return [
            'request_id' => $requestId,
            'product' => $product,
            'results' => $response->json('results', []),
        ];
    }

    private function authorizeAndResolveBank(Organization $organization, User $user, string $product, string $action): string
    {
        if (! in_array($product, self::PRODUCTS, true)) {
            throw new RuntimeException('Unsupported memory product.');
        }

        // Enforce role and active membership inside the gateway as well as at
        // HTTP controllers: core AI invokes this service directly.
        if (! Gate::forUser($user)->allows('useMemory', $organization)) {
            AuditLog::create([
                'organization_id' => $organization->id,
                'actor_user_id' => $user->id,
                'action' => 'ai.memory.denied',
                'subject_type' => 'organization',
                'subject_id' => (string) $organization->id,
                'metadata' => [
                    'product' => $product,
                    'operation' => $action,
                    'reason' => 'role_not_authorized',
                ],
            ]);

            throw new RuntimeException('You are not authorized to use organization memory.');
        }

        $feature = "memory.{$action}";
        $entitled = AiFeatureEntitlement::query()
            ->where('organization_id', $organization->id)
            ->where('product_key', $product)
            ->where('feature_key', $feature)
            ->where('is_enabled', true)
            ->exists();

        if (! $entitled) {
            AuditLog::create([
                'organization_id' => $organization->id,
                'actor_user_id' => $user->id,
                'action' => 'ai.memory.denied',
                'subject_type' => 'memory_bank',
                'subject_id' => "nexora-org-{$organization->id}-{$product}",
                'metadata' => [
                    'product' => $product,
                    'operation' => $action,
                    'reason' => 'missing_feature_entitlement',
                ],
            ]);

            throw new RuntimeException('Memory access is not enabled for this organization and product.');
        }

        // Bank IDs are derived only from the server-verified organization and
        // allow-listed product. Never accept bank_id or tenant_id from a client.
        return "nexora-org-{$organization->id}-{$product}";
    }

    private function client()
    {
        $baseUrl = (string) config('nexora_memory.base_url');
        $apiKey = (string) config('nexora_memory.api_key');

        if ($baseUrl === '' || $apiKey === '') {
            throw new RuntimeException('Memory Node is not configured.');
        }

        return Http::acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->timeout((int) config('nexora_memory.timeout', 20));
    }

    private function endpoint(string $bank, string $suffix): string
    {
        return rtrim((string) config('nexora_memory.base_url'), '/')
            . "/v1/default/banks/{$bank}{$suffix}";
    }

    private function audit(
        Organization $organization,
        User $user,
        string $action,
        string $bank,
        string $product,
        string $requestId,
        ?string $sourceRef
    ): void {
        AuditLog::create([
            'organization_id' => $organization->id,
            'actor_user_id' => $user->id,
            'action' => $action,
            'subject_type' => 'memory_bank',
            'subject_id' => $bank,
            'metadata' => [
                'product' => $product,
                'request_id' => $requestId,
                'source_ref_hash' => $sourceRef === null ? null : hash('sha256', $sourceRef),
            ],
        ]);
    }
}
