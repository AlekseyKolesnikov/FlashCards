@if ($fromVocabulary)
{!! $reporter->username !!} reported a mistake in a card of the vocabulary. The suggested translation is in {!! $toLang->name !!}.
@else
{!! $reporter->username !!} reported a mistake in a card while learning {!! $fromLang->name !!} → {!! $toLang->name !!}.
@endif

Card: {!! $cardUrl !!}

{!! $fromLang->name !!}: {!! $card->sideField('word', $fromLang->id) !!}
{!! $toLang->name !!}: {!! $card->sideField('word', $toLang->id) !!}
@if ($correction !== null)

Suggested translation: {!! $correction !!}
@endif
@if ($comment !== null)

Comment:
{!! $comment !!}
@endif
