<?php

namespace Tests\Feature\Learn;

use App\Mail\CardReported;
use App\Models\Card;
use App\Models\Language;
use App\Models\LearnerCard;
use App\Models\StudySession;
use App\Models\User;
use App\Services\ProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The vocabulary for learners (SPECIFICATION.md §6.7).
 */
class VocabularyTest extends TestCase
{
    use RacesProgressInserts;
    use RefreshDatabase;

    private User $learner;

    private Language $en;

    private Language $de;

    protected function setUp(): void
    {
        parent::setUp();

        User::factory()->admin()->create(['email' => 'admin@example.com']);
        $this->learner = User::factory()->create(['username' => 'anna', 'email' => 'anna@example.com', 'session_size' => 2, 'postpone_sessions' => 10]);
        $this->en = Language::factory()->create(['code' => 'en', 'name' => 'English']);
        $this->de = Language::factory()->create(['code' => 'de', 'name' => 'German']);
        $this->actingAs($this->learner);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function card(string $en, string $de, array $attributes = []): Card
    {
        return Card::factory()->create(['lang1_id' => $this->en->id, 'word1' => $en, 'lang2_id' => $this->de->id, 'word2' => $de, ...$attributes]);
    }

    private function deToEn(): string
    {
        return "{$this->de->id}-{$this->en->id}";
    }

    /**
     * @param  list<int>  $ids
     */
    private function add(array $ids, ?Language $from = null, ?Language $to = null): TestResponse
    {
        return $this->postJson('/api/vocabulary/next-session', [
            'ids' => $ids,
            'from_lang_id' => ($from ?? $this->en)->id,
            'to_lang_id' => ($to ?? $this->de)->id,
        ]);
    }

    private function startStudy(): StudySession
    {
        $id = $this->postJson('/api/learn', ['from_lang_id' => $this->en->id, 'to_lang_id' => $this->de->id])->json('session_id');

        return StudySession::findOrFail($id);
    }

    public function test_guests_cannot_see_the_vocabulary(): void
    {
        auth()->logout();
        $card = $this->card('dog', 'Hund');

        $this->getJson('/api/vocabulary')->assertUnauthorized();
        $this->getJson("/api/vocabulary/{$card->id}")->assertUnauthorized();
        $this->add([$card->id])->assertUnauthorized();
    }

    public function test_learners_still_cannot_use_the_admin_card_list(): void
    {
        $this->getJson('/api/admin/cards')->assertForbidden();
    }

    public function test_lists_and_searches_all_cards(): void
    {
        $this->card('dog', 'Hund', ['notes2' => 'der Köter']);
        $this->card('cat', 'Katze');

        $this->getJson('/api/vocabulary')
            ->assertOk()
            ->assertJsonPath('total', 2)
            // Sorted by the first word; without a direction there is no status.
            ->assertJsonPath('cards.0.from_word', 'cat')
            ->assertJsonPath('cards.0.to.name', 'German')
            ->assertJsonPath('cards.0.status', null)
            ->assertJsonPath('directions.0.label', 'English → German')
            ->assertJsonPath('directions.1.label', 'German → English');

        $this->getJson('/api/vocabulary?q=hun')->assertJsonPath('total', 1)->assertJsonPath('cards.0.to_word', 'Hund');
        $this->getJson('/api/vocabulary?q=köter')->assertJsonPath('total', 0);
        $this->getJson('/api/vocabulary?q=köter&notes=1')->assertJsonPath('total', 1);
        $this->getJson('/api/vocabulary?q[]=hun')->assertOk()->assertJsonPath('total', 2);
    }

    public function test_a_direction_shows_cards_from_its_side_with_the_status(): void
    {
        $dog = $this->card('dog', 'Hund');
        $this->card('apple', 'Zebra');
        LearnerCard::create(['user_id' => $this->learner->id, 'card_id' => $dog->id, 'from_lang_id' => $this->de->id, 'retry' => 2]);
        // Progress of another learner and of the other direction does not count.
        LearnerCard::create(['user_id' => User::factory()->create()->id, 'card_id' => $dog->id, 'from_lang_id' => $this->de->id, 'retry' => 0]);

        $this->getJson("/api/vocabulary?direction={$this->deToEn()}")
            ->assertOk()
            ->assertJsonPath('cards.0.from_word', 'Hund')
            ->assertJsonPath('cards.0.from.code', 'de')
            ->assertJsonPath('cards.0.to_word', 'dog')
            ->assertJsonPath('cards.0.status', 'learning')
            ->assertJsonPath('cards.1.from_word', 'Zebra')
            ->assertJsonPath('cards.1.status', 'new');

        $this->getJson("/api/vocabulary?direction={$this->en->id}-{$this->de->id}")
            ->assertJsonPath('cards.0.from_word', 'apple')
            ->assertJsonPath('cards.1.status', 'new');

        $this->getJson("/api/vocabulary?direction={$this->deToEn()}&sort=from&dir=desc")
            ->assertJsonPath('cards.0.from_word', 'Zebra');
    }

    public function test_shows_a_card_with_both_directions(): void
    {
        $dog = $this->card('dog', 'Hund', ['examples2' => 'Der Hund bellt.']);
        LearnerCard::create(['user_id' => $this->learner->id, 'card_id' => $dog->id, 'from_lang_id' => $this->en->id, 'retry' => 0, 'learned_session' => 3]);

        $this->getJson("/api/vocabulary/{$dog->id}")
            ->assertOk()
            ->assertJsonPath('card.word2', 'Hund')
            ->assertJsonPath('card.examples2', 'Der Hund bellt.')
            ->assertJsonPath('card.lang1.name', 'English')
            ->assertJsonPath('directions.0.from.code', 'en')
            ->assertJsonPath('directions.0.status', 'learned')
            ->assertJsonPath('directions.1.from.code', 'de')
            ->assertJsonPath('directions.1.status', 'new');
    }

    public function test_added_cards_come_in_the_next_session_even_above_the_session_size(): void
    {
        $cards = collect(['one', 'two', 'three'])->map(fn ($word) => $this->card($word, "{$word}-de", ['complexity' => 9]));
        $this->card('easy', 'leicht', ['complexity' => 1]);

        $this->add($cards->pluck('id')->all())
            ->assertOk()
            ->assertJsonPath('added', 3)
            ->assertJsonPath('message', 'Added 3 cards to your next English → German session.');

        $session = $this->startStudy();
        $this->assertEqualsCanonicalizing($cards->pluck('id')->all(), $session->cards()->pluck('card_id')->all());
        // Only this direction.
        $this->assertSame(0, LearnerCard::where('from_lang_id', $this->de->id)->count());
    }

    public function test_adding_a_learned_card_releases_it(): void
    {
        $dog = $this->card('dog', 'Hund');
        $session = $this->startStudy();
        app(ProgressService::class)->answer($session, $dog->id, 'Hund');
        $this->assertSame(1, LearnerCard::sole()->learned_session);

        $this->add([$dog->id])->assertOk()->assertJsonPath('added', 1);

        $progress = LearnerCard::sole();
        $this->assertSame(1, $progress->retry);
        $this->assertNull($progress->learned_session);
        $this->assertSame([$dog->id], $this->startStudy()->cards()->pluck('card_id')->all());
    }

    public function test_active_cards_are_skipped(): void
    {
        $dog = $this->card('dog', 'Hund');
        $cat = $this->card('cat', 'Katze');
        LearnerCard::create(['user_id' => $this->learner->id, 'card_id' => $dog->id, 'from_lang_id' => $this->en->id, 'retry' => 3]);

        $this->add([$dog->id, $cat->id])
            ->assertOk()
            ->assertJsonPath('added', 1)
            ->assertJsonPath('message', 'Added 1 card to your next English → German session. One card is already being learned, so it comes in every session anyway.');

        $this->assertSame(3, LearnerCard::where('card_id', $dog->id)->value('retry'));
    }

    public function test_a_card_added_in_parallel_counts_as_already_being_learned(): void
    {
        $dog = $this->card('dog', 'Hund');
        // Another tab adds the same card between this request's read and its write.
        $this->raceNextProgressInsert(retry: 1);

        $this->add([$dog->id])
            ->assertOk()
            ->assertJsonPath('added', 0)
            ->assertJsonPath('message', 'One card is already being learned, so it comes in every session anyway.');

        $this->assertSame(1, LearnerCard::sole()->retry);
    }

    public function test_an_open_session_is_not_changed(): void
    {
        $dog = $this->card('dog', 'Hund');
        $session = $this->startStudy();
        $cat = $this->card('cat', 'Katze');

        $this->add([$cat->id])
            ->assertOk()
            ->assertJsonPath('message', 'Added 1 card to your next English → German session. The open session stays as it is, so it comes in the session after it.');

        $this->assertSame([$dog->id], $session->cards()->pluck('card_id')->all());
    }

    public function test_cards_of_another_language_pair_are_rejected(): void
    {
        $fr = Language::factory()->create(['name' => 'French']);
        $other = Card::factory()->create(['lang1_id' => $fr->id, 'lang2_id' => $this->de->id]);

        $this->add([$other->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids' => 'These cards are not in English – German.']);
        $this->add([])->assertJsonValidationErrors(['ids' => 'Select at least one card first.']);
        $this->add([$other->id], $this->en, $this->en)->assertJsonValidationErrors('to_lang_id');

        $this->assertSame(0, LearnerCard::count());
    }

    public function test_at_most_one_page_of_cards_can_be_added_at_once(): void
    {
        $ids = Card::factory()->count(51)->create(['lang1_id' => $this->en->id, 'lang2_id' => $this->de->id])->modelKeys();

        $this->add($ids)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids' => 'Select at most 50 cards at a time.']);
        $this->assertSame(0, LearnerCard::count());

        $this->add(array_slice($ids, 0, 50))->assertOk()->assertJson(['added' => 50]);
    }

    public function test_any_card_can_be_reported(): void
    {
        Mail::fake();
        $dog = $this->card('dog', 'die Hund');

        $this->postJson("/api/vocabulary/{$dog->id}/report", ['to_lang_id' => $this->de->id, 'correction' => 'der Hund'])
            ->assertOk()
            ->assertJsonPath('message', 'Thank you. The report was sent to the admin.');

        Mail::assertSent(CardReported::class, function (CardReported $mail) use ($dog) {
            $text = $mail->render();

            return $mail->hasTo('admin@example.com')
                && $mail->hasReplyTo('anna@example.com')
                && $mail->hasSubject('Card reported: dog')
                && str_contains($text, 'anna reported a mistake in a card of the vocabulary. The suggested translation is in German.')
                && str_contains($text, url("/app/admin/cards/{$dog->id}"))
                && str_contains($text, "English: dog\nGerman: die Hund")
                && str_contains($text, 'Suggested translation: der Hund');
        });
    }

    public function test_report_needs_one_of_the_cards_languages_and_a_correction_or_comment(): void
    {
        Mail::fake();
        $dog = $this->card('dog', 'Hund');
        $fr = Language::factory()->create();

        $this->postJson("/api/vocabulary/{$dog->id}/report", ['to_lang_id' => $fr->id, 'comment' => 'x'])
            ->assertJsonValidationErrors(['to_lang_id' => 'Choose one of the card’s languages.']);
        $this->postJson("/api/vocabulary/{$dog->id}/report", ['to_lang_id' => $this->de->id])
            ->assertJsonValidationErrors(['correction' => 'Give the correct translation, a comment, or both.']);

        Mail::assertNothingSent();
    }

    public function test_reports_from_learn_mode_and_the_vocabulary_share_one_limit(): void
    {
        Mail::fake();
        $dog = $this->card('dog', 'Hund');
        $session = $this->startStudy();

        foreach (range(1, 3) as $_) {
            $this->postJson("/api/learn/sessions/{$session->id}/report", ['card_id' => $dog->id, 'comment' => 'x'])->assertOk();
            $this->postJson("/api/vocabulary/{$dog->id}/report", ['to_lang_id' => $this->de->id, 'comment' => 'x'])->assertOk();
        }

        $this->postJson("/api/vocabulary/{$dog->id}/report", ['to_lang_id' => $this->de->id, 'comment' => 'x'])->assertTooManyRequests();
        $this->postJson("/api/learn/sessions/{$session->id}/report", ['card_id' => $dog->id, 'comment' => 'x'])->assertTooManyRequests();
    }
}
