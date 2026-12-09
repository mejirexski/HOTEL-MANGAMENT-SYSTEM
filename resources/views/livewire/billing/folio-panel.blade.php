@use('App\Enums\BookingStatus')
@use('App\Enums\PaymentMethod')
@use('App\Enums\PaymentType')

@php
    $m = fn (int $kobo) => ($kobo < 0 ? '-' : '') . $symbol . number_format(abs($kobo) / 100, 2);
    $balance = $totals['balance'];
@endphp

<div class="bg-white p-4 shadow sm:rounded-lg">

    {{-- Header --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex items-center gap-2">
            <h3 class="font-semibold text-gray-800">Bill</h3>
            @if ($folio)
                <span class="rounded-full px-2 py-0.5 text-xs {{ $folio->isOpen() ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">
                    {{ $folio->isOpen() ? 'Open' : 'Closed' }}
                </span>
            @endif
        </div>

        <div class="text-right">
            <p class="text-xs uppercase text-gray-500">
                {{ $balance > 0 ? 'Balance due' : ($balance < 0 ? 'In credit (owed to the guest)' : 'Balance') }}
            </p>
            <p class="text-xl font-semibold {{ $balance > 0 ? 'text-red-700' : ($balance < 0 ? 'text-blue-700' : 'text-green-700') }}">
                {{ $m(abs($balance)) }}
            </p>
            @if ($folio && $items->isNotEmpty() && $balance === 0)
                <p class="text-xs text-green-700">Settled</p>
            @endif
        </div>
    </div>

    @if ($notice !== '')
        <div class="mt-3 rounded-md bg-green-50 p-2 text-sm text-green-800">{{ $notice }}</div>
    @endif
    @if ($error !== '')
        <div class="mt-3 rounded-md bg-red-50 p-2 text-sm text-red-800">{{ $error }}</div>
    @endif

    {{-- Deposit --}}
    @if ($booking->deposit_required > 0 && ! in_array($booking->status, [BookingStatus::Cancelled, BookingStatus::NoShow], true))
        <p class="mt-3 text-sm text-gray-600">
            Deposit required: {{ $m($booking->deposit_required) }}.
            @if ($depositDue > 0)
                Still to pay: <span class="font-semibold">{{ $m($depositDue) }}</span>.
            @else
                <span class="font-semibold text-green-700">Deposit paid.</span>
            @endif
        </p>
    @endif

    {{-- Actions --}}
    <div class="mt-3 flex flex-wrap gap-2">
        @if ($canPost && $canPostRoomCharges)
            <button type="button" wire:click="postRoomCharges" wire:confirm="Post the room charges for this stay to the bill?"
                    class="rounded-md bg-gray-800 px-3 py-2 text-sm font-semibold text-white hover:bg-gray-700">Post room charges</button>
        @endif

        @if ($canPost)
            <button type="button" wire:click="openPanel('payment')"
                    class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Take payment</button>

            @if ($canPostCharges && $folioOpen)
                <button type="button" wire:click="openPanel('charge')"
                        class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Add charge</button>
            @endif
        @endif

        @if ($canAdjust && $folio)
            @if ($folioOpen)
                <button type="button" wire:click="openPanel('credit')"
                        class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Add credit</button>
                <button type="button" wire:click="closeFolio" wire:confirm="Close this bill? It needs a zero balance."
                        class="rounded-md border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close bill</button>
            @else
                <button type="button" wire:click="openPanel('reopen')"
                        class="rounded-md border border-orange-300 px-3 py-2 text-sm text-orange-700 hover:bg-orange-50">Reopen bill</button>
            @endif
        @endif
    </div>

    {{-- Take payment --}}
    @if ($panel === 'payment' && $canPost)
        <div class="mt-4 rounded-md bg-gray-50 p-3">
            <p class="mb-3 text-sm font-medium text-gray-900">Take a payment</p>

            <div class="grid gap-3 sm:grid-cols-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700">Amount ({{ $symbol }})</label>
                    <input type="number" step="0.01" min="0" wire:model="payAmount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('payAmount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    <div class="mt-1 flex gap-3 text-xs">
                        <button type="button" wire:click="fillBalance" class="text-indigo-600 hover:underline">Balance</button>
                        @if ($depositDue > 0)
                            <button type="button" wire:click="fillDeposit" class="text-indigo-600 hover:underline">Deposit</button>
                        @endif
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">Method</label>
                    <select wire:model="payMethod" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                        @foreach ($methods as $method)
                            <option value="{{ $method->value }}">{{ $method->label() }}</option>
                        @endforeach
                    </select>
                    @error('payMethod') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">Reference (optional)</label>
                    <input type="text" wire:model="payReference" placeholder="Receipt, transfer or slip no."
                           class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('payReference') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700">Note (optional)</label>
                    <input type="text" wire:model="payNote" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('payNote') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <label class="mt-3 flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" wire:model="payDeposit" class="rounded border-gray-300">
                This is a deposit
            </label>

            <div class="mt-3 flex gap-2">
                <button type="button" wire:click="submitPayment" wire:loading.attr="disabled" wire:target="submitPayment"
                        class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Record payment</button>
                <button type="button" wire:click="closePanel"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
            </div>
        </div>
    @endif

    {{-- Add charge --}}
    @if ($panel === 'charge' && $canPost)
        <div class="mt-4 rounded-md bg-gray-50 p-3">
            <p class="mb-3 text-sm font-medium text-gray-900">Add a charge</p>

            <div class="grid gap-3 sm:grid-cols-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700">Outlet</label>
                    <select wire:model="chargeOutlet" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                        @foreach ($outlets as $outlet)
                            <option value="{{ $outlet->value }}">{{ $outlet->label() }}</option>
                        @endforeach
                    </select>
                    @error('chargeOutlet') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-sm font-medium text-gray-700">Description</label>
                    <input type="text" wire:model="chargeDescription" placeholder="e.g. Laundry"
                           class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('chargeDescription') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Price ({{ $symbol }})</label>
                        <input type="number" step="0.01" min="0" wire:model="chargeAmount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                        @error('chargeAmount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Qty</label>
                        <input type="number" min="1" wire:model="chargeQuantity" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                        @error('chargeQuantity') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            <div class="mt-3 flex gap-2">
                <button type="button" wire:click="submitCharge" wire:loading.attr="disabled" wire:target="submitCharge"
                        class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Add charge</button>
                <button type="button" wire:click="closePanel"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
            </div>
        </div>
    @endif

    {{-- Add credit --}}
    @if ($panel === 'credit' && $canAdjust)
        <div class="mt-4 rounded-md bg-gray-50 p-3">
            <p class="mb-3 text-sm font-medium text-gray-900">Add a credit (reduces the bill)</p>

            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="block text-sm font-medium text-gray-700">Description</label>
                    <input type="text" wire:model="creditDescription" placeholder="e.g. Goodwill"
                           class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('creditDescription') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Amount ({{ $symbol }})</label>
                    <input type="number" step="0.01" min="0" wire:model="creditAmount" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('creditAmount') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700">Reason</label>
                    <input type="text" wire:model="creditReason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
                    @error('creditReason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="mt-3 flex gap-2">
                <button type="button" wire:click="submitCredit" wire:loading.attr="disabled" wire:target="submitCredit"
                        class="rounded-md bg-gray-800 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-700">Add credit</button>
                <button type="button" wire:click="closePanel"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Close</button>
            </div>
        </div>
    @endif

    {{-- Reverse --}}
    @if ($panel === 'reverse' && $canAdjust)
        <div class="mt-4 rounded-md bg-red-50 p-3">
            <p class="text-sm font-medium text-red-900">
                Reverse this {{ $reverseKind === 'payment' ? 'payment' : 'entry' }}
            </p>
            <p class="mt-1 text-xs text-red-800">
                Nothing is deleted. An opposite entry is added to the bill, linked to the original.
            </p>

            <label class="mt-3 block text-sm font-medium text-gray-700">Reason</label>
            <input type="text" wire:model="reverseReason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
            @error('reverseReason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

            <div class="mt-3 flex gap-2">
                <button type="button" wire:click="submitReverse" wire:loading.attr="disabled" wire:target="submitReverse"
                        class="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-600">Reverse</button>
                <button type="button" wire:click="closePanel"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
            </div>
        </div>
    @endif

    {{-- Reopen --}}
    @if ($panel === 'reopen' && $canAdjust)
        <div class="mt-4 rounded-md bg-orange-50 p-3">
            <p class="text-sm font-medium text-orange-900">Reopen this bill</p>

            <label class="mt-3 block text-sm font-medium text-gray-700">Reason</label>
            <input type="text" wire:model="reopenReason" class="mt-1 w-full rounded-md border-gray-300 shadow-sm">
            @error('reopenReason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror

            <div class="mt-3 flex gap-2">
                <button type="button" wire:click="submitReopen"
                        class="rounded-md bg-orange-700 px-3 py-2 text-sm font-semibold text-white hover:bg-orange-600">Reopen</button>
                <button type="button" wire:click="closePanel"
                        class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
            </div>
        </div>
    @endif

    {{-- Totals --}}
    @if ($folio)
        <dl class="mt-4 grid grid-cols-3 gap-3 text-sm">
            <div><dt class="text-xs uppercase text-gray-500">Charges</dt><dd class="text-gray-900">{{ $m($totals['charges']) }}</dd></div>
            <div><dt class="text-xs uppercase text-gray-500">Credits</dt><dd class="text-green-700">{{ $m($totals['credits']) }}</dd></div>
            <div><dt class="text-xs uppercase text-gray-500">Payments</dt><dd class="text-gray-900">{{ $m($totals['payments']) }}</dd></div>
        </dl>
    @endif

    {{-- Charges and credits --}}
    <div class="mt-4 overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="text-left text-xs font-semibold uppercase text-gray-500">
                <tr>
                    <th class="py-2 pr-4">Date</th>
                    <th class="py-2 pr-4">Charges and credits</th>
                    <th class="py-2 text-right">Amount</th>
                    <th class="py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($items as $i)
                    @php $isReversed = in_array($i->id, $reversedItemIds); @endphp
                    <tr wire:key="item-{{ $i->id }}">
                        <td class="whitespace-nowrap py-2 pr-4">{{ $i->business_date->format('d M Y') }}</td>
                        <td class="py-2 pr-4">
                            <span class="{{ $isReversed ? 'text-gray-400 line-through' : 'text-gray-900' }}">{{ $i->description }}</span>
                            @if ($i->quantity > 1)
                                <span class="text-xs text-gray-500">({{ $i->quantity }} x {{ $m($i->unit_amount) }})</span>
                            @endif
                            <p class="text-xs text-gray-500">{{ $i->outlet->label() }}@if ($i->reason), {{ $i->reason }}@endif</p>
                            @if ($isReversed)
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">Reversed</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap py-2 text-right {{ $i->amount < 0 ? 'text-green-700' : '' }}">{{ $m($i->amount) }}</td>
                        <td class="whitespace-nowrap py-2 text-right">
                            @if ($canAdjust && $folioOpen && $i->reverses_item_id === null && ! $isReversed)
                                <button type="button" wire:click="startReverseItem({{ $i->id }})" class="text-xs text-red-600 hover:underline">Reverse</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-4 text-center text-gray-500">
                        No charges yet.
                        @if ($canPostRoomCharges) Use "Post room charges" to add the stay. @endif
                    </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- Payments --}}
    <div class="mt-4 overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="text-left text-xs font-semibold uppercase text-gray-500">
                <tr>
                    <th class="py-2 pr-4">Paid</th>
                    <th class="py-2 pr-4">Payments</th>
                    <th class="py-2 pr-4">Received by</th>
                    <th class="py-2 text-right">Amount</th>
                    <th class="py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse ($payments as $p)
                    @php $isAdjusted = in_array($p->id, $adjustedPaymentIds); @endphp
                    <tr wire:key="payment-{{ $p->id }}">
                        <td class="whitespace-nowrap py-2 pr-4">{{ $p->paid_at->format('d M Y H:i') }}</td>
                        <td class="py-2 pr-4">
                            <span class="{{ $isAdjusted ? 'text-gray-400 line-through' : 'text-gray-900' }}">
                                {{ $p->type->label() }} by {{ $p->method->label() }}
                            </span>
                            @if ($p->reference)
                                <span class="text-xs text-gray-500">({{ $p->reference }})</span>
                            @endif
                            @if ($p->reason)
                                <p class="text-xs text-gray-500">{{ $p->reason }}</p>
                            @endif
                            @if ($isAdjusted)
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">Reversed</span>
                            @endif
                        </td>
                        <td class="py-2 pr-4 text-gray-600">{{ $p->receiver?->name }}</td>
                        <td class="whitespace-nowrap py-2 text-right {{ $p->amount < 0 ? 'text-red-700' : '' }}">{{ $m($p->amount) }}</td>
                        <td class="whitespace-nowrap py-2 text-right">
                            @if ($canAdjust
                                && $p->amount > 0
                                && in_array($p->type, [PaymentType::Payment, PaymentType::Deposit], true)
                                && $p->method !== PaymentMethod::Gateway
                                && ! $isAdjusted)
                                <button type="button" wire:click="startReversePayment({{ $p->id }})" class="text-xs text-red-600 hover:underline">Reverse</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-4 text-center text-gray-500">No payments yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>