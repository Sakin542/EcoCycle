{!! config('app.name') !!} · Pickup request

We've got your request, {!! $firstName !!}.

Your pickup request has been received. Here are the details we have on file.

Reference:      {!! $reference !!}
Scheduled for:  {!! $scheduledFor !!}
Address:        {!! $address !!}
@if (! empty($categories))
Waste types:    {!! implode(', ', $categories) !!}
@endif

We'll email you again when a collection agent is assigned.

Track your pickup:
{!! $trackUrl !!}

With thanks,
The {!! config('app.name') !!} team
