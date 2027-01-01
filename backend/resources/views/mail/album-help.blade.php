@php
    $serif = "Georgia, 'Times New Roman', serif";
    $sans = "-apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $albumName }}</title>
</head>
<body style="margin:0; padding:0; background:#f6f1e9; -webkit-text-size-adjust:100%;">
<div style="display:none; max-height:0; overflow:hidden; mso-hide:all;">{{ __('Quelques minutes suffisent : un nom, une date, un souvenir.') }}</div>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f6f1e9;">
<tr><td align="center" style="padding:28px 12px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px; font-family:{{ $sans }}; color:#44403c;">

    <tr><td align="center" style="padding:0 0 18px;">
        <div style="font-family:{{ $serif }}; font-size:26px; color:#1c1917;">@include('mail.partials.logo') MemoryLane</div>
    </td></tr>

    <tr><td style="background:#ffffff; border-radius:18px; padding:30px 28px; border:1px solid #ede7dc;">
        <p style="font-family:{{ $serif }}; font-size:24px; line-height:1.3; color:#1c1917; margin:0 0 14px;">{{ __('Bonjour :name,', ['name' => $firstName]) }}</p>
        <p style="font-size:17px; line-height:1.6; margin:0 0 18px;">{{ __(':name a besoin de toi pour compléter l’album « :album ».', ['name' => $requesterName, 'album' => $albumName]) }}</p>

        @if ($personalMessage)
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;">
                <tr><td style="border-left:3px solid #b45309; background:#faf7f2; padding:14px 18px;">
                    <div style="font-family:{{ $serif }}; font-size:17px; line-height:1.6; font-style:italic;">{!! nl2br(e($personalMessage)) !!}</div>
                    <div style="font-size:14px; color:#78716c; margin-top:6px;">— {{ $requesterName }}</div>
                </td></tr>
            </table>
        @endif

        @if ($thumbs)
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 20px;"><tr>
            @foreach ($thumbs as $i => $image)
                <td width="25%" style="padding:0 6px 0 0;"><img src="{{ $message->embedData($image, "photo-{$i}.jpg", 'image/jpeg') }}" width="128" height="128" alt="" style="display:block; width:100%; max-width:128px; height:auto; aspect-ratio:1/1; object-fit:cover; border-radius:6px;"></td>
            @endforeach
            </tr></table>
        @endif

        <p style="font-size:16px; line-height:1.6; margin:0 0 8px; color:#1c1917; font-weight:bold;">{{ __('Ce que tu peux faire, photo par photo :') }}</p>
        <ul style="font-size:16px; line-height:1.7; margin:0 0 24px; padding:0 0 0 20px;">
            @if ($faceCount > 0)<li>{{ trans_choice('mettre un nom sur :count visage que nous n’avons pas reconnu|mettre un nom sur :count visages que nous n’avons pas reconnus', $faceCount) }}</li>@endif
            <li>{{ __('dire quand la photo a été prise, même à peu près') }}</li>
            <li>{{ __('raconter un souvenir, en l’écrivant ou à voix haute') }}</li>
        </ul>

        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">
            <a href="{{ $url }}" target="_blank" style="display:inline-block; background:#b45309; color:#ffffff; text-decoration:none; font-size:18px; font-weight:bold; padding:15px 32px; border-radius:10px;">{{ __('Ouvrir les photos') }}</a>
        </td></tr></table>
        <p style="font-size:14px; line-height:1.6; color:#78716c; text-align:center; margin:16px 0 0;">
            {{ trans_choice('Il y a :count photo. Pas besoin de tout faire d’un coup : tout est enregistré au fur et à mesure.|Il y a :count photos. Pas besoin de tout faire d’un coup : tout est enregistré au fur et à mesure.', $photoCount) }}
        </p>
    </td></tr>

    <tr><td align="center" style="padding:16px; font-size:13px; line-height:1.6; color:#8a837c;">
        {{ __('Mot de passe oublié ? Sur la page de connexion, demande un lien par e-mail : tu arriveras directement sur les photos.') }}<br>
        {{ __('Message envoyé à la demande de :name. Tu peux lui répondre directement.', ['name' => $requesterName]) }}
    </td></tr>
</table>
</td></tr></table>
</body>
</html>
