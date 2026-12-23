{!! config('app.name') !!} · Waste report update

{!! $headline !!}

Hello {!! $firstName !!}, {!! $intro !!}

Report:     {!! $title !!}
Status:     {!! $statusLabel !!}
Reference:  {!! $reference !!}
@if ($reason)
Note from the team: {!! $reason !!}
@endif

View your report:
{!! $detailsUrl !!}

Thank you for looking after your neighbourhood,
The {!! config('app.name') !!} team
