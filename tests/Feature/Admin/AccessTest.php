<?php

namespace Tests\Feature\Admin;

use App\Models\Card;
use App\Models\Language;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every admin API route, with every method it accepts, is closed to learners and guests.
 * The routes are read from the router, so new admin routes are covered without changing this test.
 */
class AccessTest extends TestCase
{
    use RefreshDatabase;

    private Card $card;

    private Language $language;

    protected function setUp(): void
    {
        parent::setUp();

        $en = Language::factory()->create(['code' => 'en', 'name' => 'English']);
        $de = Language::factory()->create(['code' => 'de', 'name' => 'German']);
        $this->language = $en;
        $this->card = Card::factory()->create(['lang1_id' => $en->id, 'word1' => 'dog', 'lang2_id' => $de->id, 'word2' => 'der Hund']);
    }

    public function test_learners_get_403_on_every_admin_route(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertEveryAdminRouteReturns(403);
    }

    public function test_guests_get_401_on_every_admin_route(): void
    {
        $this->assertEveryAdminRouteReturns(401);
    }

    public function test_the_admin_routes_include_every_card_change(): void
    {
        $requests = array_map(fn (array $r) => "{$r[0]} {$r[1]}", $this->adminRequests());

        foreach ([
            "POST api/admin/cards",
            "PUT api/admin/cards/{$this->card->id}",
            "PATCH api/admin/cards/{$this->card->id}",
            "DELETE api/admin/cards/{$this->card->id}",
            'PATCH api/admin/cards',
            'DELETE api/admin/cards',
        ] as $expected) {
            $this->assertContains($expected, $requests);
        }
    }

    private function assertEveryAdminRouteReturns(int $status): void
    {
        $before = $this->snapshot();

        // A body that would be valid for a card, so a request let through by mistake would change it.
        $body = [
            'ids' => [$this->card->id],
            'lang1_id' => $this->card->lang1_id, 'word1' => 'changed', 'notes1' => '', 'examples1' => '',
            'lang2_id' => $this->card->lang2_id, 'word2' => 'geändert', 'notes2' => '', 'examples2' => '',
            'complexity' => 1, 'code' => 'xx', 'name' => 'Changed',
        ];

        foreach ($this->adminRequests() as [$method, $uri]) {
            $this->json($method, "/{$uri}", $method === 'GET' ? [] : $body)
                ->assertStatus($status, "{$method} /{$uri}");
        }

        $this->assertSame($before, $this->snapshot(), 'An admin route changed data for a non-admin.');
    }

    /**
     * Method and URI of every admin route, with route parameters filled in with existing records.
     *
     * @return list<array{string, string}>
     */
    private function adminRequests(): array
    {
        $requests = [];

        foreach (app('router')->getRoutes() as $route) {
            /** @var Route $route */
            if (! str_starts_with($route->uri(), 'api/admin')) {
                continue;
            }

            $uri = str_replace(
                ['{card}', '{language}'],
                [$this->card->id, $this->language->id],
                $route->uri(),
            );
            $this->assertStringNotContainsString('{', $uri, "Fill in the parameter of {$route->uri()} in AccessTest.");

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $requests[] = [$method, $uri];
            }
        }

        $this->assertNotEmpty($requests, 'No admin routes found.');

        return $requests;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshot(): array
    {
        return collect(['cards', 'languages', 'users'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
            ->all();
    }
}
