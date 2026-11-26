<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\IndexPageCard;
use App\Models\PageCard;
use Database\Seeders\KbDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class KnowledgeBasePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            self::markTestSkipped('The knowledge base requires PostgreSQL with pgvector.');
        }

        $this->seed(KbDemoSeeder::class);
        PageCard::query()->pluck('id')->each(fn (int $id) => IndexPageCard::dispatchSync($id));
    }

    public function test_the_search_page_renders(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Hybrid retrieval over PostgreSQL pgvector');
    }

    public function test_a_search_returns_a_ranked_table(): void
    {
        $response = $this->post('/search', ['question' => 'the pump stops after ten minutes and shows E21']);

        $response->assertOk()
            ->assertSee('RRF score')
            ->assertSee('C-24 Controller');
    }

    public function test_the_question_is_required(): void
    {
        $this->from('/')->post('/search', ['question' => ''])->assertSessionHasErrors('question');
    }
}
