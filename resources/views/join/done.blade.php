@extends('join.layout')
@section('title', 'You’re in')
@section('heading', 'You’re in, '.$grownUp.'!')

@section('content')
    <p data-joined>{{ $child }}’s family app is ready. Get the {{ $app }} app and sign in with your username and password.</p>

    <div class="well">
        <span class="label">Your username</span>
        <span class="mono who" style="font-size: 20px;" data-joined-username>{{ $username }}</span>
    </div>

    @if($appStore || $playStore)
        <div class="btns">
            @if($appStore)<a class="btn" href="{{ $appStore }}">Get the app for iPhone</a>@endif
            @if($playStore)<a class="btn {{ $appStore ? 'light' : '' }}" href="{{ $playStore }}">Get the app for Android</a>@endif
        </div>
    @endif

    <div class="notes">
        <p>Keep your username somewhere safe. Forgot your password later? Ask the front desk.</p>
    </div>
@endsection
