@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;"><span style="display:inline-block; width:30px; height:30px; line-height:30px; border-radius:8px; background:#fde68a; color:#b45309; font-size:17px; vertical-align:3px; margin-right:6px;">✦</span>{!! $slot !!}</a>
</td>
</tr>
