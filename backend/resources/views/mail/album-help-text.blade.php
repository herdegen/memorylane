{{ __('Bonjour :name,', ['name' => $firstName]) }}

{!! __(':name a besoin de toi pour compléter l’album « :album ».', ['name' => $requesterName, 'album' => $albumName]) !!}
@if ($personalMessage)

« {!! $personalMessage !!} »
— {!! $requesterName !!}
@endif

{{ __('Ce que tu peux faire, photo par photo :') }}
@if ($faceCount > 0)
- {!! trans_choice('mettre un nom sur :count visage que nous n’avons pas reconnu|mettre un nom sur :count visages que nous n’avons pas reconnus', $faceCount) !!}
@endif
- {!! __('dire quand la photo a été prise, même à peu près') !!}
- {!! __('raconter un souvenir, en l’écrivant ou à voix haute') !!}

{{ __('Ouvrir les photos') }} : {!! $url !!}
