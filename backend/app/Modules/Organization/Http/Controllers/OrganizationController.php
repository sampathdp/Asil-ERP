<?php

namespace App\Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Actions\UpdateOrganizationProfile;
use App\Modules\Organization\Http\Requests\UpdateOrganizationRequest;
use App\Modules\Organization\Http\Requests\UpdateOrganizationSettingsRequest;
use App\Modules\Organization\Http\Resources\OrganizationResource;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Settings\OrganizationSettingKey;
use App\Modules\Organization\Settings\OrganizationSettings;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The current user's organization (company profile + business settings).
 * Authorisation is enforced by route middleware (organization.* / settings.*).
 */
class OrganizationController extends Controller
{
    /**
     * Show the company profile.
     */
    public function show(Request $request): OrganizationResource
    {
        return OrganizationResource::make($this->organization($request));
    }

    /**
     * Update the company profile.
     */
    public function update(UpdateOrganizationRequest $request, UpdateOrganizationProfile $action): OrganizationResource
    {
        $organization = $action->handle($this->organization($request), $request->validated());

        return OrganizationResource::make($organization)->withMessage('Company profile updated.');
    }

    /**
     * List business settings with their current values and defaults.
     */
    public function settings(Request $request, OrganizationSettings $settings): JsonResponse
    {
        return ApiResponse::message('Settings loaded.', $this->settingsPayload($this->organization($request), $settings));
    }

    /**
     * Update one or more business settings.
     */
    public function updateSettings(UpdateOrganizationSettingsRequest $request, OrganizationSettings $settings): JsonResponse
    {
        $organization = $this->organization($request);

        /** @var array<string, mixed> $values */
        $values = $request->validated('settings');
        $settings->update($organization, $values, (int) $request->user()?->getAuthIdentifier());

        return ApiResponse::message('Settings updated.', $this->settingsPayload($organization, $settings));
    }

    private function organization(Request $request): Organization
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return Organization::query()->findOrFail($user->organizationId());
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Organization $organization, OrganizationSettings $settings): array
    {
        $values = $settings->all($organization);

        return [
            'settings' => array_map(fn (OrganizationSettingKey $key) => [
                'key' => $key->value,
                'label' => $key->label(),
                'type' => $key->type(),
                'value' => $values[$key->value],
                'default' => $key->default(),
            ], OrganizationSettingKey::cases()),
        ];
    }
}
