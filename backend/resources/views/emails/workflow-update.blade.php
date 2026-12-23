<x-mail.layout label="{{ $label }}" preheader="{{ $headline }} {{ $reference }}" :recipient="$email">
  <x-mail.heading>{{ $headline }}</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Hello {{ $firstName }}, {{ $intro }}</x-mail.text>

  <x-mail.receipt title="{{ str_starts_with($label, 'Collection') ? 'Request' : 'Report' }} · {{ $reference }}">
    <x-mail.receipt-row label="Report">{{ $title }}</x-mail.receipt-row>
    @foreach ($rows as $rowLabel => $rowValue)
      <x-mail.receipt-row :label="$rowLabel">{{ $rowValue }}</x-mail.receipt-row>
    @endforeach
    @if ($reason)
      <x-mail.receipt-row label="Note from the team">{{ $reason }}</x-mail.receipt-row>
    @endif
  </x-mail.receipt>

  <x-mail.button :url="$detailsUrl">{{ $actionText }}</x-mail.button>
  <x-mail.signoff line="Thank you for looking after your neighbourhood," />
</x-mail.layout>
