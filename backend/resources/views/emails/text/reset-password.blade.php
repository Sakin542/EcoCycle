{!! config('app.name') !!} · Security notice

Let's get you back in.

Dear {!! $name !!},

We received a request to reset the password for your EcoCycle account. Choose a new one with the link below. For your security, every device signed in to your account will be signed out.

Choose a new password (valid for {{ $minutes }} minutes, works once):
{!! $url !!}

With thanks,
The {!! config('app.name') !!} team

P.S. Didn't ask for this? No action is needed: your password stays the same.
