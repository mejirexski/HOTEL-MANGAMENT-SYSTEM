@use('App\Enums\BookingStatus')

@php
    $m = fn (int $kobo) => $symbol . number_format($kobo / 100, 2);
    $pb = $booking->price_breakdown ?? [];
    $status = $booking->status;
    $sourceLabels = ['base' => 'Base', 'weekend' => 'Weekend', 'seasonal' => 'Seasonal'];
    $moneyKeys = ['subtotal', 'discount', 'service_charge', 'tax', 'total', 'deposit_required'];

    $diff = function (?array $before, ?array $after) use ($m, $moneyKeys): array {
        $format = function ($key, $value) use ($m, $moneyKeys) {
            if ($value === null) {
                return '-';
            }
            if (is_array($value)) {
                return json_encode($value);
            }
            if (is_bool($value)) {
                return $value ? 'yes' : 'no';
            }
            if (in_array($key, $moneyKeys, true) && is_int($value)) {
                return $m($value);
            }

            return (string) $value;
        };

        $rows = [];

        foreach (($after ?? []) as $key => $value) {
            $old = $before[$key] ?? null;

            if ($old === $value) {
                continue;
            }

            $rows[] = $key . ': ' . $format($key, $old) . ' → ' . $format($key, $value);
        }

        return $rows;
    };
@endphp

