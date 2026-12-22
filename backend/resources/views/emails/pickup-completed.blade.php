<x-mail.layout label="Collection receipt" preheader="{{ $weight }} kg collected, {{ $points }} points earned. Thank you!" :recipient="$email">
  <x-mail.heading>Collected. Thank&nbsp;you, {{ $firstName }}.</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Your pickup is complete. Here is the receipt for what you kept out of landfill today.</x-mail.text>

  <x-mail.receipt title="Receipt · {{ $reference }}" total-label="Kept out of landfill" total="{{ $weight }} kg">
    <x-mail.receipt-row label="Waste collected">{{ $weight }} kg</x-mail.receipt-row>
    <x-mail.receipt-row label="Reward points">+{{ $points }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Reference">{{ $reference }}</x-mail.receipt-row>
  </x-mail.receipt>

  <x-mail.button :url="$rewardsUrl">See my rewards</x-mail.button>
  <x-mail.signoff line="Every pickup counts. With thanks," />
</x-mail.layout>
