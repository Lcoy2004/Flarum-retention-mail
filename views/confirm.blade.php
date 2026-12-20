@extends('flarum.forum::layouts.basic')

@section('title', $translator->trans('lcoy-retention-mail.mail.unsubscribe.title'))

@section('content')
    <h2>{{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.title') }}</h2>

    <p>{!! $formatter->convert($translator->trans('lcoy-retention-mail.mail.unsubscribe.confirm_message', [
        'campaign' => $campaign,
        'forumTitle' => $forumTitle,
    ])) !!}</p>
    <p>{{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.immediate_helptext') }}</p>

    <form action="{{ $url->to('forum')->route('lcoy-retention-mail.unsubscribe.confirm') }}" method="post">
        @foreach ($token as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="csrfToken" value="{{ $csrfToken }}">
        <button type="submit" class="button Button Button--primary">
            {{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.confirm_button') }}
        </button>
    </form>
    <br/>
    <a href="{{ $url->to('forum')->base() }}">
        {{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.return_to_forum', ['forumTitle' => $settings->get('forum_title')]) }}
    </a>
@endsection
