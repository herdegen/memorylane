@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">@include('mail.partials.logo')
{!! $slot !!}</a>
</td>
</tr>
