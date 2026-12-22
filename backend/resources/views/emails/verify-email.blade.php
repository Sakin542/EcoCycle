<x-mail.layout label="Account notice" preheader="Confirm your email to finish setting up your EcoCycle account." :recipient="$email">
  <x-mail.heading>One click to confirm it’s&nbsp;you.</x-mail.heading>
  <x-mail.text spacing="0 0 16px">Dear {{ $name }},</x-mail.text>
  <x-mail.text spacing="0 0 18px">Welcome to EcoCycle. Before your first pickup, please confirm this is your email address, so we can keep your account secure and keep you posted.</x-mail.text>
  <x-mail.button :url="$url" note="valid for {{ $minutes }} minutes">Confirm my email</x-mail.button>
  <x-mail.fallback-link :url="$url" />
  <x-mail.signoff />
  <x-mail.postscript>P.S. Didn’t sign up? You can ignore this note; no account will be activated.</x-mail.postscript>
</x-mail.layout>
