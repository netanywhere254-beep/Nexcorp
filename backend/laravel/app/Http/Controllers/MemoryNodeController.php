<?php

namespace App\\Http\\Controllers;

use App\\Models\\AuditLog;
use App\\Models\\Organization;
use App\\Services\\MemoryNodeGateway;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\Gate;
use RuntimeException;
use Throwable;

class MemoryNodeController extends Controller
{
    public function retain(Request $request, MemoryNodeGateway $gateway): JsonResponse
    {
        $organization = $this->authorizeMemoryAccess($request);

        $validated = $request->validate([
            'product' => ['required', 'string', 'in:nexora,nexisp,loopza,nexbook'],
            'content' => ['required', 'string', 'min:3', 'max:12000'],
            'source_ref' => ['required', 'string', 'min:1', 'max:180'],
        ]);

        return $this->run(function () use ($request, $gateway, $validated, $organization) {
            return $gateway->retain(
                $organization,
                $request->user(),
                $validated['product'],
                $validated['content'],
                $validated['source_ref']
            );
        });
    }

    public function recall(Request $request, MemoryNodeGateway $gateway): JsonResponse
    {
        $organization = $this->authorizeMemoryAccess($request);

        $validated = $request->validate([
            'product' => ['required', 'string', 'in:nexora,nexisp,loopza,nexbook'],
            'query' => ['required', 'string', 'min:2', 'max:2000'],
        ]);

        return $this->run(function () use ($request, $gateway, $validated, $organization) {
            return $gateway->recall(
                $organization,
                $request->user(),
                $validated['product'],
                $validated['query']
            );
        });
    }

    /**
     * Resolve the active organization from trusted middleware state and audit
     * every denied role check for both retain and recall.
     */
    private function authorizeMemoryAccess(Request $request): Organization
    {
        $organization = $request->attributes->get('activeOrganization');

        abort_unless($organization instanceof Organization, 409, 'An active organization context is required.');

        if (! Gate::allows('useMemory', $organization)) {
            AuditLog::create([
                'organization_id' => $organization->id,
                'actor_user_id' => $request->user()->id,
                'action' => 'ai.memory.denied',
                'subject_type' => 'organization',
                'subject_id' => (string) $organization->id,
                'metadata' => ['reason' => 'role_not_authorized'],
            ]);

            abort(403, 'You are not authorized to use organization memory.');
        }

        return $organization;
    }

    private function run(callable $operation): JsonResponse
    {
        try {
            return response()->json(['status' => 'success', 'data' => $operation()]);
        } catch (RuntimeException $exception) {
            $status = match ($exception->getMessage()) {
                'Memory Node is not configured.' => 503,
                'Memory access is not enabled for this organization and product.' => 403,
                'Unsupported memory product.' => 422,
                default => 502,
            };

            return response()->json([
                'status' => 'unavailable',
                'message' => $exception->getMessage(),
            ], $status);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'unavailable',
                'message' => 'Memory Node could not complete the request.',
            ], 502);
        }
    }
}
