@props(['label', 'preheader' => '', 'recipient' => null])
{{--
  EcoCycle email shell, "Editorial Paper" design. Table layout + inline styles
  so Gmail, Outlook and Apple Mail render it the same. No web fonts (Gmail
  ignores them): Georgia for headings and body, Helvetica/Arial for small UI text.
--}}
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ config('app.name') }}</title>
<style>
  a { color: #1F4A2E; }
  @media only screen and (max-width: 620px) {
    .ec-outer { padding: 16px 8px !important; }
    .ec-card { padding: 28px 22px 32px !important; }
    .ec-foot { padding: 18px 22px 0 !important; }
    .ec-h1 { font-size: 34px !important; }
    .ec-stack { display: block !important; width: 100% !important; text-align: left !important; padding: 0 0 8px !important; }
    .ec-brand { border-bottom: 0 !important; padding-bottom: 4px !important; }
    .ec-receipt { padding: 18px 16px !important; }
    .ec-row-label, .ec-row-val { font-size: 16px !important; }
    .ec-row-val { white-space: normal !important; width: auto !important; }
    .ec-leader { display: none !important; }
  }
</style>
</head>
<body style="margin: 0; padding: 0; background-color: #DCD8C8; -webkit-text-size-adjust: 100%;">
@if ($preheader !== '')
<div style="display: none; max-height: 0; max-width: 0; overflow: hidden; opacity: 0; mso-hide: all;">{{ $preheader }}&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#DCD8C8" style="background-color: #DCD8C8;">
<tr>
<td align="center" class="ec-outer" style="padding: 32px 16px;">
  <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width: 100%; max-width: 600px;">
  <tr>
  <td class="ec-card" bgcolor="#F4F2EA" style="background-color: #F4F2EA; border-radius: 6px; padding: 36px 48px 40px; font-family: Georgia, 'Times New Roman', serif; color: #1C2A20;">

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
    <tr>
      <td class="ec-stack ec-brand" style="padding-bottom: 14px; border-bottom: 2px solid #1F4A2E; font-family: Georgia, 'Times New Roman', serif; font-size: 26px; color: #1F4A2E;">
        <a href="{{ config('ecocycle.frontend_app_url') }}" style="color: #1F4A2E; text-decoration: none;">{{ config('app.name') }}</a>
      </td>
      <td class="ec-stack" align="right" style="padding-bottom: 14px; border-bottom: 2px solid #1F4A2E; font-family: Helvetica, Arial, sans-serif; font-size: 11px; font-weight: bold; letter-spacing: 2px; text-transform: uppercase; color: #1F4A2E;">
        {{ $label }}
      </td>
    </tr>
    <tr><td colspan="2" style="padding-top: 3px;"><div style="height: 1px; line-height: 1px; font-size: 1px; background-color: #1F4A2E;">&nbsp;</div></td></tr>
    </table>

    {{ $slot }}

  </td>
  </tr>
  <tr>
  <td class="ec-foot" style="padding: 20px 48px 0; font-family: Helvetica, Arial, sans-serif; font-size: 12px; line-height: 1.6; color: #3B4A40;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
    <tr>
      <td class="ec-stack" style="font-family: Helvetica, Arial, sans-serif; font-size: 12px; line-height: 1.6; color: #3B4A40;">
        &copy; {{ now()->year }} {{ config('app.name') }}@if ($recipient) &middot; Sent to {{ $recipient }}@endif
      </td>
      <td class="ec-stack" align="right" style="font-family: Helvetica, Arial, sans-serif; font-size: 12px; line-height: 1.6; color: #3B4A40;">
        <a href="{{ config('ecocycle.frontend_app_url') }}" style="color: #1F4A2E;">Open {{ config('app.name') }}</a>
      </td>
    </tr>
    </table>
  </td>
  </tr>
  </table>
</td>
</tr>
</table>
</body>
</html>
