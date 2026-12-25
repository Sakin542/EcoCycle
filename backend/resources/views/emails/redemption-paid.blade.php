<x-mail.layout label="Payout receipt" preheader="{{ $amount }} BDT paid. Thank you for recycling!" :recipient="$email">
  <x-mail.heading>Paid. Thank&nbsp;you, {{ $firstName }}.</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Your waste bank payout was paid. Here is the receipt.</x-mail.text>

  <x-mail.receipt title="Receipt · {{ $code }}" total-label="Paid" total="{{ $amount }} BDT">
    <x-mail.receipt-row label="Method">{{ $method }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Paid on">{{ $paidAt }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Reference">{{ $code }}</x-mail.receipt-row>
  </x-mail.receipt>

  <x-mail.button :url="$bankUrl">Open my waste bank</x-mail.button>
  <x-mail.signoff line="If you did not ask for this payout, contact EcoCycle at once. With thanks," />
</x-mail.layout>
