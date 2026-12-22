@props(['label', 'wrap' => false])
{{--
  Label .......... value, with a dotted leader. Values stay on one line; pass
  :wrap="true" for long values (addresses), which then wrap in a 60% column.
--}}
<tr>
  <td class="ec-row-label" valign="bottom" style="padding: 8px 12px 8px 0; font-family: Georgia, 'Times New Roman', serif; font-size: 18px; color: #1C2A20; white-space: nowrap;">{{ $label }}</td>
  <td class="ec-leader" valign="bottom" @if (! $wrap) width="100%" @endif style="padding: 8px 0 14px; min-width: 24px;"><div style="border-bottom: 2px dotted #8FB07A; height: 1px; line-height: 1px; font-size: 1px;">&nbsp;</div></td>
  <td class="ec-row-val" valign="bottom" align="right" @if ($wrap) width="60%" @endif style="padding: 8px 0 8px 8px; font-family: Georgia, 'Times New Roman', serif; font-size: 18px; font-weight: bold; color: #1C2A20; @if (! $wrap) white-space: nowrap; @endif">{{ $slot }}</td>
</tr>
