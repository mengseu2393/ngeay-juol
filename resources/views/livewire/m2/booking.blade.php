<div class="m2a" id="m2-booking">
    <x-m2.header :title="__('Holding deposit')" :subtitle="__('Room').' '.$unit->room_number" :back="route('m2.room', $unit)" />

    <main class="m2-wrap m2a-main m2a-stack">
        @if ($result)
            {{-- ── Empty room booked: the tenant is in ── --}}
            <div class="m2a-card" id="m2-booking-done" style="text-align:center" data-m2-feedback="big" data-m2-feedback-message="{{ __('Tenancy created') }}">
                <x-m2.icon name="check" style="margin:0 auto;width:48px;height:48px" />
                <b>{{ __('Tenancy created') }}</b>
                <p class="m2-muted" style="margin:0">{{ $result['occupant_name'] }}</p>
                @if ($result['username'])<p style="margin:0">{{ __('Login username') }}: <b id="m2-booking-username">{{ $result['username'] }}</b></p>@endif
                @if ($result['password'])
                    <p style="margin:0">{{ __('Login password') }}: <b id="m2-booking-password">{{ $result['password'] }}</b></p>
                    <p class="m2-muted m2-sm" style="margin:0">{{ __('Save this password now — it is shown only once.') }}</p>
                @endif
            </div>
            <a href="{{ route('m2.tenant', $result['rental_id']) }}" wire:navigate class="m2-btn is-ghost" id="m2-booking-view-tenant">{{ __('View tenant') }}</a>
        @endif

        @if (! $booking)
            {{-- ── New booking ── --}}
            @if ($rental)
                <p class="m2-muted m2-sm" style="margin:0 4px">{{ __('Money the tenant pays to keep this room. It is given back when they move out if nothing is wrong.') }}</p>
            @else
                <p class="m2-muted m2-sm" style="margin:0 4px">{{ __('Money the tenant pays to keep this room. Saving it also moves the tenant in.') }}</p>
            @endif
            <form wire:submit="save" class="m2a-stack" novalidate id="m2-booking-form">
                <div class="m2a-card">
                    @if ($rental)
                        <div class="m2a-kv" id="m2-booking-tenant"><span>{{ __('Tenant') }}</span><b>{{ $rental->occupant_name }}</b></div>
                    @else
                        <div>
                            <label for="m2-booking-name" class="m2-label">{{ __('Tenant name') }}</label>
                            <input type="text" id="m2-booking-name" wire:model="guestName" class="m2-input" autocomplete="off">
                            @error('guestName')<p class="m2-err">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="m2-booking-phone" class="m2-label">{{ __('Phone') }} ({{ __('optional') }})</label>
                            <input type="tel" id="m2-booking-phone" wire:model="guestPhone" class="m2-input" autocomplete="off">
                            @error('guestPhone')<p class="m2-err">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <div>
                        <label for="m2-booking-amount" class="m2-label">{{ __('Holding deposit') }} ({{ $currencySymbol }})</label>
                        <input type="number" inputmode="decimal" step="any" min="0" id="m2-booking-amount" wire:model="amount" class="m2-input">
                        @error('amount')<p class="m2-err">{{ $message }}</p>@enderror
                    </div>
                    <div class="m2a-two">
                        <div>
                            <label for="m2-booking-paid" class="m2-label">{{ __('Paid on') }}</label>
                            <input type="date" id="m2-booking-paid" wire:model="paidAt" class="m2-input">
                            @error('paidAt')<p class="m2-err">{{ $message }}</p>@enderror
                        </div>
                        @unless ($rental)
                            <div>
                                <label for="m2-booking-start" class="m2-label">{{ __('Move-in date') }}</label>
                                <input type="date" id="m2-booking-start" wire:model="startDate" class="m2-input">
                                @error('startDate')<p class="m2-err">{{ $message }}</p>@enderror
                            </div>
                        @endunless
                    </div>
                    @unless ($rental)
                        <div class="m2a-kv" id="m2-booking-rent"><span>{{ __('Monthly rent') }}</span><b class="m2-num">{{ $rent }}</b></div>
                    @endunless
                    <div>
                        <label for="m2-booking-note" class="m2-label">{{ __('Note') }} ({{ __('optional') }})</label>
                        <textarea id="m2-booking-note" wire:model="note" rows="2" class="m2-input m2a-area" autocomplete="off"></textarea>
                        @error('note')<p class="m2-err">{{ $message }}</p>@enderror
                    </div>
                    @error('unitId')<p class="m2-err">{{ $message }}</p>@enderror
                </div>
                @if ($rental)
                    <div class="m2-grid2">
                        <button type="button" wire:click="waive" wire:confirm="{{ __('Let this tenant stay without a holding deposit? You cannot add one later.') }}" class="m2-btn is-ghost" wire:loading.attr="disabled" wire:target="waive" id="m2-booking-waive">{{ __('Waive') }}</button>
                        <button type="submit" class="m2-btn" wire:loading.attr="disabled" wire:target="save" id="m2-booking-save">{{ __('Save holding deposit') }}</button>
                    </div>
                @else
                    <button type="submit" class="m2-btn" wire:loading.attr="disabled" wire:target="save" id="m2-booking-save">{{ __('Save & move tenant in') }}</button>
                @endif
            </form>
        @elseif ($booking->status === \App\Enums\BookingStatus::Waived)
            <div class="m2a-sum" id="m2-booking-waived">
                <div>
                    <small>{{ $booking->guest_name }}</small>
                    <b>{{ __('No holding deposit') }}</b>
                </div>
                <span class="m2a-chip is-idle">{{ __('Waived') }}</span>
            </div>
        @else
            {{-- ── The booking ── --}}
            <div class="m2a-sum" id="m2-booking-summary">
                <div>
                    <small>{{ $booking->guest_name }}</small>
                    <b class="m2-num">{{ $booking->format($booking->amount) }}</b>
                </div>
                <span class="m2a-chip {{ $booking->isExpired() ? 'is-late' : 'is-idle' }}">{{ $booking->isExpired() ? __('Expired') : $booking->status->getLabel() }}</span>
            </div>

            <div class="m2a-list" id="m2-booking-info">
                @if ($booking->guest_phone)<div class="m2a-kv"><span>{{ __('Phone') }}</span><b>{{ $booking->guest_phone }}</b></div>@endif
                <div class="m2a-kv"><span>{{ __('Paid on') }}</span><b>{{ $booking->paid_at->format('d-m-Y') }}</b></div>
                @if ($booking->expires_at)<div class="m2a-kv"><span>{{ __('Keep room until') }}</span><b>{{ $booking->expires_at->format('d-m-Y') }}</b></div>@endif
                @if ($booking->note)<div class="m2a-kv"><span>{{ __('Note') }}</span><b>{{ $booking->note }}</b></div>@endif
                @if ($booking->appliedInvoice)
                    <div class="m2a-kv"><span>{{ __('On invoice') }}</span><b><a href="{{ route('m2.slip', $booking->appliedInvoice) }}" wire:navigate>{{ $booking->appliedInvoice->invoice_number }}</a></b></div>
                @endif
            </div>

            {{-- ── Money kept ── --}}
            <h2 class="m2a-h">{{ __('Money kept') }}</h2>
            @if ($booking->deductions->isEmpty())
                <div class="m2a-empty" id="m2-booking-no-deductions">{{ __('Nothing kept') }}</div>
            @else
                <div class="m2a-list" id="m2-booking-deductions">
                    @foreach ($booking->deductions as $deduction)
                        <div class="m2a-row" wire:key="m2-ded-{{ $deduction->id }}">
                            <span class="m2a-t"><b class="m2-trunc" style="display:block">{{ $deduction->reason }}</b></span>
                            <b class="m2-num">-{{ $booking->format($deduction->amount) }}</b>
                            @if ($canWrite)
                                <button type="button" wire:click="removeDeduction({{ $deduction->id }})" class="m2-btn is-ghost" style="width:auto;padding:0 12px" aria-label="{{ __('Remove') }}">×</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="m2a-list">
                <div class="m2a-kv is-total"><span>{{ __('Give back to tenant') }}</span><b class="m2-num" id="m2-booking-refund">{{ $booking->format($booking->refundDue()) }}</b></div>
            </div>

            @if ($canWrite)
                <form wire:submit="addDeduction" class="m2a-card" novalidate id="m2-booking-deduct-form">
                    <div>
                        <label for="m2-ded-reason" class="m2-label">{{ __('Why keep money?') }}</label>
                        <input type="text" id="m2-ded-reason" wire:model="deductionReason" class="m2-input" autocomplete="off" placeholder="{{ __('e.g. broken door, cleaning') }}">
                        @error('deductionReason')<p class="m2-err">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="m2-ded-amount" class="m2-label">{{ __('Amount') }} ({{ $currencySymbol }})</label>
                        <input type="number" inputmode="decimal" step="any" min="0" id="m2-ded-amount" wire:model="deductionAmount" class="m2-input">
                        @error('deductionAmount')<p class="m2-err">{{ $message }}</p>@enderror
                    </div>
                    <div class="m2-grid2">
                        <button type="submit" class="m2-btn is-ghost" wire:loading.attr="disabled" wire:target="addDeduction" id="m2-booking-deduct">{{ __('Keep this money') }}</button>
                        <button type="button" wire:click="keepAll" class="m2-btn is-danger" wire:loading.attr="disabled" wire:target="keepAll" id="m2-booking-keep-all">{{ __('Keep all') }}</button>
                    </div>
                </form>

                {{-- ── Close ── --}}
                @error('settle')<p class="m2-err">{{ $message }}</p>@enderror
                @if ($tenantLives)
                    <p class="m2-muted m2-sm" style="margin:0 4px" id="m2-booking-wait">{{ __('The tenant still lives here. Settle after they move out.') }}</p>
                @else
                    <button type="button" wire:click="settle" wire:confirm="{{ __('Close this holding deposit and give the rest back?') }}" class="m2-btn" wire:loading.attr="disabled" wire:target="settle" id="m2-booking-settle">
                        {{ $booking->status === \App\Enums\BookingStatus::Held ? __('Cancel reservation & give back') : __('Settle & give back') }}
                    </button>
                @endif
            @endif
        @endif
    </main>
</div>
