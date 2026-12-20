@extends('flarum.forum::layouts.basic')

@section('title', $translator->trans('lcoy-retention-mail.mail.unsubscribe.title'))

@section('content')
    <h2>{{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.done_title') }}</h2>

    <p>{!! $formatter->convert($translator->trans('lcoy-retention-mail.mail.unsubscribe.done_message', [
        'campaign' => $campaign,
        'settingsLink' => $settingsLink,
    ])) !!}</p>

    <a class="button Button" href="{{ $settingsLink }}">
        {{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.manage_settings') }}
    </a>
    <br/><br/>
    <a href="{{ $url->to('forum')->base() }}">
        {{ $translator->trans('lcoy-retention-mail.mail.unsubscribe.return_to_forum', ['forumTitle' => $settings->get('forum_title')]) }}
    </a>
@endsection
