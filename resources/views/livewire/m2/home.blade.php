@php
    use App\Support\Money;
@endphp

{{-- Home, style A "Quiet list" (approved from the design options): name bar, two buttons, total owed, one list. --}}
<div class="m2a">
    @php
        $me = auth()->user();
        $photo = \App\Support\M2Shell::mediaUrl($me?->getFirstMediaUrl('avatar'));
        $heroTitle = __('Hi, :name', ['name' => $me->name]);
        $heroSub = $scoped ? $property->name : __('All properties');
        $chev = '<svg class="m2a-chev" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.7" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7"/></svg>';
    @endphp

    {{-- The welcome card: green fading into white, with the owner's name, so Home is unmistakably the main screen. --}}
    <header class="m2a-top m2-wrap">
        <div class="m2a-welcome" id="m2-welcome">
            <span class="m2a-home-tag"><svg class="m2a-i" viewBox="0 0 24 24" aria-hidden="true"><path d="m2.25 12 8.954-8.955a1.126 1.126 0 0 1 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75"/></svg>{{ __('Home') }}</span>
            <div class="m2a-welcome-row">
                <a href="{{ route('m2.settings') }}" wire:navigate class="m2a-avatar" aria-label="{{ __('Settings') }}" id="m2-open-settings">
                    @if ($photo)<img src="{{ $photo }}" alt="">@else{{ mb_strtoupper(mb_substr($me->name ?? '?', 0, 1)) }}@endif
                </a>
                <div class="m2a-name">
                    <b>{{ $heroTitle }}</b>
                    <small class="m2a-sub">{{ $heroSub }} · {{ now()->translatedFormat('l, j F') }}</small>
                </div>
            </div>
        </div>
    </header>

    <main class="m2-wrap m2a-main">
        <div class="m2a-bar">
            @if ($view === 'rooms')
                <button type="button" wire:click="setView('properties')" id="m2-view-properties"><svg class="m2a-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M2.25 21h19.5M4.5 3v18M13.5 3v18M19.5 7.5V21M7.5 7.5h3m-3 4h3m-3 4h3"/></svg>{{ __('Properties') }}</button>
            @else
                <button type="button" wire:click="setView('rooms')" id="m2-view-rooms"><svg class="m2a-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M8.25 21V4.5A1.5 1.5 0 0 1 9.75 3h6a1.5 1.5 0 0 1 1.5 1.5V21M4.5 21h15"/></svg>{{ __('Rooms') }}</button>
            @endif
            <a href="{{ route('m2.dashboard') }}" wire:navigate id="m2-open-dashboard"><svg class="m2a-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20V10m6 10V4m6 16v-7"/></svg>{{ __('Dashboard') }}</a>
        </div>

        @if ($view === 'rooms' && $summary['total'] > 0)
            <div class="m2a-sum" id="m2a-sum">
                <div>
                    <small>{{ __('Total owed') }}</small>
                    <b class="m2-num">{{ Money::format($summary['total'], 'USD') }}</b>
                </div>
            </div>
        @endif

        {{-- Reminder: rooms with a tenant and no invoice yet this month. Tap to see them; each opens its Create invoice. --}}
        @if ($view === 'rooms' && $unbilled->isNotEmpty())
            @php $month = now()->translatedFormat('F'); @endphp
            <details class="m2a-alert" id="m2-unbilled" wire:key="m2-unbilled-{{ $unbilled->count() }}">
                <summary>
                    <svg class="m2a-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0"/></svg>
                    <span class="m2a-t">
                        <b>{{ $unbilled->count() === 1
                            ? __('1 room still needs a :month invoice', ['month' => $month])
                            : __(':count rooms still need a :month invoice', ['count' => $unbilled->count(), 'month' => $month]) }}</b>
                        <span>{{ __('Tap to see them and add the invoice') }}</span>
                    </span>
                    {!! $chev !!}
                </summary>
                <div class="m2a-list">
                    @foreach ($unbilled as $rental)
                        <a href="{{ route('m2.invoice.create', $rental->unit_id) }}" wire:navigate wire:key="m2-unbilled-{{ $rental->id }}" class="m2a-row" id="m2-unbilled-{{ $rental->unit_id }}">
                            <span class="m2a-t">
                                <b>{{ $rental->unit->room_number }}</b>
                                <span class="m2-trunc">{{ $rental->occupant_name ?: '—' }}@if ($showPropertyName) · {{ $propertyNames[$rental->property_id] ?? '' }}@endif</span>
                            </span>
                            <span class="m2a-chip is-warn">{{ __('Add invoice') }}</span>
                        </a>
                    @endforeach
                </div>
            </details>
        @endif

        @if ($view === 'properties')
            @if ($properties->isEmpty())
                <div class="m2a-empty">{{ __('No properties yet.') }}</div>
            @else
                <div class="m2a-list" id="m2-properties">
                    @foreach ($properties as $item)
                        @php $isOpen = $item->id === $propertyId; @endphp
                        <button type="button" wire:key="m2-prop-{{ $item->id }}" wire:click="selectProperty({{ $item->id }})" class="m2a-row" id="m2-property-{{ $item->id }}">
                            <span class="m2a-dot {{ $isOpen ? 'is-ok' : 'is-idle' }}"></span>
                            <span class="m2a-t">
                                <b class="m2-trunc" style="display:block">{{ $item->name }}</b>
                                <span>{{ __(':rooms rooms · :occupied occupied', ['rooms' => $item->units_count, 'occupied' => $item->occupied_count]) }}</span>
                            </span>
                            {!! $chev !!}
                        </button>
                    @endforeach
                </div>
            @endif
        @else
            @if ($scoped)
                <div class="m2a-scope" id="m2-scope">
                    <span class="m2a-chip is-ok">{{ $property->name }}</span>
                    <button type="button" wire:click="showAllRooms" id="m2-show-all">{{ __('Show all rooms') }}</button>
                </div>
            @endif

            @if ($rooms->isEmpty())
                <div class="m2a-empty">{{ __('No rooms found.') }}</div>
            @else
                <div class="m2a-list" id="m2-rooms">
                    @foreach ($rooms as $room)
                        @php
                            $owed = $due->get($room->id);
                            $tenant = $room->activeRental?->occupant_name;
                            $roomCurrency = Money::forPropertyId($room->property_id);
                            $state = $owed ? 'is-soon' : ($room->activeRental?->bills_count ? 'is-ok' : 'is-idle');
                        @endphp
                        <a href="{{ route('m2.room', $room) }}" wire:navigate wire:key="m2-room-{{ $room->id }}" class="m2a-row" id="m2-room-{{ $room->id }}">
                            <span class="m2a-dot {{ $state }}"></span>
                            <span class="m2a-t">
                                <b>{{ $room->room_number }}</b>
                                <span class="m2-trunc">{{ $tenant ?: __('Vacant') }}@if ($showPropertyName) · {{ $propertyNames[$room->property_id] ?? '' }}@endif</span>
                            </span>
                            <span class="m2a-r">
                                @if ($owed)
                                    <b class="m2-num">{{ Money::format($owed['balance'], $roomCurrency) }}</b>
                                    <span>{{ __('Billed :date', ['date' => $owed['oldest']?->translatedFormat('d M')]) }}</span>
                                @elseif ($room->activeRental?->bills_count)
                                    <span class="m2a-chip is-ok">{{ __('Paid up') }}</span>
                                @elseif ($room->activeRental)
                                    {{-- A tenant but no invoice yet: nothing is owed, but nothing was paid either. --}}
                                    <span class="m2a-chip is-idle">{{ __('No bill yet') }}</span>
                                @else
                                    <span class="m2a-chip is-idle">{{ __('Vacant') }}</span>
                                @endif
                            </span>
                            {!! $chev !!}
                        </a>
                    @endforeach
                </div>
            @endif

            @if ($canAddRoom)
                {{-- Opened on a property, the room goes there; otherwise the form asks which one. --}}
                <a href="{{ route('m2.add-room', $scoped ? ['property' => $propertyId] : []) }}" wire:navigate class="m2-btn is-ghost" style="margin-top:12px" id="m2-add-room">{{ __('Add room') }}</a>
            @endif
        @endif
    </main>
</div>
