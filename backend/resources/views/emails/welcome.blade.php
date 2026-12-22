<x-mail.layout label="Welcome" preheader="Your email is verified. Here is how to get started with EcoCycle." :recipient="$email">
  <x-mail.heading>Your account is ready, {{ $firstName }}.</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Thank you for confirming your email. Your EcoCycle account is now fully active.</x-mail.text>

  <x-mail.receipt title="Getting started">
    <x-mail.receipt-row label="1 · Schedule">waste pickups</x-mail.receipt-row>
    <x-mail.receipt-row label="2 · Track">your recycling</x-mail.receipt-row>
    <x-mail.receipt-row label="3 · Earn">rewards per kg</x-mail.receipt-row>
  </x-mail.receipt>

  <x-mail.button :url="$dashboardUrl">Open your dashboard</x-mail.button>
  <x-mail.signoff line="Thank you for helping keep your community clean," />
</x-mail.layout>
