<?php

namespace App\Services;

use App\Enums\Role;
use App\Mail\CardReported;
use App\Models\Card;
use App\Models\Language;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails a learner's report of a wrong card to the first admin (SPECIFICATION.md §6.3, §6.7).
 */
class CardReporter
{
    /** The report form: a correction, a comment, or both. */
    public const RULES = [
        'correction' => ['nullable', 'string', 'max:255', 'required_without:comment'],
        'comment' => ['nullable', 'string', 'max:2000', 'required_without:correction'],
    ];

    public const MESSAGES = [
        'correction.required_without' => 'Give the correct translation, a comment, or both.',
        'comment.required_without' => 'Give the correct translation, a comment, or both.',
    ];

    /**
     * Sends the report to the admin with the lowest ID that has an email address. The correction
     * is in the "to" language. False when there is no such admin or the email cannot be sent.
     */
    public function send(
        User $reporter,
        Card $card,
        Language $from,
        Language $to,
        ?string $correction,
        ?string $comment,
        bool $fromVocabulary = false,
    ): bool {
        $admin = User::where('role', Role::Admin)->whereNotNull('email')->orderBy('id')->first();

        if (! $admin) {
            return false;
        }

        $mail = new CardReported(
            $reporter,
            $card,
            $from,
            $to,
            $correction,
            $comment,
            url("/app/admin/cards/{$card->id}"),
            $fromVocabulary,
        );

        // Sent during the request, because shared hosts have no queue worker (§9.1).
        try {
            Mail::to($admin)->send($mail);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
