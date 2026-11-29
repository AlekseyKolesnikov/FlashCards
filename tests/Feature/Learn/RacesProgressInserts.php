<?php

namespace Tests\Feature\Learn;

use App\Models\LearnerCard;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

trait RacesProgressInserts
{
    /**
     * Simulates a parallel request: just before the next progress record is inserted, another
     * request inserts the same record (with $retry) and commits it. The insert then fails on
     * the unique key, and the record is there when the code reads again.
     */
    private function raceNextProgressInsert(int $retry): void
    {
        $row = null;
        $restored = false;

        LearnerCard::creating(function (LearnerCard $card) use (&$row, $retry) {
            if ($row !== null) {
                return;
            }
            $row = [...$card->only(['user_id', 'card_id', 'from_lang_id']), 'retry' => $retry, 'created_at' => now(), 'updated_at' => now()];
            DB::table('learner_cards')->insert($row);
        });

        // The insert above ran inside the failing transaction, so its rollback undoes it.
        // A real parallel request would have committed, so put the record back.
        Event::listen(function (TransactionRolledBack $event) use (&$row, &$restored) {
            if ($row !== null && ! $restored) {
                $restored = true;
                DB::table('learner_cards')->insert($row);
            }
        });
    }
}
