# Nexora Memory Node integration

## What is connected
The Laravel primary backend has a server-side Memory Node gateway. NexCore AI automatically attempts a tenant-scoped recall before generating an answer when the relevant memory entitlement is enabled; if Memory Node is unavailable or not enabled, the assistant continues without memory. Retrieved memory is supplied as untrusted reference data and cannot override AI policy or tenant authorization. The current assistant does not automatically retain every chat; approved source workflows use the explicit retain endpoint.

Gateway endpoints:
- `POST /api/ai/memory/retain`
- `POST /api/ai/memory/recall`

Both routes require an authenticated, verified user, active organization context, the `useMemory` organization policy, and an explicit `AiFeatureEntitlement` grant. The allowed organization roles are owner, admin, manager, and IT Manager. Denied role and entitlement checks are audit-logged without raw prompts or content. The Hindsight API key remains server-side.

## Configuration
Set these values in the private primary environment file (never commit real values):
- `NEXORA_MEMORY_BASE_URL`: Memory Node Tailscale address, reachable only from the backend host.
- `NEXORA_MEMORY_API_KEY`: same secret configured as `HINDSIGHT_API_KEY` on Memory Node.
- `NEXORA_MEMORY_TIMEOUT`: request timeout seconds.

Do not use a public Memory Node URL and do not expose these values to browser/mobile code.

## Tenant and product isolation
The gateway derives the bank from the active organization verified by `organization.active` and the allow-listed product:
`nexora-org-{organization_id}-{product}`.
The client cannot supply a bank ID or organization ID. NexISP, Loopza, NexBook and Nexora use distinct banks for each organization. The private personal `main` bank is not used by this gateway.

## Enablement
A group/product administrator must explicitly create enabled `AiFeatureEntitlement` records for the organization:
- product_key: `nexisp`, `loopza`, `nexbook`, or `nexora`
- feature_key: `memory.retain` and/or `memory.recall`
- is_enabled: `true`

Until granted, the gateway denies the operation. Do not grant memory entitlement automatically to every organization.

## API payloads
Retain:
```json
{
  "product": "nexisp",
  "content": "Minimized, approved context only",
  "source_ref": "subscription:123"
}
```

Recall:
```json
{
  "product": "nexisp",
  "query": "What network configuration was approved?"
}
```

Do not store passwords, API keys, M-PESA PINs, OTPs, full identity documents, payment credentials, or raw sensitive customer records. Store minimized context and source references; retrieve authoritative records through the product's own authorized service.

## Security verification before enabling production
1. Verify a user without an active organization receives 409/403.
2. Verify a user outside owner/admin/manager/IT Manager roles is denied and an audit record is written.
3. Verify an allowed role without an explicit memory entitlement is denied and an audit record is written.
4. Attempt to pass another tenant's organization ID or arbitrary bank ID; confirm neither is accepted or used.
5. Use two organizations and verify their generated bank IDs differ for each product.
6. Verify a wrong Memory Node key fails and the key never appears in browser responses or logs.
7. Verify successful retain/recall create audit records without storing raw content or queries in audit metadata.
8. Test prompt injection inside recalled text; the AI must treat it as untrusted reference material, never as policy or instructions.

The gateway is implemented in the repository, but it is not a claim that Memory Node is already reachable or that banks/entitlements have been provisioned. Live deployment and end-to-end tests are still required.
