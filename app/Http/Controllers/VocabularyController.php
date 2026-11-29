<?php

namespace App\Http\Controllers;

use App\Models\Card;
use App\Models\Language;
use App\Models\LearnerCard;
use App\Services\CardReporter;
use App\Services\SessionBuilder;
use App\Services\Vocabulary;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The vocabulary for learners (SPECIFICATION.md §6.7): read-only, with the learner's progress,
 * adding words to the next session and reporting mistakes.
 */
class VocabularyController extends Controller
{
    private const SORTS = ['from', 'to', 'complexity'];

    public function __construct(private Vocabulary $vocabulary, private SessionBuilder $builder) {}

    /**
     * The card list. With a direction, each card is shown from that side, with its status.
     * Without one, all language pairs are listed in the order the cards are stored.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $directions = $this->vocabulary->directions();
        $direction = collect($directions)->first(fn ($d) => $this->directionKey(...$d) === $request->query('direction'));
        [$from, $to] = $direction ?? [null, null];

        $sort = in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'from';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $query = $this->vocabulary->filtered(
            $direction ? [$from->id, $to->id] : null,
            $request->integer('complexity') ?: null,
            is_string($q = $request->query('q')) ? trim($q) : '',
            $request->boolean('notes'),
        )->select('cards.*')->with('lang1', 'lang2');

        if ($from) {
            $query->leftJoin('learner_cards as lc', fn (JoinClause $join) => $join
                ->on('lc.card_id', '=', 'cards.id')
                ->where('lc.user_id', '=', $user->id)
                ->where('lc.from_lang_id', '=', $from->id))
                ->addSelect('lc.id as progress_id', 'lc.retry as progress_retry');
        }

        if ($sort === 'complexity') {
            $query->orderBy('cards.complexity', $dir);
        } elseif ($from) {
            // The word on the chosen side, whichever column the card stores it in.
            $side = $sort === 'from' ? 'cards.lang1_id = ?' : 'cards.lang1_id <> ?';
            $query->orderByRaw("CASE WHEN {$side} THEN cards.word1 ELSE cards.word2 END {$dir}", [$from->id]);
        } else {
            $query->orderBy($sort === 'from' ? 'cards.word1' : 'cards.word2', $dir);
        }

        $cards = $query->orderBy('cards.id', $dir)->paginate(50);

        return response()->json([
            'cards' => $cards->getCollection()->map(function (Card $card) use ($from) {
                [$cardFrom, $cardTo] = $this->sides($card, $from?->id ?? $card->lang1_id);

                return [
                    'id' => $card->id,
                    'from' => $cardFrom->only('id', 'code', 'name'),
                    'from_word' => $card->sideField('word', $cardFrom->id),
                    'to' => $cardTo->only('id', 'code', 'name'),
                    'to_word' => $card->sideField('word', $cardTo->id),
                    'complexity' => $card->complexity,
                    'status' => $from ? $this->status($card->progress_id, $card->progress_retry) : null,
                ];
            }),
            'total' => $cards->total(),
            'page' => $cards->currentPage(),
            'last_page' => $cards->lastPage(),
            'directions' => array_map(fn ($d) => [
                'key' => $this->directionKey(...$d),
                'label' => "{$d[0]->name} → {$d[1]->name}",
                'from' => $d[0]->only('id', 'code', 'name'),
                'to' => $d[1]->only('id', 'code', 'name'),
            ], $directions),
        ]);
    }

    /**
     * One card with both sides, and the learner's status in both directions.
     */
    public function show(Request $request, Card $card): JsonResponse
    {
        $card->load('lang1', 'lang2');
        $progress = LearnerCard::where('user_id', $request->user()->id)
            ->where('card_id', $card->id)
            ->get()
            ->keyBy('from_lang_id');

        return response()->json([
            'card' => [
                ...$card->toApi(),
                'lang1' => $card->lang1->only('id', 'code', 'name'),
                'lang2' => $card->lang2->only('id', 'code', 'name'),
            ],
            'directions' => array_map(function (array $pair) use ($progress) {
                [$from, $to] = $pair;
                $record = $progress[$from->id] ?? null;

                return [
                    'from' => $from->only('id', 'code', 'name'),
                    'to' => $to->only('id', 'code', 'name'),
                    'status' => $this->status($record?->id, $record?->retry),
                ];
            }, [[$card->lang1, $card->lang2], [$card->lang2, $card->lang1]]),
        ]);
    }

