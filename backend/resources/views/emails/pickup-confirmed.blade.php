<x-mail.layout label="Pickup request" preheader="Pickup {{ $reference }} is booked for {{ $scheduledFor }}." :recipient="$email">
  <x-mail.heading>We’ve got your request, {{ $firstName }}.</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Your pickup request has been received. Here are the details we have on file.</x-mail.text>

  <x-mail.receipt title="Request · {{ $reference }}">
    <x-mail.receipt-row label="Reference">{{ $reference }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Scheduled for">{{ $scheduledFor }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Address" :wrap="true">{{ $address }}</x-mail.receipt-row>
    @if (! empty($categories))
    <x-mail.receipt-row label="Waste types" :wrap="true">{{ implode(', ', $categories) }}</x-mail.receipt-row>
    @endif
  </x-mail.receipt>

  <x-mail.text spacing="0 0 4px">We’ll email you again when a collection agent is assigned.</x-mail.text>
  <x-mail.button :url="$trackUrl">Track your pickup</x-mail.button>
  <x-mail.signoff />
</x-mail.layout>
