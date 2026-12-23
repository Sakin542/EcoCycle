{!! config('app.name') !!} · {!! $label !!}

{!! $headline !!}

Hello {!! $firstName !!}, {!! $intro !!}

Report:     {!! $title !!}
Reference:  {!! $reference !!}
@foreach ($rows as $rowLabel => $rowValue)
{!! $rowLabel !!}: {!! $rowValue !!}
@endforeach
@if ($reason)
Note from the team: {!! $reason !!}
@endif

{!! $actionText !!}:
{!! $detailsUrl !!}

Thank you for looking after your neighbourhood,
The {!! config('app.name') !!} team
