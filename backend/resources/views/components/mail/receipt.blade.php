@props(['title', 'totalLabel' => null, 'total' => null])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 32px;">
<tr>
  <td class="ec-receipt" bgcolor="#FFFFFF" style="background-color: #FFFFFF; border: 1px solid #D7E0C6; border-radius: 4px; padding: 24px 28px;">
    <div style="margin: 0 0 10px; font-family: Helvetica, Arial, sans-serif; font-size: 11px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; color: #1F4A2E;">{{ $title }}</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
      {{ $slot }}
    </table>
    @if ($total !== null)
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top: 14px; border-top: 2px solid #1F4A2E;">
    <tr>
      <td style="padding-top: 14px; font-family: Georgia, 'Times New Roman', serif; font-style: italic; font-size: 16px; color: #3B4A40;">{{ $totalLabel }}</td>
      <td align="right" style="padding-top: 10px; font-family: Georgia, 'Times New Roman', serif; font-size: 34px; color: #1F4A2E; white-space: nowrap;">{{ $total }}</td>
    </tr>
    </table>
    @endif
  </td>
</tr>
</table>
