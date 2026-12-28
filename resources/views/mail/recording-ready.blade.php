<x-mail::message>
# {{ __('A recording is ready to publish') }}

{{ __('This recording for :congregation has finished processing. It is not on the website yet.', ['congregation' => $congregation]) }}

**{{ $recording->title }}**<br>
{{ $recording->serviceTitle() }}
@if (filled($recording->speaker))
<br>{{ __('Speaker: :name', ['name' => $recording->speaker]) }}
@endif
@if (filled($recording->torah_portion))
<br>{{ __('Torah portion: :name', ['name' => $recording->torah_portion]) }}
@endif

<x-mail::button :url="$publishUrl">
{{ __('Review and publish') }}
</x-mail::button>

@if ($previewUrl)
[{{ __('Watch the preview') }}]({{ $previewUrl }})

{{ __('Anyone with the preview link can watch it, without signing in.') }}
@endif
</x-mail::message>
