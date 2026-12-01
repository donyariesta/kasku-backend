<?php

namespace App\Http\Controllers\Api;

use App\Models\Setting;
use App\Support\Constants;
use App\Support\GoogleTagId;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettingController extends BaseApiController
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json([]);
        }

        return response()->json(Setting::where('tenantId', $tenantId)->get());
    }

    public function show(Request $request, int $fieldId): JsonResponse
    {
        $tenantId = $this->resolveTenantId($request);
        if (!$tenantId) {
            return response()->json(null);
        }

        return response()->json(
            Setting::where('tenantId', $tenantId)->where('fieldId', $fieldId)->first()
        );
    }

    public function upsert(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureRole($request, [Roles::SUPER_ADMIN, Roles::TENANT_ADMIN])) {
            return $forbidden;
        }

        $payload = $request->validate([
            'tenantId' => 'required|uuid',
            'fieldId' => ['required', 'integer', Rule::notIn([Constants::SETTING_FINANCIAL_PERIOD])],
            'datetimeValue' => 'nullable|date',
            'dateValue' => 'nullable|date',
            'stringValue' => 'nullable|string',
            'booleanValue' => 'nullable|boolean',
            'numberValue' => 'nullable|integer',
            'jsonValue' => 'nullable',
            'blobValue' => 'nullable|string',
        ]);

        if ($this->resolveTenantId($request) !== $payload['tenantId'] && $request->user()?->role !== Roles::SUPER_ADMIN) {
            return response()->json(['error' => 'Forbidden: Insufficient Permissions'], 403);
        }

        $payload = $this->sanitizeGoogleTag($payload);
        if ($payload === null) {
            return response()->json([
                'message' => GoogleTagId::INVALID_MESSAGE,
                'errors' => ['stringValue' => [GoogleTagId::INVALID_MESSAGE]],
            ], 422);
        }

        $setting = Setting::updateOrCreate(
            ['tenantId' => $payload['tenantId'], 'fieldId' => $payload['fieldId']],
            $payload
        );

        return response()->json($setting);
    }

    /** Returns null when the Google tag ID is invalid. */
    private function sanitizeGoogleTag(array $payload): ?array
    {
        if ((int) $payload['fieldId'] !== Constants::SETTING_GOOGLE_TAG_ID) {
            return $payload;
        }

        $tagId = GoogleTagId::normalize($payload['stringValue'] ?? null);
        if ($tagId !== null && !GoogleTagId::isValid($tagId)) {
            return null;
        }

        return [
            'tenantId' => $payload['tenantId'],
            'fieldId' => $payload['fieldId'],
            'stringValue' => $tagId,
            'datetimeValue' => null,
            'dateValue' => null,
            'booleanValue' => null,
            'numberValue' => null,
            'jsonValue' => null,
            'blobValue' => null,
        ];
    }
}
