@props(['url', 'note' => null])
{{-- Pill button built from a table cell, so it stays a solid button in Outlook. --}}
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 14px 0 36px;">
<tr>
  <td class="ec-stack" style="padding-right: 18px;">
    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
    <tr>
      <td bgcolor="#1F4A2E" style="background-color: #1F4A2E; border-radius: 999px;">
        <a href="{{ $url }}" target="_blank" style="display: inline-block; padding: 15px 30px; font-family: Helvetica, Arial, sans-serif; font-size: 15px; font-weight: bold; letter-spacing: .3px; color: #F4F2EA; text-decoration: none; border-radius: 999px;">{{ $slot }}&nbsp;&nbsp;&rarr;</a>
      </td>
    </tr>
    </table>
  </td>
  @if ($note)
  <td class="ec-stack" style="font-family: Georgia, 'Times New Roman', serif; font-style: italic; font-size: 15px; color: #3B4A40;">{{ $note }}</td>
  @endif
</tr>
</table>
