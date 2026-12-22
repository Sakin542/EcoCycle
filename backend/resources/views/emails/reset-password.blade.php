<x-mail.layout label="Security notice" preheader="Use this link to choose a new EcoCycle password. It expires in {{ $minutes }} minutes." :recipient="$email">
  <x-mail.heading>Let’s get you back&nbsp;in.</x-mail.heading>
  <x-mail.text spacing="0 0 16px">Dear {{ $name }},</x-mail.text>
  <x-mail.text spacing="0 0 18px">We received a request to reset the password for your EcoCycle account. Choose a new one with the button below. For your security, every device signed in to your account will be signed out.</x-mail.text>
  <x-mail.button :url="$url" note="valid for {{ $minutes }} minutes · works once">Choose a new password</x-mail.button>
  <x-mail.fallback-link :url="$url" />
  <x-mail.signoff />
  <x-mail.postscript>P.S. Didn’t ask for this? No action is needed: your password stays the same.</x-mail.postscript>
</x-mail.layout>
