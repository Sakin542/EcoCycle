<x-mail.layout label="Pickup update" preheader="{{ $agentName }} will collect pickup {{ $reference }} on {{ $scheduledFor }}." :recipient="$email">
  <x-mail.heading>Your collector is assigned.</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Good news, {{ $firstName }}: a collection agent has been assigned to your pickup.</x-mail.text>

  <x-mail.receipt title="Pickup · {{ $reference }}">
    <x-mail.receipt-row label="Collection agent">{{ $agentName }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Scheduled for">{{ $scheduledFor }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Reference">{{ $reference }}</x-mail.receipt-row>
  </x-mail.receipt>

  <x-mail.text spacing="0 0 4px">Please keep your sorted waste ready and accessible.</x-mail.text>
  <x-mail.button :url="$detailsUrl">View pickup details</x-mail.button>
  <x-mail.signoff />
</x-mail.layout>
