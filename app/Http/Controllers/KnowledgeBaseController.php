<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SearchRequest;
use App\Jobs\AnswerKnowledgeQuery;
use App\Models\PageCard;
use App\Services\Search\SearchHit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class KnowledgeBaseController extends Controller
{
    public function index(): View
    {
        return view('search', [
            'question' => null,
            'plan' => null,
            'results' => collect(),
            'dbReady' => $this->databaseIsReachable(),
            'schemaReady' => $this->schemaIsReady(),
            'corpusReady' => $this->corpusIsReady(),
        ]);
    }

    public function search(SearchRequest $request): View|RedirectResponse
    {
        if (! $this->corpusIsReady()) {
            return redirect()
                ->route('kb.index')
                ->with('setup_error', 'The corpus is not indexed yet. Run: php artisan kb:demo --fresh');
        }

        $question = (string) $request->string('question');

        /** @var array{plan: array<string, mixed>, results: Collection<int, SearchHit>} $answer */
        $answer = dispatch_sync(new AnswerKnowledgeQuery($question));

        return view('search', [
            'question' => $question,
            'plan' => $answer['plan'],
            'results' => $answer['results'],
            'dbReady' => true,
            'schemaReady' => true,
            'corpusReady' => true,
        ]);
    }

    /**
     * The first page a reviewer opens must explain a broken setup instead of
     * throwing a stack trace. Each step is checked separately, because "no
     * database", "no tables" and "no data" need three different fixes.
     */
    private function databaseIsReachable(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function schemaIsReady(): bool
    {
        try {
            return $this->databaseIsReachable() && Schema::hasTable('page_cards');
        } catch (Throwable) {
            return false;
        }
    }

    private function corpusIsReady(): bool
    {
        try {
            return $this->schemaIsReady() && PageCard::query()->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
