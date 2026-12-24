<x-mail.layout label="Smart bin alert" preheader="{{ $headline }}" :recipient="$email">
  <x-mail.heading>{{ $headline }}</x-mail.heading>
  <x-mail.text spacing="0 0 26px">Hello {{ $firstName }}, {{ $intro }}</x-mail.text>

  <x-mail.receipt title="{{ $receiptTitle }}">
    @foreach ($rows as $rowLabel => $rowValue)
      <x-mail.receipt-row :label="$rowLabel">{{ $rowValue }}</x-mail.receipt-row>
    @endforeach
  </x-mail.receipt>

  <x-mail.button :url="$detailsUrl">{{ $actionText }}</x-mail.button>
  <x-mail.signoff line="You can choose which bin alerts you get on the alerts page." />
</x-mail.layout>
