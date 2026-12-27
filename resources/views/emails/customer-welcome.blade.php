@extends('emails.layout')

@section('title', 'Welcome to NEXF Lifestyle')
@section('preheader', 'Your account is ready. Start shopping.')
@section('heading', 'Welcome to NEXF Lifestyle')

@section('content')
    <p style="margin:0 0 16px;">Hello {{ $name }},</p>
    <p style="margin:0 0 16px;">Your account is ready. You can now track your orders, save products to your wishlist and check out faster.</p>
    @if ($claimedOrders > 0)
        <p style="margin:0 0 16px;">We also added {{ $claimedOrders }} earlier {{ $claimedOrders === 1 ? 'order' : 'orders' }} placed with your phone number to your account.</p>
    @endif
    @php $base = rtrim((string) config('app.frontend_url'), '/'); @endphp
    @include('emails.partials.button', ['url' => $base, 'label' => 'Start shopping'])
    <p style="margin:0;font-size:13px;line-height:20px;color:#71717a;">You can see your orders any time in <a href="{{ $base }}/account/orders">your account</a>.</p>
@endsection
