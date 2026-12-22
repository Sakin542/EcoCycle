{!! config('app.name') !!} · Collection receipt

Collected. Thank you, {!! $firstName !!}.

Your pickup is complete. Here is the receipt for what you kept out of landfill today.

Receipt {!! $reference !!}
Waste collected:  {{ $weight }} kg
Reward points:    +{{ $points }}
Reference:        {!! $reference !!}

See my rewards:
{!! $rewardsUrl !!}

Every pickup counts. With thanks,
The {!! config('app.name') !!} team