<div class="py-8">
    <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">

        <div class="px-4 sm:px-0">
            <a href="{{ route('bookings.index') }}" class="text-sm text-indigo-600 hover:underline">&larr; Back to bookings</a>
        </div>

        @if (session('status'))
            <div class="rounded-md bg-green-50 p-3 text-sm text-green-800">{{ session('status') }}</div>
        @endif
        @if ($actionError !== '')
            <div class="rounded-md bg-red-50 p-3 text-sm text-red-800">{{ $actionError }}</div>
        @endif

        {{-- Header and actions --}}
        <div class="bg-white p-4 shadow sm:rounded-lg">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="font-mono text-lg font-semibold text-gray-900">{{ $booking->reference }}</p>
                    <div class="mt-1 flex items-center gap-2">
                        <span class="rounded-full px-2 py-0.5 text-xs {{ $status->badgeClasses() }}">{{ $status->label() }}</span>
                        @if ($status === BookingStatus::Pending && $booking->expires_at)
                            <span class="text-xs {{ $booking->expires_at->isPast() ? 'text-red-600' : 'text-gray-500' }}">
                                {{ $booking->expires_at->isPast() ? 'Hold expired' : 'Held until' }} {{ $booking->expires_at->format('d M Y H:i') }}
                            </span>
                        @endif
                    </div>
                </div>

                @if ($canManage)
                    <div class="flex flex-wrap gap-2">
                        @if ($status === BookingStatus::Pending)
                            <button type="button" wire:click="confirmBooking" wire:confirm="Confirm this booking?"
                                    class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Confirm</button>
                        @endif

                        @if ($canCheckIn)
                            <button type="button" wire:click="openCheckIn"
                                    class="rounded-md bg-green-700 px-3 py-2 text-sm font-semibold text-white hover:bg-green-600">Check in</button>
                        @endif

                        @if ($canCheckOut)
                            <button type="button" wire:click="openCheckOut"
                                    class="rounded-md bg-gray-800 px-3 py-2 text-sm font-semibold text-white hover:bg-gray-700">Check out</button>
                        @endif

                        @if ($canMove)
                            <button type="button" wire:click="openMove"
                                    class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Move room</button>
                        @endif

                        @if ($changeable)
                            <button type="button" wire:click="openChange"
                                    class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Change dates</button>
                        @endif

                        @if ($status === BookingStatus::Confirmed && $arrivalReached)
                            <button type="button" wire:click="markNoShow" wire:confirm="Mark this booking as a no-show?"
                                    class="rounded-md border border-orange-300 px-3 py-2 text-sm text-orange-700 hover:bg-orange-50">Mark no-show</button>
                        @endif

                        @if ($changeable)
                            <button type="button" wire:click="openCancel"
                                    class="rounded-md border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50">Cancel booking</button>
                        @endif
                    </div>
                @endif
            </div>

            {{-- Check-in panel --}}
            @if ($canManage && $showCheckIn && $canCheckIn)
                <div class="mt-4 rounded-md bg-gray-50 p-3">
                    <p class="mb-3 text-sm font-medium text-gray-900">Check in {{ $booking->guest?->full_name }}</p>

                    @if ($status === BookingStatus::Pending)
                        <p class="mb-3 rounded-md bg-yellow-50 p-2 text-xs text-yellow-800">
                            This booking is still pending. Checking in also confirms it.
                        </p>
                    @endif

                    {{-- Identity --}}
                    <label class="flex items-start gap-2 text-sm text-gray-700">
                        <input type="checkbox" wire:model="identityConfirmed" class="mt-0.5 rounded border-gray-300">
                        <span>
                            I have checked the guest's ID.
                            @if (! $idOnFile)
                                <span class="block text-xs text-red-600">
                                    No ID is recorded for this guest.
                                    <a href="{{ route('guests.edit', $booking->guest_id) }}" class="underline">Add it to the guest record</a>.
                                </span>
                            @endif
                        </span>
                    </label>
                    @error('identityConfirmed') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

                    {{-- Room --}}
                    <div class="mt-3">
                        <label class="block text-sm font-medium text-gray-700">Room</label>
                        <select wire:model="checkInRoomId" class="mt-1 w-full rounded-md border-gray-300 shadow-sm sm:w-96">
                            <option value="">Keep the assigned room ({{ $booking->room?->room_number }})</option>
                            @foreach ($checkInChoices as $r)
                                <option value="{{ $r->id }}">Room {{ $r->room_number }}{{ $r->id === $booking->room_id ? ' (assigned)' : '' }}</option>
                            @endforeach
                        </select>

                        @if ($checkInChoices->isEmpty())
                            <p class="mt-1 text-sm text-red-600">
                                No room of this type is ready for this stay. A room must be Available, not Dirty or being cleaned.
                            </p>
                        @endif
                    </div>

                    {{-- Deposit --}}
                    <div class="mt-4 rounded-md border border-gray-200 bg-white p-3">
                        <p class="text-sm font-medium text-gray-900">Deposit</p>

                        @if ($depositDue > 0)
                            <p class="mt-1 text-sm text-gray-600">
                                Required: {{ $m($booking->deposit_required) }}.
                                Still due: <span class="font-semibold text-red-700">{{ $m($depositDue) }}</span>.
                            </p>

                            @if (! $waiveDeposit)
                                <div class="mt-3 grid gap-3 sm:grid-cols-3">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700">Amount received ({{ $symbol }})</label>
                                        <input type="number" step="0.01" min="0" wire:model="depositAmount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                        @error('depositAmount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700">Method</label>
                                        <select wire:model="depositMethod" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                            @foreach ($methods as $method)
                                                <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                            @endforeach
                                        </select>
                                        @error('depositMethod') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700">Reference (optional)</label>
                                        <input type="text" wire:model="depositReference" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                        @error('depositReference') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                </div>
                            @endif

                            @if ($canAdjust)
                                <label class="mt-3 flex items-start gap-2 text-sm text-gray-700">
                                    <input type="checkbox" wire:model.live="waiveDeposit" class="mt-0.5 rounded border-gray-300">
                                    <span>Check in without the deposit (manager approval)</span>
                                </label>

                                @if ($waiveDeposit)
                                    <div class="mt-2">
                                        <label class="block text-sm font-medium text-gray-700">Note (required)</label>
                                        <input type="text" wire:model="waiveNote" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                        @error('waiveNote') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                @endif
                            @else
                                <p class="mt-3 text-xs text-gray-500">Only a manager can check a guest in without the deposit.</p>
                            @endif
                        @else
                            <p class="mt-1 text-sm text-green-700">
                                {{ $booking->deposit_required > 0 ? 'Deposit paid.' : 'No deposit is required.' }}
                            </p>
                        @endif
                    </div>

                    {{-- Early check-in fee --}}
                    @if ($earlyCheckIn)
                        <div class="mt-4">
                            <label class="block text-sm font-medium text-gray-700">Early check-in fee ({{ $symbol }}, optional)</label>
                            <p class="text-xs text-gray-500">It is before the check-in time of {{ $checkInTime }}. Leave blank for no fee.</p>
                            <input type="number" step="0.01" min="0" wire:model="earlyFee" class="mt-1 w-full rounded-md border-gray-300 shadow-sm sm:w-48">
                            @error('earlyFee') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <p class="mt-3 text-xs text-gray-500">The room charges for the whole stay are added to the bill when you check in.</p>

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitCheckIn" wire:loading.attr="disabled" wire:target="submitCheckIn"
                                class="rounded-md bg-green-700 px-4 py-2 text-sm font-semibold text-white hover:bg-green-600">Check in</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
                    </div>
                </div>
            @endif

            {{-- Check-out panel --}}
            @if ($canManage && $showCheckOut && $canCheckOut)
                @php $balance = $totals['balance']; @endphp

                <div class="mt-4 rounded-md bg-gray-50 p-3">
                    <p class="text-sm font-medium text-gray-900">
                        Check out {{ $booking->guest?->full_name }} from room {{ $booking->room?->room_number }}
                    </p>

                    @if ($booking->check_out->toDateString() > now()->toDateString())
                        <p class="mt-2 text-xs text-orange-700">
                            The booked departure is {{ $booking->check_out->format('d M Y') }}. Checking out now ends the stay early
                            and frees the room for the remaining nights.
                        </p>
                    @endif

                    {{-- Bill summary --}}
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                        <div><dt class="text-xs uppercase text-gray-500">Charges</dt><dd class="text-gray-900">{{ $m($totals['charges']) }}</dd></div>
                        <div><dt class="text-xs uppercase text-gray-500">Credits</dt><dd class="text-green-700">{{ $m($totals['credits']) }}</dd></div>
                        <div><dt class="text-xs uppercase text-gray-500">Payments</dt><dd class="text-gray-900">{{ $m($totals['payments']) }}</dd></div>
                        <div>
                            <dt class="text-xs uppercase text-gray-500">Balance</dt>
                            <dd class="font-semibold {{ $balance > 0 ? 'text-red-700' : ($balance < 0 ? 'text-blue-700' : 'text-green-700') }}">{{ $m(abs($balance)) }}</dd>
                        </div>
                    </dl>

                    @if ($balance > 0)
                        <p class="mt-2 text-sm text-red-700">{{ $m($balance) }} is still owed by the guest.</p>
                    @elseif ($balance < 0)
                        <p class="mt-2 text-sm text-blue-700">{{ $m(abs($balance)) }} is owed back to the guest.</p>
                    @else
                        <p class="mt-2 text-sm text-green-700">The bill is settled.</p>
                    @endif

                    {{-- Late check-out fee --}}
                    @if ($lateCheckOut)
                        <div class="mt-4">
                            <label class="block text-sm font-medium text-gray-700">Late check-out fee ({{ $symbol }}, optional)</label>
                            <p class="text-xs text-gray-500">It is past the check-out time of {{ $checkOutTime }}. The fee is added to the bill, so include it in the payment below.</p>
                            <input type="number" step="0.01" min="0" wire:model="lateFee" class="mt-1 w-full rounded-md border-gray-300 shadow-sm sm:w-48">
                            @error('lateFee') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    {{-- Payment now --}}
                    <div class="mt-4 rounded-md border border-gray-200 bg-white p-3">
                        <p class="text-sm font-medium text-gray-900">Payment received now (optional)</p>

                        <div class="mt-3 grid gap-3 sm:grid-cols-3">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Amount ({{ $symbol }})</label>
                                <input type="number" step="0.01" min="0" wire:model="settleAmount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                @error('settleAmount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Method</label>
                                <select wire:model="settleMethod" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                    @foreach ($methods as $method)
                                        <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                    @endforeach
                                </select>
                                @error('settleMethod') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Reference (optional)</label>
                                <input type="text" wire:model="settleReference" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                @error('settleReference') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>

                    {{-- Manager approval --}}
                    @if ($canAdjust)
                        <label class="mt-4 flex items-start gap-2 text-sm text-gray-700">
                            <input type="checkbox" wire:model.live="overrideBalance" class="mt-0.5 rounded border-gray-300">
                            <span>Approve the check-out even if the bill is not settled (manager approval)</span>
                        </label>

                        @if ($overrideBalance)
                            <div class="mt-2">
                                <label class="block text-sm font-medium text-gray-700">Note (required)</label>
                                <input type="text" wire:model="overrideNote" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                @error('overrideNote') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    @elseif ($balance !== 0)
                        <p class="mt-4 text-xs text-gray-500">Only a manager can check a guest out with an unsettled bill.</p>
                    @endif

                    <p class="mt-3 text-xs text-gray-500">The room will be marked Dirty. A settled bill is closed automatically.</p>

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitCheckOut" wire:loading.attr="disabled" wire:target="submitCheckOut"
                                class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Check out</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
                    </div>
                </div>
            @endif

            {{-- Move room panel --}}
            @if ($canManage && $showMove && $canMove)
                <div class="mt-4 rounded-md bg-gray-50 p-3">
                    <p class="mb-1 text-sm font-medium text-gray-900">Move room</p>
                    <p class="mb-3 text-xs text-gray-500">
                        Moving to a different room type is an upgrade. The price stays unchanged for now.
                        @if ($status === BookingStatus::CheckedIn)
                            Only rooms that are ready are listed. The old room is marked Dirty.
                        @endif
                    </p>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">New room</label>
                            <select wire:model="moveRoomId" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                                <option value="">Select a room</option>
                                @foreach ($moveChoices as $r)
                                    <option value="{{ $r->id }}">Room {{ $r->room_number }} ({{ $r->roomType?->name }})</option>
                                @endforeach
                            </select>
                            @error('moveRoomId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            @if ($moveChoices->isEmpty())
                                <p class="mt-1 text-sm text-red-600">No other room is free and ready for the rest of the stay.</p>
                            @endif
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Reason</label>
                            <input type="text" wire:model="moveReason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('moveReason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitMove" wire:loading.attr="disabled" wire:target="submitMove"
                                class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Move guest</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
                    </div>
                </div>
            @endif

            {{-- Cancel panel --}}
            @if ($canManage && $showCancel)
                <div class="mt-4 rounded-md bg-red-50 p-3">
                    <p class="text-sm font-medium text-red-900">Cancel this booking</p>

                    <p class="mt-1 text-xs text-red-800">
                        @if (! $terms['refundable'])
                            This rate plan is non-refundable. Any fee or refund is handled when payments are added.
                        @elseif ($terms['within_free_window'])
                            Free cancellation applies until {{ $terms['free_until']->format('d M Y H:i') }}.
                        @else
                            Free cancellation ended on {{ $terms['free_until']->format('d M Y H:i') }}. A cancellation fee may apply.
                        @endif
                    </p>

                    <label class="mt-3 block text-sm font-medium text-gray-700">Reason</label>
                    <input type="text" wire:model="cancelReason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('cancelReason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="submitCancel"
                                class="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-600">Confirm cancellation</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Keep booking</button>
                    </div>
                </div>
            @endif

            {{-- Change panel --}}
            @if ($canManage && $showChange)
                <div class="mt-4 rounded-md bg-gray-50 p-3">
                    <p class="mb-3 text-sm font-medium text-gray-900">Change dates or guests</p>

                    <div class="grid gap-3 sm:grid-cols-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Check-in</label>
                            <input type="date" wire:model="newCheckIn" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('newCheckIn') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Check-out</label>
                            <input type="date" wire:model="newCheckOut" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('newCheckOut') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Adults</label>
                            <input type="number" min="1" wire:model="newAdults" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('newAdults') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Children</label>
                            <input type="number" min="0" wire:model="newChildren" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                            @error('newChildren') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="mt-3 flex gap-2">
                        <button type="button" wire:click="previewChange"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Check price and rooms</button>
                        <button type="button" wire:click="closePanel"
                                class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
                    </div>

                    @if ($preview)
                        @php
                            $newTotal = $preview['quote']['total'];
                            $difference = $newTotal - $booking->total;
                        @endphp

                        <div class="mt-4 space-y-3 border-t border-gray-200 pt-3 text-sm">
                            <div class="flex justify-between"><span>Current total</span><span>{{ $m($booking->total) }}</span></div>
                            <div class="flex justify-between font-semibold text-gray-900"><span>New total</span><span>{{ $m($newTotal) }}</span></div>
                            <div class="flex justify-between {{ $difference > 0 ? 'text-red-700' : 'text-green-700' }}">
                                <span>Difference</span>
                                <span>{{ $difference > 0 ? '+' : '-' }}{{ $m(abs($difference)) }}</span>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700">Room</label>
                                <select wire:model="newRoomId" class="mt-1 w-full rounded-md border-gray-300 shadow-sm sm:w-96">
                                    <option value="">Keep the current room if it is free, otherwise the lowest free room</option>
                                    @foreach ($preview['rooms'] as $r)
                                        <option value="{{ $r['id'] }}">Room {{ $r['room_number'] }}</option>
                                    @endforeach
                                </select>
                                @if ($preview['rooms'] === [])
                                    <p class="mt-1 text-sm text-red-600">No room of this type is free for those dates.</p>
                                @endif
                            </div>

                            <button type="button" wire:click="saveChange"
                                    class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Save changes</button>
                        </div>
                    @endif
                </div>
            @endif
        </div>

        {{-- Details --}}
        <div class="bg-white p-4 shadow sm:rounded-lg">
            <h3 class="mb-3 font-semibold text-gray-800">Details</h3>

            <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs uppercase text-gray-500">Guest</dt>
                    <dd class="text-gray-900">
                        @if ($booking->guest && ! $booking->guest->trashed())
                            <a href="{{ route('guests.show', $booking->guest) }}" class="text-indigo-600 hover:underline">{{ $booking->guest->full_name }}</a>
                        @else
                            {{ $booking->guest?->full_name }}
                        @endif
                    </dd>
                    <dd class="text-gray-600">{{ $booking->guest?->phone }} {{ $booking->guest?->email }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Stay</dt>
                    <dd class="text-gray-900">{{ $booking->check_in->format('D d M Y') }} to {{ $booking->check_out->format('D d M Y') }}</dd>
                    <dd class="text-gray-600">{{ $booking->nights() }} {{ \Illuminate\Support\Str::plural('night', $booking->nights()) }}, {{ $booking->adults }} adults, {{ $booking->children }} children</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Room</dt>
                    <dd class="text-gray-900">Room {{ $booking->room?->room_number }}</dd>
                    <dd class="text-gray-600">{{ $booking->roomType?->name }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Rate plan</dt>
                    <dd class="text-gray-900">{{ $booking->ratePlan?->name }}</dd>
                    <dd class="text-gray-600">
                        @if (! $terms['refundable'])
                            Non-refundable
                        @else
                            Free cancellation until {{ $terms['free_until']->format('d M Y H:i') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Promo code</dt>
                    <dd class="text-gray-900">{{ $booking->promoCode?->code ?? 'None' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Booking type</dt>
                    <dd class="text-gray-900">{{ $booking->source === 'walk_in' ? 'Walk-in' : ucfirst($booking->source) }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase text-gray-500">Created</dt>
                    <dd class="text-gray-900">{{ $booking->created_at->format('d M Y H:i') }}</dd>
                    <dd class="text-gray-600">{{ $booking->creator ? 'by ' . $booking->creator->name : '' }}</dd>
                </div>
                @if ($booking->checked_in_at)
                    <div>
                        <dt class="text-xs uppercase text-gray-500">Checked in</dt>
                        <dd class="text-gray-900">{{ $booking->checked_in_at->format('d M Y H:i') }}</dd>
                    </div>
                @endif
                @if ($booking->checked_out_at)
                    <div>
                        <dt class="text-xs uppercase text-gray-500">Checked out</dt>
                        <dd class="text-gray-900">{{ $booking->checked_out_at->format('d M Y H:i') }}</dd>
                    </div>
                @endif
                @if ($booking->notes)
                    <div>
                        <dt class="text-xs uppercase text-gray-500">Notes</dt>
                        <dd class="text-gray-900">{{ $booking->notes }}</dd>
                    </div>
                @endif
                @if ($status === BookingStatus::Cancelled)
                    <div class="sm:col-span-2">
                        <dt class="text-xs uppercase text-gray-500">Cancelled</dt>
                        <dd class="text-gray-900">
                            {{ $booking->cancelled_at?->format('d M Y H:i') }}: {{ $booking->cancellation_reason }}
                        </dd>
                    </div>
                @endif
            </dl>
        </div>

        {{-- Price --}}
        <div class="bg-white p-4 shadow sm:rounded-lg">
            <h3 class="mb-3 font-semibold text-gray-800">Price</h3>

            @if (! empty($pb['nights']))
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="text-left text-xs font-semibold uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-4">Night</th>
                            <th class="py-2 pr-4">Price type</th>
                            <th class="py-2 text-right">Rate after plan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($pb['nights'] as $n)
                            <tr>
                                <td class="py-2 pr-4">{{ \Carbon\Carbon::parse($n['date'])->format('D d M Y') }}</td>
                                <td class="py-2 pr-4">{{ $sourceLabels[$n['source']] ?? $n['source'] }}</td>
                                <td class="py-2 text-right">{{ $m($n['rate']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            <dl class="mt-4 space-y-2 border-t border-gray-200 pt-3 text-sm">
                <div class="flex justify-between"><dt>Room and extra guests</dt><dd>{{ $m($booking->subtotal) }}</dd></div>

                @if ($booking->discount > 0)
                    <div class="flex justify-between text-green-700">
                        <dt>Promo {{ $booking->promoCode?->code }}</dt>
                        <dd>-{{ $m($booking->discount) }}</dd>
                    </div>
                @endif

                <div class="flex justify-between">
                    <dt>Service charge {{ ($pb['serviceChargeIncluded'] ?? false) ? '(included)' : '' }}</dt>
                    <dd>{{ $m($booking->service_charge) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt>Tax {{ ($pb['taxIncluded'] ?? false) ? '(included)' : '' }}</dt>
                    <dd>{{ $m($booking->tax) }}</dd>
                </div>
                <div class="flex justify-between border-t border-gray-200 pt-2 text-base font-semibold text-gray-900">
                    <dt>Total</dt><dd>{{ $m($booking->total) }}</dd>
                </div>
                <div class="flex justify-between text-gray-600">
                    <dt>Deposit required</dt><dd>{{ $m($booking->deposit_required) }}</dd>
                </div>
            </dl>
        </div>

        {{-- Bill --}}
        <livewire:billing.folio-panel :booking="$booking" :key="'folio-' . $booking->id" />

        {{-- Refunds --}}
        <livewire:billing.refund-panel :booking="$booking" :key="'refunds-' . $booking->id" />

        {{-- History --}}
        <div class="bg-white p-4 shadow sm:rounded-lg">
            <h3 class="mb-3 font-semibold text-gray-800">History</h3>

            <ul class="divide-y divide-gray-100 text-sm">
                @forelse ($history as $entry)
                    <li class="py-2" wire:key="history-{{ $entry->id }}">
                        <div class="flex flex-wrap justify-between gap-2">
                            <span class="font-mono text-xs font-semibold text-gray-900">{{ $entry->action }}</span>
                            <span class="text-xs text-gray-500">
                                {{ $entry->created_at->format('d M Y H:i') }} by {{ $entry->user?->name ?? 'System' }}
                            </span>
                        </div>
                        @foreach ($diff($entry->before, $entry->after) as $line)
                            <p class="text-xs text-gray-600">{{ $line }}</p>
                        @endforeach
                    </li>
                @empty
                    <li class="py-2 text-gray-500">No history yet.</li>
                @endforelse
            </ul>
        </div>
    </div>
</div>