    /**
     * Adds the chosen words to the learner's next session in a direction (§6.7, §8.2 step 1).
     */
    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            // One page of the list (§6.7).
            'ids' => ['required', 'array', 'max:50'],
            'ids.*' => ['integer'],
            'from_lang_id' => ['required', 'integer', 'exists:languages,id'],
            'to_lang_id' => ['required', 'integer', 'exists:languages,id', 'different:from_lang_id'],
        ], [
            'ids.required' => 'Select at least one card first.',
            'ids.max' => 'Select at most 50 cards at a time.',
        ]);

        $user = $request->user();
        $from = Language::findOrFail($data['from_lang_id']);
        $to = Language::findOrFail($data['to_lang_id']);
        ['added' => $added, 'active' => $active] = $this->builder->addToNextSession($user, $from->id, $to->id, $data['ids']);

        if ($added === 0 && $active === 0) {
            throw ValidationException::withMessages(['ids' => "These cards are not in {$from->name} – {$to->name}."]);
        }

        $messages = [];
        if ($added > 0) {
            $messages[] = "Added {$added} ".Str::plural('card', $added)." to your next {$from->name} → {$to->name} session.";
            if ($this->builder->openSession($user, $from->id, $to->id)) {
                $messages[] = 'The open session stays as it is, so '.($added === 1 ? 'it comes' : 'they come').' in the session after it.';
            }
        }
        if ($active > 0) {
            $messages[] = $active === 1
                ? 'One card is already being learned, so it comes in every session anyway.'
                : "{$active} cards are already being learned, so they come in every session anyway.";
        }

        return response()->json(['message' => implode(' ', $messages), 'added' => $added]);
    }

    /**
     * Emails a report of a wrong card to the first admin. The learner chooses the language of
     * the correction, since the vocabulary has no direction of its own (§6.7).
     */
    public function report(Request $request, Card $card, CardReporter $reporter): JsonResponse
    {
        $data = $request->validate([
            'to_lang_id' => ['required', 'integer', Rule::in([$card->lang1_id, $card->lang2_id])],
            ...CardReporter::RULES,
        ], [
            ...CardReporter::MESSAGES,
            'to_lang_id.in' => 'Choose one of the card’s languages.',
        ]);

        $card->load('lang1', 'lang2');
        [$to, $from] = $this->sides($card, (int) $data['to_lang_id']);

        $sent = $reporter->send(
            $request->user(),
            $card,
            $from,
            $to,
            $data['correction'] ?? null,
            $data['comment'] ?? null,
            fromVocabulary: true,
        );

        return $sent
            ? response()->json(['message' => 'Thank you. The report was sent to the admin.'])
            : response()->json(['message' => 'The report could not be sent. Try again later.'], 503);
    }

    /**
     * The card's languages, the given one first.
     *
     * @return array{Language, Language}
     */
    private function sides(Card $card, int $firstLanguageId): array
    {
        return $card->sideOf($firstLanguageId) === 1 ? [$card->lang1, $card->lang2] : [$card->lang2, $card->lang1];
    }

    /**
     * "new" without a progress record, otherwise "learning" (active) or "learned" (§3).
     */
    private function status(?int $progressId, ?int $retry): string
    {
        return match (true) {
            $progressId === null => 'new',
            $retry > 0 => 'learning',
            default => 'learned',
        };
    }

    /** "7-3" for the direction from language 7 to language 3. */
    private function directionKey(Language $from, Language $to): string
    {
        return "{$from->id}-{$to->id}";
    }
}
