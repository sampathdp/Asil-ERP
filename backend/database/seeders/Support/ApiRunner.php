<?php

namespace Database\Seeders\Support;

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Testing\Concerns\InteractsWithAuthentication;
use Illuminate\Foundation\Testing\Concerns\MakesHttpRequests;
use RuntimeException;

/**
 * Calls the application's own HTTP API in-process as a given user, so seeded data goes through
 * the same validation, policies and state machines as real use. Local seeding only.
 */
class ApiRunner
{
    use InteractsWithAuthentication;
    use MakesHttpRequests;

    public function __construct(protected Application $app)
    {
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
            'Accept' => 'application/json',
        ]);
        // In-process calls carry no session token (the test suite skips CSRF the same way).
        $this->withoutMiddleware([
            \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(User $actor, string $uri, array $payload = []): array
    {
        $this->actingAs($actor);

        return $this->unwrap('POST', $uri, $this->postJson($uri, $payload));
    }

    /** @return array<string, mixed> */
    public function get(User $actor, string $uri): array
    {
        $this->actingAs($actor);

        return $this->unwrap('GET', $uri, $this->getJson($uri));
    }

    /** @return array<string, mixed> */
    private function unwrap(string $method, string $uri, \Illuminate\Testing\TestResponse $response): array
    {
        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException("{$method} {$uri} failed with {$response->getStatusCode()}: ".mb_substr((string) $response->getContent(), 0, 800));
        }

        return (array) $response->json();
    }
}
