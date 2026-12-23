<x-mail.layout label="Waste report update" preheader="{{ $headline }} {{ $reference }}" :recipient="$email">
  <x-mail.heading>{{ $headline }}</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Hello {{ $firstName }}, {{ $intro }}</x-mail.text>

  <x-mail.receipt title="Report · {{ $reference }}">
    <x-mail.receipt-row label="Report">{{ $title }}</x-mail.receipt-row>
    <x-mail.receipt-row label="Status">{{ $statusLabel }}</x-mail.receipt-row>
    @if ($reason)
      <x-mail.receipt-row label="Note from the team">{{ $reason }}</x-mail.receipt-row>
    @endif
  </x-mail.receipt>

  <x-mail.button :url="$detailsUrl">View your report</x-mail.button>
  <x-mail.signoff line="Thank you for looking after your neighbourhood," />
</x-mail.layout>
