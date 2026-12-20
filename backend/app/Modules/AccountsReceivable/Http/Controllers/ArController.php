<?php

namespace App\Modules\AccountsReceivable\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Support\Amounts;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class ArController extends Controller
{
    protected function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    /** 403 unless the user holds at least one of the permissions. */
    protected function allow(Request $request, string ...$permissions): OrganizationMember
    {
        $user = $this->actor($request);
        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return $user;
            }
        }
        abort(403, 'You do not have permission to do this.');
    }

    /** @param array<string, mixed>|list<mixed>|null $data */
    protected function ok(mixed $data, string $message = '', int $status = 200): JsonResponse
    {
        $body = ['success' => true];
        if ($message !== '') {
            $body['message'] = $message;
        }
        $body['data'] = $data;

        return new JsonResponse($body, $status);
    }

    /**
     * @template T
     *
     * @param  LengthAwarePaginator<int, T>  $page
     * @param  Closure(T): mixed  $map
     */
    protected function page(LengthAwarePaginator $page, Closure $map): JsonResponse
    {
        return new JsonResponse([
            'success' => true,
            'data' => collect($page->items())->map($map)->values()->all(),
            'meta' => ['pagination' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'last_page' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
            ]],
        ]);
    }

    /**
     * Amount rule: decimal string, 4 places at most.
     *
     * @return list<string>
     */
    protected function amountRule(): array
    {
        return ['required', 'string', 'regex:'.Amounts::REGEX];
    }
}
