{!! config('app.name') !!} · Smart bin alert

{!! $headline !!}

Hello {!! $firstName !!}, {!! $intro !!}

{!! $receiptTitle !!}
@foreach ($rows as $rowLabel => $rowValue)
{!! $rowLabel !!}: {!! $rowValue !!}
@endforeach

{!! $actionText !!}:
{!! $detailsUrl !!}

You can choose which bin alerts you get on the alerts page.
The {!! config('app.name') !!} team
