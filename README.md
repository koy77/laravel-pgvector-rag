# laravel-pgvector-rag

**Hybrid retrieval for a RAG assistant on Laravel 12 + PostgreSQL/pgvector: an LLM turn planner, four retrieval channels and weighted reciprocal rank fusion.**

[![tests](https://github.com/koy77/laravel-pgvector-rag/actions/workflows/ci.yml/badge.svg)](https://github.com/koy77/laravel-pgvector-rag/actions/workflows/ci.yml)

This repository is a standalone, sanitized demo of the retrieval layer behind the **farmandask**
assistant ([farmandask.app](https://farmandask.app), currently in pilot with real users). It contains
no client code and no client data: the corpus is synthetic, the domain is a generic equipment manual,
and the model calls sit behind contracts, so the whole path runs without an API key.

What is real here is the architecture and its behaviour: the planner's contract, the four retrieval
channels, the fusion maths, the pgvector queries, the scope and boost rules, the queue-based indexing
and the tests that pin all of it down.

---

## Why this shape

A single cosine search over document chunks answers "what is similar to this question". It does not
answer three things a support assistant needs:

1. **Exact terms.** An error code, a model number or a part name has no useful embedding; the user
   typed `E21` and the page either contains `E21` or it does not.
2. **Intent.** "How do I set the start pressure" and "what is the start pressure" are lexically close
   and need different pages.
3. **Conversation.** "And for a shallow well?" carries no retrievable content until the previous turn
   is folded into a standalone query.

So the pipeline plans the turn first, then searches four channels, then fuses their rankings.

```
question
   │
   ├─ TurnPlanner (LLM, JSON) ──► kind · intents · intent_phrase · must_terms
   │                              standalone_query · strategy · scope
   │
   ├─ EmbeddingProvider ────────► query vector, intent vector
   │
   ▼
HybridSearchService
   ├─ question channel   : cosine(question vector)          ─┐
   ├─ summary channel    : cosine(summary vector)            │  ranked lists
   ├─ intent channel     : cosine(intent phrase)             │  (page cards)
   └─ fts channel        : ts_rank_cd(websearch_to_tsquery)  ─┘
   │
   ├─ ReciprocalRankFusion: score = Σ weight / (k + rank)
   ├─ intent boost · geo boost
   ├─ similarity gate · limit
   ▼
ranked page cards with per-channel provenance
```

## The planner

`App\Services\Chat\TurnPlanner` is the first model call of a turn. It never retrieves and never
answers; it returns a plan:

```json
{
  "kind": "new_question|follow_up|clarification|smalltalk",
  "intents": ["identify"],
  "knowledge": "unknown|known",
  "intent_phrase": "wants to understand what error E21 means on the controller",
  "must_terms": ["E21"],
  "standalone_query": "controller error E21 pump stops after ten minutes",
  "strategy": "new|refine|switch",
  "scope": "same_pages|corpus",
  "needs_retrieval": true,
  "answer_language": "en"
}
```

Model output is treated as untrusted. `normalize()` drops intent codes that are not in
`App\Support\KbIntents`, forces unknown enums back to safe defaults, rewrites `intent_phrase` into the
`wants to …` form the corpus uses, caps list lengths, and resolves `same_pages` to `corpus` when there
are no previous sources to scope to. A model that returns garbage, times out or returns no JSON at all
degrades to a deterministic fallback: the raw question, no intents, full corpus. Retrieval never
depends on the model behaving — the failure path is covered by tests.

`intents` and `intent_phrase` come from one vocabulary (`KbIntents`): the same block of codes is
embedded into the planner prompt and into every page card, so both live in one embedding space.

## Four channels

| Channel | Query | What only it can find |
|---|---|---|
| `question` | cosine of the card's question vector | the page that asks the user's question in other words |
| `summary` | cosine of the card's summary vector | topical proximity, used as a tie breaker |
| `intent` | cosine of the intent phrase, weighted by knowledge state | "what kind of thing is being asked" |
| `fts` | `ts_rank_cd(search_vector, websearch_to_tsquery('simple', q))` | `E21`, `C-48`, `SP-40` — exact tokens |

Each vector channel is a single SQL statement:

```sql
select c.id as page_card_id, ..., max(1 - (v.embedding <=> ?::vector)) as similarity
from page_card_vectors v
join page_cards c on c.id = v.page_card_id
...
where v.kind = 'question' and v.model = ?
group by ...
having max(1 - (v.embedding <=> ?::vector)) >= ?   -- the similarity gate
order by similarity desc
limit ?
```

The intent channel indexes both knowledge variants of every intent phrase
(`intent:identify:unknown` / `intent:identify:known`) and discounts the variant that does not match
the planner's `knowledge` field by half instead of discarding it.

## Weighted reciprocal rank fusion

`App\Services\Search\ReciprocalRankFusion` is pure: ranked lists in, fused scores out.

```
score(d) = Σ_channels  weight(channel) / (k + rank(d, channel))
```

Default weights (`config/kb.php`): question `1.0`, intent `0.6`, fts `0.5`, summary `0.25`; `k = 60`.
A document found by two channels therefore outranks a document that is first in one channel but
absent everywhere else — which is the point of fusing ranks rather than scores. Note what is *not*
fused: raw cosine values and `ts_rank_cd` values live on incomparable scales, so only ordinal rank
enters the formula, and the fused row keeps per-channel provenance (`question:1, fts:2`) for
inspection.

Two bounded multipliers run after fusion: cards that declare the planner's intent get `× 1.2`, and
documents from the reader's country/region get `× 1.3 / × 1.25`. Both are config values, both are
recorded in `origins`, and neither can replace a measured score — they only break ties.

## Running it

### One command (Docker)

```bash
docker compose up --build
```

Open <http://localhost:8000>. The container waits for PostgreSQL, runs the migrations, seeds the demo
corpus, indexes it and serves the page, so there is nothing else to install. First build takes a couple
of minutes (Composer install); later starts are instant.

![The search page](docs/screenshot.png)

### Local PHP 8.3+

```bash
make up          # PostgreSQL 16 + pgvector on :5439 (creates kb and kb_test)
make install     # composer install, .env, app key, migrations
make demo        # seeds the corpus, indexes it, prints the retrieval trace
make serve       # http://127.0.0.1:8000
```

`make install` needs a local PHP with `pdo_pgsql` and a Composer binary: a bare clone has no `vendor/`,
so `php artisan` does not run until dependencies are installed.

### Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| `Failed opening required .../vendor/autoload.php` | dependencies not installed | `composer install` |
| The page says the database is not reachable | PostgreSQL is not up | `docker compose up -d db` or `make up` |
| The page says the corpus is empty | schema exists, no demo data | `php artisan kb:demo --fresh` |
| `SQLSTATE[42P01] relation "page_cards" does not exist` | migrations not run | `php artisan migrate --force` |
| Port 5439 or 8000 already in use | another service owns the port | change the mapping in `docker-compose.yml` |
| `composer install` refuses the PHP version | local PHP is older than 8.3 | use the Docker path above |


The demo command runs the whole path — planner, embeddings, four channels, fusion — and prints each
step, including the per-channel rankings before fusion. Without `OPENAI_API_KEY` the planner is
replaced by a scripted client and the embedder by a deterministic hashing provider
(`LocalHashEmbeddingProvider`), so the command works out of the box. Pass `--llm` to send the same
questions through OpenAI; set `KB_EMBEDDING_PROVIDER=openai` to index with `text-embedding-3-large`.

```bash
make test        # PHPUnit: unit tests for fusion/planner + feature tests on real pgvector
make analyse     # PHPStan, larastan level 8
make lint        # Pint, style check
```

Feature tests are skipped when the connection is not PostgreSQL — none of the retrieval SQL exists on
SQLite, and faking it would test nothing.

### What the demo prints

```
8 page cards indexed with local-hash-v1-1024 (1024 dims)

Q: The pump stops after about ten minutes and the display shows E21. What does that mean?
plan: kind=new_question intents=[identify] knowledge=known strategy=new scope=corpus must_terms=[E21]
query: controller error E21 pump stops after ten minutes
intent phrase: wants to understand what error E21 means on the controller
  question vector → page card 4 (p.5) 0.354
  intent vector   → page cards 1, 4, 7   1.000
  full text       → page cards 1 (1.100), 4 (0.800), 8 (0.600)
+---+-----------+----------------------------------------+----+-------+---------+-------------------------------------+
| # | page card | document                               | p. | sim   | score   | channels                            |
+---+-----------+----------------------------------------+----+-------+---------+-------------------------------------+
| 1 | 4         | C-24 Controller — User Guide           | 5  | 1.000 | 0.04096 | question, intent, fts, intent_boost |
| 2 | 1         | SP-40 Solar Pump — Installation and O… | 12 | 1.000 | 0.02164 | intent, fts, intent_boost           |
+---+-----------+----------------------------------------+----+-------+---------+-------------------------------------+
```

Read the first block and the answer is visible: full text alone ranks page 12 above the error-code
page, and page 12 also wins the raw `ts_rank_cd` — fusion puts the E21 page first because the
question channel and the intent channel agree with full text on it. That is the whole argument for
fusing four ranked lists instead of trusting one score.

With the local hashing embedder the summary channel usually stays under the similarity gate (it is a
lexical model, not a semantic one); the question, intent and full-text channels carry the demo. Under
`--llm` with `text-embedding-3-large` the summary channel becomes a real tie breaker.

## Data model

```
documents ─┬─ document_pages ── page_cards ── page_card_vectors
           │   (page number)     (question,     (kind, ref_key, model,
           │                      summary,       embedding vector(N))
           │                      body,
           │                      intents jsonb,
           │                      search_vector tsvector generated)
```

- **Page cards, not chunks.** Retrieval units are pages distilled into a question, a summary and the
  intents the page serves; chunking a PDF and searching fragments produces context too thin to answer
  from.
- **Vectors in their own table.** One card has several vectors (question, summary, two per intent), and
  a re-index with a different model must not overwrite rows still in use — each row carries `model`,
  and the job deletes vectors from other models only after the new ones are written.
- **Generated `tsvector`.** The full-text column is `GENERATED ALWAYS AS (to_tsvector('simple', …)) STORED`
  with a GIN index, so it cannot drift from the card text. `simple` is deliberate for a mixed-language
  corpus: stemming is left to the embedding channels.
- **Idempotent indexing.** `IndexPageCard` upserts on `(page_card_id, ref_key, model)` and runs on the
  `kb` queue with `tries=3` and backoff, so a replayed job converges instead of duplicating vectors.

## Design decisions worth arguing about

- **RRF instead of a weighted sum of scores.** Cosine similarity and `ts_rank_cd` have no common scale;
  normalising them per query is fragile and corpus-dependent. Rank fusion needs only the ordering, is
  stable when a channel's scores shift magnitude, and degrades gracefully when a channel returns
  nothing.
- **The planner is a separate, cheap call.** One JSON completion at `temperature 0` before retrieval
  buys query rewriting, intent classification and scope selection. It is also the only place that can
  fail without breaking the answer: everything downstream has a deterministic fallback.
- **A similarity gate on top of fusion.** Fusion can lift a weak match that appears late in four
  channels; the gate drops anything below `KB_MIN_SIMILARITY` regardless of rank, so a card cannot
  enter the answer just because the corpus is small.
- **Contracts at the model boundary.** `EmbeddingProvider` and `JsonCompletionClient` exist because the
  providers really do vary (OpenAI in production, Gemini as an alternative, a deterministic local
  provider for demo and CI). Everything else is a concrete class — no repository-per-model layer.
- **Business logic in jobs.** `IndexPageCard` and `AnswerKnowledgeQuery` own their scenarios; the
  controller only validates and dispatches, and the services underneath stay stateless and reusable.

## Repository layout

```
app/
├── Console/Commands/        kb:demo, kb:index
├── Contracts/               EmbeddingProvider, JsonCompletionClient
├── Http/                    thin controller + FormRequest
├── Jobs/                    IndexPageCard (queue), AnswerKnowledgeQuery (sync)
├── Models/                  Document, DocumentPage, PageCard, PageCardVector
├── Services/
│   ├── Chat/TurnPlanner.php          the planner and its normalisation
│   ├── Embeddings/                   OpenAI + deterministic local provider
│   ├── Llm/                          OpenAI JSON client + null client
│   └── Search/
│       ├── HybridSearchService.php    four channels + boosts + gate
│       └── ReciprocalRankFusion.php   pure ranking maths
└── Support/KbIntents.php             single source of truth for intents
config/kb.php                          every retrieval number, one place
database/seeders/KbDemoSeeder.php      synthetic corpus (pump manual, controller, bulletin)
tests/Unit/                            fusion maths, planner normalisation, local embedder
tests/Feature/                         pgvector queries, scope, boosts, HTTP page
```

## Production notes

The pilot system this is extracted from adds the parts that are not interesting as a demo: PDF
ingestion with OCR and table extraction, LLM-generated page cards with a review workflow, streaming
answers with TTS, per-tenant configuration, prompt/version tracing and evaluation of retrieval quality
on real questions. The retrieval core is the same: plan, search four channels, fuse, boost, gate.

## License

MIT.
