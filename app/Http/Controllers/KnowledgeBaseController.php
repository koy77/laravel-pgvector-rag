<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\SearchRequest;
use App\Jobs\AnswerKnowledgeQuery;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;

final class KnowledgeBaseController extends Controller
{
    public function index(): View
    {
        return view('search', ['question' => null, 'plan' => null, 'results' => collect()]);
    }

    public function search(SearchRequest $request): View
    {
        $question = (string) $request->string('question');

        /** @var array{plan: array<string, mixed>, results: Collection<int, object>} $answer */
        $answer = dispatch_sync(new AnswerKnowledgeQuery($question));

        return view('search', [
            'question' => $question,
            'plan' => $answer['plan'],
            'results' => $answer['results'],
        ]);
    }
}
